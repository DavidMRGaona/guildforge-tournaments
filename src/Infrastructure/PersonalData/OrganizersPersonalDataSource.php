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
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\TournamentModel;

/**
 * The tournaments the person organizes, and those whose notices go to their address: it starts as
 * the address of the account that set the tournament up, so it is a copy of it.
 *
 * Erasing empties the address (the module mails nobody then, and the form asks for another one) and
 * keeps who organized as an id, so the number of people who did stays the same.
 */
final readonly class OrganizersPersonalDataSource implements PersonalDataSourceInterface
{
    public function __construct(
        private PersonalDataText $text,
        private PersonTournamentLocks $locks,
    ) {}

    public function key(): string
    {
        return 'tournaments.organizers';
    }

    public function label(): string
    {
        return __('tournaments::personal_data.organizers.label');
    }

    public function describe(): array
    {
        return [new PersonalDataCategoryDTO(
            __('tournaments::personal_data.organizers.categories.organization'),
            __('tournaments::personal_data.organizers.categories.organization_purpose'),
            PersonalDataLegalBasis::LegitimateInterests,
        )];
    }

    public function exportFor(PersonalDataSubject $subject): PersonalDataExportDTO
    {
        $userId = $subject->userId();
        $email = $subject->email();

        $organized = $userId === null ? new Collection : TournamentModel::query()
            ->whereIn('id', DB::table('tournaments_organizers')->where('user_id', $userId)->select('tournament_id'))
            ->with('event')
            ->orderBy('created_at')
            ->orderBy('id')
            ->get();
        $notices = $email === null ? new Collection : $this->mailedTo($email)->with('event')->orderBy('created_at')->orderBy('id')->get();

        if ($organized->isEmpty() && $notices->isEmpty()) {
            return PersonalDataExportDTO::nothing();
        }

        $field = static fn (string $name): string => __('tournaments::personal_data.organizers.fields.'.$name);
        $records = [];

        foreach ($organized as $tournament) {
            $records[] = new PersonalDataRecordDTO(__('tournaments::personal_data.organizers.records.organized', ['tournament' => $tournament->name]), [
                $field('event_date') => $this->text->when($tournament->event?->start_date),
            ]);
        }
        foreach ($notices as $tournament) {
            $records[] = new PersonalDataRecordDTO(__('tournaments::personal_data.organizers.records.notices', ['tournament' => $tournament->name]), [
                $field('event_date') => $this->text->when($tournament->event?->start_date),
                $field('email') => trim($tournament->notification_email),
            ]);
        }

        return new PersonalDataExportDTO([
            'organized' => array_values($organized->map($this->tournament(...))->all()),
            'notices' => array_values($notices->map(fn (TournamentModel $tournament): array => [
                ...$this->tournament($tournament),
                'email' => trim($tournament->notification_email),
            ])->all()),
        ], $records);
    }

    public function eraseFor(PersonalDataSubject $subject): PersonalDataErasureDTO
    {
        $email = $subject->email();

        if ($email !== null) {
            $this->locks->hold($subject);

            // Without touching when the tournament last changed: that may be when it was cancelled
            $this->mailedTo($email)->toBase()->update(['notification_email' => '']);
        }

        return PersonalDataErasureDTO::anonymized();
    }

    /**
     * @return Builder<TournamentModel>
     */
    private function mailedTo(#[\SensitiveParameter] string $email): Builder
    {
        return TournamentModel::query()->whereRaw('LOWER(TRIM(notification_email)) = ?', [$email]);
    }

    /**
     * @return array{id: string, name: string, event_starts_at: string|null}
     */
    private function tournament(TournamentModel $tournament): array
    {
        return [
            'id' => $tournament->id,
            'name' => $tournament->name,
            'event_starts_at' => $this->text->iso($tournament->event?->start_date),
        ];
    }
}
