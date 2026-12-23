<?php

declare(strict_types=1);

namespace Modules\Tournaments\Infrastructure\PeriodActivities;

use App\Application\Authorization\Services\AssociationMembershipServiceInterface;
use App\Application\PeriodActivities\Contracts\PeriodActivitySourceInterface;
use App\Application\PeriodActivities\DTOs\ActivityAttendanceDTO;
use App\Application\PeriodActivities\DTOs\ActivityPeopleDTO;
use App\Application\PeriodActivities\DTOs\PeriodActivityDTO;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\PeriodActivities\PeriodActivityAccess;
use App\Domain\PeriodActivities\PeriodActivityKind;
use App\Domain\PeriodActivities\ValueObjects\ActivityPeriod;
use App\Infrastructure\Persistence\Eloquent\Models\EventModel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;
use Modules\Tournaments\Domain\Enums\ParticipantStatus;
use Modules\Tournaments\Domain\Enums\TournamentStatus;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\ParticipantModel;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\TournamentModel;

/**
 * The tournaments held in a period, for whoever writes the association's report (core#1021): those of
 * the public listing whose event is published. A tournament has no date, place or price of its own:
 * the first two are its event's, and the price is left to the event, which is reported too.
 *
 * It counts registrations, never recipients: a guest whose address was erased, or an account
 * deactivated or anonymized since, took part all the same, and the figure of a year must not go down
 * with time. That is what tells it apart from TournamentEventParticipantSource, which looks for people
 * to write to.
 *
 * Who attended:
 *
 * - with check-in, whoever arrived, also when they withdrew or were disqualified later;
 * - without it, whoever has a confirmed place, which is who can be paired: confirmed or checked in;
 * - with check-in, but before the tournament starts or when no arrival was ever noted, a 0 would not
 *   be an attendance: the confirmed places are given instead, and said to be so.
 *
 * The volunteers are its organizers, by id, although no page shows them: only totals leave the contract.
 */
