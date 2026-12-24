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
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\MatchHistoryModel;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\MatchModel;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\ParticipantModel;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\TournamentModel;
use Modules\Tournaments\Infrastructure\Services\GuestRegistrationsOfAccount;

/**
 * The registrations of the person, with an account or as a guest, and how they did: their place,
 * their points and their own side of each match. Never who they played against, nor what somebody
 * else wrote about a match, only that it exists: it may name the other player.
 *
 * Erasing keeps every row without the person (ParticipantEraser), so the tournament does not change.
 */
final readonly class ParticipantsPersonalDataSource implements PersonalDataSourceInterface
{
    public function __construct(
        private ParticipantEraser $eraser,
        private PersonalDataText $text,
        private PersonTournamentLocks $locks,
        private GuestRegistrationsOfAccount $guestRegistrations,
    ) {}

    public function key(): string
    {
        return 'tournaments.participants';
    }

    public function label(): string
    {
        return __('tournaments::personal_data.participants.label');
    }

    public function describe(): array
    {
        return [
            new PersonalDataCategoryDTO(
                __('tournaments::personal_data.participants.categories.registrations'),
                __('tournaments::personal_data.participants.categories.registrations_purpose'),
                PersonalDataLegalBasis::Contract,
            ),
            new PersonalDataCategoryDTO(
                __('tournaments::personal_data.participants.categories.browser'),
                __('tournaments::personal_data.participants.categories.browser_purpose'),
                PersonalDataLegalBasis::LegitimateInterests,
            ),
        ];
    }

    public function exportFor(PersonalDataSubject $subject): PersonalDataExportDTO
    {
        $userId = $subject->userId();
        $email = $subject->email();

        $participants = ParticipantModel::query()
            // A subject has an account, an address or both, never neither
            ->where(static function (Builder $query) use ($userId, $email): void {
                if ($userId !== null) {
                    $query->orWhere('user_id', $userId);
                }

                if ($email !== null) {
                    $query->orWhere(static fn (Builder $guest): Builder => $guest->guestsWithAddress($email));
                }
            })
            ->with(['tournament.event', 'standing'])
            ->orderBy('registered_at')
            ->orderBy('id')
            ->get();

        if ($participants->isEmpty()) {
            return PersonalDataExportDTO::nothing();
        }

        $matches = $this->matchesOf($participants);
        $registrations = [];
        $records = [];

        foreach ($participants as $participant) {
            $played = $matches[$participant->id] ?? [];
            $registrations[] = $this->registration($participant, $played);
            $records[] = $this->record($participant, $played);
        }

        return new PersonalDataExportDTO(['registrations' => $registrations], $records);
    }

    public function eraseFor(PersonalDataSubject $subject): PersonalDataErasureDTO
    {
        $userId = $subject->userId();
        $email = $subject->email();
        $this->locks->hold($subject);

        // Before anything else: once its data goes, nobody can tell which ones were the account's
        if ($userId !== null && $email !== null) {
            $this->guestRegistrations->withdrawBeforeErasing($userId, $email);
        }

        if ($userId !== null) {
            $this->eraser->account($userId);
        }

        if ($email !== null) {
            $this->eraser->guests(static fn (Builder $guests): Builder => $guests->guestsWithAddress($email));
        }

        return PersonalDataErasureDTO::anonymized();
    }

    /**
     * @param  Collection<int, ParticipantModel>  $participants
     * @return array<string, list<MatchModel>> By participant, in the order of the rounds
     */
    private function matchesOf(Collection $participants): array
    {
        $ids = $participants->modelKeys();
        $matches = MatchModel::query()
            ->where(static fn (Builder $query): Builder => $query->whereIn('player_1_id', $ids)->orWhereIn('player_2_id', $ids))
            ->with(['round', 'report', 'player1', 'player2', 'history' => static fn ($history) => $history->whereNotNull('reason')->orderBy('changed_at')])
            ->get()
            ->sortBy(static fn (MatchModel $match): int => $match->round->round_number);

        $byParticipant = [];
        foreach ($matches as $match) {
            foreach ([$match->player_1_id, $match->player_2_id] as $player) {
                if ($player !== null && in_array($player, $ids, true)) {
                    $byParticipant[$player][] = $match;
                }
            }
        }

        return $byParticipant;
    }

    /**
     * @param  list<MatchModel>  $matches
     * @return array<string, mixed>
     */
    private function registration(ParticipantModel $participant, array $matches): array
    {
        $tournament = $participant->tournament;
        $standing = $participant->standing;

        return [
            'id' => $participant->id,
            'tournament' => [
                'id' => $tournament->id,
                'name' => $tournament->name,
                'event_starts_at' => $this->text->iso($tournament->event?->start_date),
            ],
            'status' => $participant->status->value,
            'guest' => $participant->user_id !== null ? null : ['name' => $participant->guest_name, 'email' => $participant->guest_email],
            'registered_at' => $this->text->iso($participant->registered_at),
            'email_confirmed_at' => $this->text->iso($participant->email_confirmed_at),
            'checked_in_at' => $this->text->iso($participant->checked_in_at),
            'reminder_sent_at' => $this->text->iso($participant->reminder_sent_at),
            'anonymized_at' => $this->text->iso($participant->anonymized_at),
            'seed' => $participant->seed,
            'browser_trace' => $participant->fingerprint !== null,
            'standing' => $standing === null ? null : [
                'position' => $standing->rank > 0 ? $standing->rank : null,
                'points' => $standing->points,
                'matches_played' => $standing->matches_played,
                'wins' => $standing->wins,
                'draws' => $standing->draws,
                'losses' => $standing->losses,
                'byes' => $standing->byes,
            ],
            'matches' => array_map(function (MatchModel $match) use ($participant): array {
                $first = $match->player_1_id === $participant->id;

                return [
                    'round' => $match->round->round_number,
                    'table' => $match->table_number,
                    'outcome' => $this->text->outcome($match->result, $first ? 1 : 2),
                    'own_score' => $first ? $match->player_1_score : $match->player_2_score,
                    'opponent_score' => $first ? $match->player_2_score : $match->player_1_score,
                    'own_stats' => $first ? $match->player_1_stats : $match->player_2_stats,
                    'texts_by_others' => array_map(
                        fn (array $text): array => ['at' => $this->text->iso($text['at']), 'by' => $text['by']],
                        $this->textsAbout($match, $participant),
                    ),
                ];
            }, $matches),
        ];
    }

    /**
     * @param  list<MatchModel>  $matches
     */
    private function record(ParticipantModel $participant, array $matches): PersonalDataRecordDTO
    {
        $tournament = $participant->tournament;
        $standing = $participant->standing;
        $field = static fn (string $name): string => __('tournaments::personal_data.participants.fields.'.$name);

        $fields = [
            $field('event_date') => $this->text->when($tournament->event?->start_date),
            $field('status') => $participant->status->label(),
        ];

        if ($participant->user_id === null) {
            $fields[$field('name')] = $this->text->text($participant->guest_name);
            $fields[$field('email')] = $this->text->text($participant->guest_email);
            $fields[$field('email_confirmed_at')] = $this->text->when($participant->email_confirmed_at);
        }

        $fields[$field('registered_at')] = $this->text->when($participant->registered_at);
        $fields[$field('checked_in_at')] = $this->text->when($participant->checked_in_at);

        if ($participant->fingerprint !== null) {
            $fields[$field('browser')] = $field('browser_kept');
        }

        if ($standing !== null) {
            $fields[$field('position')] = $standing->rank > 0 ? (string) $standing->rank : $this->text->text(null);
            $fields[$field('points')] = $this->text->number($standing->points);
        }

        foreach ($matches as $match) {
            $label = __('tournaments::personal_data.participants.round', ['number' => $match->round->round_number]);
            $fields[$label] = isset($fields[$label])
                ? $fields[$label].' '.$this->matchSummary($match, $participant, $tournament)
                : $this->matchSummary($match, $participant, $tournament);
        }

        return new PersonalDataRecordDTO(__('tournaments::personal_data.participants.record', ['tournament' => $tournament->name]), $fields);
    }

    private function matchSummary(MatchModel $match, ParticipantModel $participant, TournamentModel $tournament): string
    {
        $seat = $match->player_1_id === $participant->id ? 1 : 2;
        $parts = [$this->text->outcomeLabel($match->result, $seat)];

        if ($match->player_1_score !== null && $match->player_2_score !== null) {
            $parts[] = __('tournaments::personal_data.participants.score', ['score' => $this->text->score($match->player_1_score, $match->player_2_score, $seat)]);
        }

        if ($match->table_number !== null) {
            $parts[] = __('tournaments::personal_data.participants.table', ['number' => $match->table_number]);
        }

        $parts = [...$parts, ...$this->text->stats($tournament, $seat === 1 ? $match->player_1_stats : $match->player_2_stats)];

        foreach ($this->textsAbout($match, $participant) as $text) {
            $parts[] = __('tournaments::personal_data.participants.text_by_'.$text['by'], ['date' => $this->text->when($text['at'])]);
        }

        return implode('. ', $parts).'.';
    }

    /**
     * What somebody else wrote about the match: when, and whether the opponent or the organization
     * did, never the text. What the person wrote is handed over whole by the results source.
     *
     * @return list<array{at: CarbonInterface|null, by: 'opponent'|'organization'}>
     */
    private function textsAbout(MatchModel $match, ParticipantModel $participant): array
    {
        $opponent = $match->player_1_id === $participant->id ? $match->player2?->user_id : $match->player1->user_id;
        $written = $match->history->map(static fn (MatchHistoryModel $entry): array => [$entry->changed_by_id, $entry->changed_at])->all();

        if ($match->report?->dispute_reason !== null) {
            $written[] = [$match->report->disputed_by_id, $match->report->disputed_at];
        }

        $texts = [];
        foreach ($written as [$author, $at]) {
            if ($author === null || $author !== $participant->user_id) {
                $texts[] = ['at' => $at, 'by' => $author !== null && $author === $opponent ? 'opponent' : 'organization'];
            }
        }

        return $texts;
    }
}
