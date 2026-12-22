<?php

declare(strict_types=1);

namespace Modules\Tournaments\Infrastructure\PersonalData;

use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Application\PersonalData\DTOs\PersonalDataCategoryDTO;
use App\Application\PersonalData\DTOs\PersonalDataErasureDTO;
use App\Application\PersonalData\DTOs\PersonalDataExportDTO;
use App\Application\PersonalData\DTOs\PersonalDataRecordDTO;
use App\Domain\PersonalData\PersonalDataLegalBasis;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\MatchHistoryModel;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\MatchModel;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\MatchReportModel;

/**
 * What an account did with results, as a player or for the organization: the ones it reported,
 * confirmed, did not accept or changed, with what it wrote. Only accounts can do any of it, and
 * nobody else who took part in them is ever named.
 *
 * Erasing empties what the person wrote and keeps who did what as an id, which names nobody once
 * the core has anonymized the account. What others wrote about the matches the person played goes
 * with their registrations (ParticipantEraser).
 */
final readonly class ResultsPersonalDataSource implements PersonalDataSourceInterface
{
    private const array MATCH = ['round.tournament', 'player1', 'player2'];

    public function __construct(private PersonalDataText $text) {}

    public function key(): string
    {
        return 'tournaments.results';
    }

    public function label(): string
    {
        return __('tournaments::personal_data.results.label');
    }

    public function describe(): array
    {
        return [new PersonalDataCategoryDTO(
            __('tournaments::personal_data.results.categories.results'),
            __('tournaments::personal_data.results.categories.results_purpose'),
            PersonalDataLegalBasis::Contract,
        )];
    }

    public function exportFor(PersonalDataSubject $subject): PersonalDataExportDTO
    {
        $userId = $subject->userId();

        if ($userId === null) {
            return PersonalDataExportDTO::nothing();
        }

        $data = ['reported' => [], 'confirmed' => [], 'disputes' => [], 'changes' => []];
        $records = [];
        $field = static fn (string $name): string => __('tournaments::personal_data.results.fields.'.$name);

        // Waiting for the opponent, and already the official result of the match
        foreach (MatchReportModel::query()->where('reported_by_id', $userId)->with($this->throughMatch())->orderBy('reported_at')->get() as $report) {
            [$data['reported'][], $records[]] = $this->result('reported', $report->match, $report, $userId, $report->reported_at);
        }
        foreach (MatchModel::query()->where('reported_by_id', $userId)->with(self::MATCH)->orderBy('reported_at')->get() as $match) {
            [$data['reported'][], $records[]] = $this->result('reported', $match, $match, $userId, $match->reported_at);
        }
        foreach (MatchModel::query()->where('confirmed_by_id', $userId)->with(self::MATCH)->orderBy('confirmed_at')->get() as $match) {
            [$data['confirmed'][], $records[]] = $this->result('confirmed', $match, $match, $userId, $match->confirmed_at);
        }

        foreach (MatchReportModel::query()->where('disputed_by_id', $userId)->with($this->throughMatch())->orderBy('disputed_at')->get() as $report) {
            $data['disputes'][] = [...$this->where($report->match), 'at' => $this->text->iso($report->disputed_at), 'reason' => $report->dispute_reason];
            $records[] = new PersonalDataRecordDTO($this->title('disputes', $report->match), [
                $field('round') => (string) $report->match->round->round_number,
                $field('at') => $this->text->when($report->disputed_at),
                $field('reason') => $this->text->text($report->dispute_reason),
            ]);
        }

        foreach (MatchHistoryModel::query()->where('changed_by_id', $userId)->with($this->throughMatch())->orderBy('changed_at')->get() as $entry) {
            $seat = $this->seat($entry->match, $userId);
            $data['changes'][] = [
                ...$this->where($entry->match),
                'at' => $this->text->iso($entry->changed_at),
                'action' => $entry->action->value,
                'previous_outcome' => $entry->previous_result === null ? null : $this->text->outcome($entry->previous_result, $seat),
                'previous_score' => $this->score($entry->previous_player_1_score, $entry->previous_player_2_score, $seat),
                'new_outcome' => $this->text->outcome($entry->new_result, $seat),
                'new_score' => $this->score($entry->new_player_1_score, $entry->new_player_2_score, $seat),
                'reason' => $entry->reason,
            ];
            $records[] = new PersonalDataRecordDTO($this->title('changes', $entry->match), [
                $field('round') => (string) $entry->match->round->round_number,
                $field('at') => $this->text->when($entry->changed_at),
                $field('action') => $entry->action->label(),
                $field('previous_outcome') => $entry->previous_result === null ? $this->text->text(null) : $this->text->outcomeLabel($entry->previous_result, $seat),
                $field('previous_score') => $this->text->score($entry->previous_player_1_score, $entry->previous_player_2_score, $seat),
                $field('new_outcome') => $this->text->outcomeLabel($entry->new_result, $seat),
                $field('new_score') => $this->text->score($entry->new_player_1_score, $entry->new_player_2_score, $seat),
                $field('reason') => $this->text->text($entry->reason),
            ]);
        }

        return $records === [] ? PersonalDataExportDTO::nothing() : new PersonalDataExportDTO($data, $records);
    }

    public function eraseFor(PersonalDataSubject $subject): PersonalDataErasureDTO
    {
        $userId = $subject->userId();

        if ($userId === null) {
            return PersonalDataErasureDTO::erased();
        }

        MatchHistoryModel::query()->where('changed_by_id', $userId)->whereNotNull('reason')->update(['reason' => null]);
        MatchReportModel::query()->where('disputed_by_id', $userId)->whereNotNull('dispute_reason')->update(['dispute_reason' => null]);

        return PersonalDataErasureDTO::anonymized();
    }

    /**
     * @return array{array<string, mixed>, PersonalDataRecordDTO}
     */
    private function result(string $kind, MatchModel $match, MatchModel|MatchReportModel $result, string $userId, ?\DateTimeInterface $at): array
    {
        $seat = $this->seat($match, $userId);
        $field = static fn (string $name): string => __('tournaments::personal_data.results.fields.'.$name);
        // Only the person's own side: the other player's figures are theirs
        $ownStats = match ($seat) {
            1 => $result->player_1_stats,
            2 => $result->player_2_stats,
            null => null,
        };
        $figures = $this->text->stats($match->round->tournament, $ownStats);

        return [
            [
                ...$this->where($match),
                'at' => $this->text->iso($at),
                'outcome' => $this->text->outcome($result->result, $seat),
                'score' => $this->score($result->player_1_score, $result->player_2_score, $seat),
                'own_stats' => $ownStats,
            ],
            new PersonalDataRecordDTO($this->title($kind, $match), [
                $field('round') => (string) $match->round->round_number,
                $field('at') => $this->text->when($at),
                $field('outcome') => $this->text->outcomeLabel($result->result, $seat),
                $field('score') => $this->text->score($result->player_1_score, $result->player_2_score, $seat),
                ...($figures === [] ? [] : [$field('own_stats') => implode('. ', $figures)]),
            ]),
        ];
    }

    /**
     * @param  1|2|null  $seat
     */
    private function score(?int $playerOne, ?int $playerTwo, ?int $seat): ?string
    {
        return $playerOne === null || $playerTwo === null ? null : $this->text->score($playerOne, $playerTwo, $seat);
    }

    /**
     * @return array{tournament: string, round: int}
     */
    private function where(MatchModel $match): array
    {
        return ['tournament' => $match->round->tournament->name, 'round' => $match->round->round_number];
    }

    private function title(string $kind, MatchModel $match): string
    {
        return __('tournaments::personal_data.results.records.'.$kind, ['tournament' => $match->round->tournament->name]);
    }

    /**
     * @return 1|2|null Null when the account did not play the match: it acted for the organization
     */
    private function seat(MatchModel $match, string $userId): ?int
    {
        return match ($userId) {
            $match->player1->user_id => 1,
            $match->player2?->user_id => 2,
            default => null,
        };
    }

    /**
     * @return list<string>
     */
    private function throughMatch(): array
    {
        return array_map(static fn (string $relation): string => 'match.'.$relation, self::MATCH);
    }
}