final readonly class TournamentPeriodActivitySource implements PeriodActivitySourceInterface
{
    /** Stored by whoever builds on it: never changes. */
    public const string TYPE = 'tournaments.tournament';

    public function __construct(
        private TimezoneServiceInterface $timezone,
        private AssociationMembershipServiceInterface $membership,
    ) {}

    public function type(): string
    {
        return self::TYPE;
    }

    public function label(): string
    {
        return __('tournaments::messages.period_activities.label');
    }

    public function activities(ActivityPeriod $period): array
    {
        $tournaments = $this->heldIn($period);
        if ($tournaments->isEmpty()) {
            return [];
        }

        $organizers = $this->organizersOf($tournaments);
        $memberRole = $this->membership->roleName();

        return array_values($tournaments->map(static fn (TournamentModel $tournament): PeriodActivityDTO => PeriodActivityDTO::locate(
            $tournament->id,
            static fn (): PeriodActivityDTO => self::activity($tournament, $organizers[$tournament->id] ?? [], $memberRole),
        ))->all());
    }

    /**
     * @return Collection<int, TournamentModel>
     */
    private function heldIn(ActivityPeriod $period): Collection
    {
        return TournamentModel::query()
            ->publiclyListed()
            ->whereHas('event', fn (Builder $event): Builder => $event
                ->where('is_published', true)
                ->where('start_date', '>=', $this->timezone->toStorage($period->start))
                ->where('start_date', '<', $this->timezone->toStorage($period->end)))
            ->with([
                'event:id,start_date,end_date,location',
                'participants:id,tournament_id,user_id,status,checked_in_at,email_confirmed_at,confirmation_sent_at',
            ])
            ->orderBy(EventModel::query()->select('start_date')->whereColumn('events.id', 'tournaments_tournaments.event_id'))
            ->orderBy('id')
            ->get(['id', 'event_id', 'name', 'status', 'allow_guests', 'allowed_roles', 'requires_check_in', 'requires_manual_confirmation']);
    }

    /**
     * Read from the table, never through the accounts: that would leave the deactivated ones out.
     *
     * @param  Collection<int, TournamentModel>  $tournaments
     * @return array<string, list<string>> Account ids by tournament
     */
    private function organizersOf(Collection $tournaments): array
    {
        $organizers = [];
        foreach (DB::table('tournaments_organizers')->whereIn('tournament_id', $tournaments->modelKeys())->get(['tournament_id', 'user_id']) as $row) {
            $organizers[(string) $row->tournament_id][] = (string) $row->user_id;
        }

        return $organizers;
    }

    /**
     * @param  list<string>  $organizers
     */
    private static function activity(TournamentModel $tournament, array $organizers, ?string $memberRole): PeriodActivityDTO
    {
        $event = $tournament->event ?? throw new LogicException('The tournament has no event.');
        $startsAt = $event->start_date->toDateTimeImmutable();
        $endsAt = $event->end_date->toDateTimeImmutable();

        return new PeriodActivityDTO(
            id: $tournament->id,
            kind: PeriodActivityKind::Tournament,
            title: $tournament->name,
            startsAt: $startsAt,
            // Stored without an offset, the hour lived twice in October may read backwards
            endsAt: $endsAt < $startsAt ? null : $endsAt,
            attendance: self::attendance($tournament),
            // The organization is optional in the panel: with none written down, who ran it is not known
            volunteers: $organizers === [] ? null : new ActivityPeopleDTO($organizers),
            place: $event->location,
            eventId: $tournament->event_id,
            access: self::access($tournament, $memberRole),
        );
    }

    private static function attendance(TournamentModel $tournament): ActivityAttendanceDTO
    {
        $hasStarted = in_array($tournament->status, [TournamentStatus::InProgress, TournamentStatus::Finished], true);

        if ($tournament->requires_check_in && $hasStarted) {
            $arrivals = self::arrivals($tournament);

            if ($arrivals->isNotEmpty()) {
                return ActivityAttendanceDTO::actual(self::people($arrivals));
            }
        }

        return ActivityAttendanceDTO::confirmedRegistrations(self::people(
            $tournament->participants->filter(static fn (ParticipantModel $participant): bool => self::hasConfirmedPlace($participant, $tournament)),
        ));
    }

    /**
     * Whoever arrived, each once. An account that takes over a guest's registration while it has a
     * withdrawn one of its own copies the arrival and leaves the guest's row behind, withdrawn and with
     * nobody in it: the three dates it copied tell that row from another guest who left.
     *
     * @return Collection<int, ParticipantModel>
     */
    private static function arrivals(TournamentModel $tournament): Collection
    {
        $arrived = $tournament->participants->whereNotNull('checked_in_at');
        $dates = static fn (ParticipantModel $participant): string => implode('|', [
            $participant->checked_in_at?->getTimestamp(),
            $participant->email_confirmed_at?->getTimestamp(),
            $participant->confirmation_sent_at?->getTimestamp(),
        ]);
        $ofAccounts = $arrived->whereNotNull('user_id')->map($dates)->all();

        return $arrived->reject(static fn (ParticipantModel $participant): bool => $participant->user_id === null
            && $participant->status === ParticipantStatus::Withdrawn
            && in_array($dates($participant), $ofAccounts, true));
    }

    /**
     * Confirmed or checked in: who can be paired. In a tournament with check-in that nobody has to
     * approve, a registration with nothing else pending stays registered until the person arrives, and
     * its place is as firm. Registered means anything else elsewhere: waiting for the organization, or
     * for a guest to confirm their address.
     */
    private static function hasConfirmedPlace(ParticipantModel $participant, TournamentModel $tournament): bool
    {
        if ($participant->status->canPlay()) {
            return true;
        }

        return $participant->status === ParticipantStatus::Registered
            && $tournament->requires_check_in
            && ! $tournament->requires_manual_confirmation
            && ($participant->user_id !== null || $participant->email_confirmed_at !== null);
    }

    /**
     * @param  Collection<int, ParticipantModel>  $participants
     */
    private static function people(Collection $participants): ActivityPeopleDTO
    {
        /** @var list<string> $userIds */
        $userIds = $participants->pluck('user_id')->filter()->values()->all();

        // One row per account and tournament: the rest have none
        return new ActivityPeopleDTO($userIds, $participants->count() - count($userIds));
    }

    private static function access(TournamentModel $tournament, ?string $memberRole): PeriodActivityAccess
    {
        return match (true) {
            $tournament->allow_guests => PeriodActivityAccess::Open,
            $memberRole !== null && array_values(array_unique($tournament->allowed_roles ?? [])) === [$memberRole] => PeriodActivityAccess::MembersOnly,
            default => PeriodActivityAccess::AccountOnly,
        };
    }
}
