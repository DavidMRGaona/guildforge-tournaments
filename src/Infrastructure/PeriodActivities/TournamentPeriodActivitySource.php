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
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Database\Eloquent\Collection;
use Illuminate\Support\Facades\DB;
use LogicException;
use Modules\Tournaments\Domain\Enums\ParticipantStatus;
use Modules\Tournaments\Domain\Enums\TournamentStatus;
use Modules\Tournaments\Domain\Services\Clock;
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
 * - without it, whoever has a confirmed place;
 * - with check-in, but before it starts or when no arrival was ever noted, a 0 would not be an
 *   attendance: the confirmed places are given instead, and said to be so.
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
        private Clock $clock,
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
        $now = $this->clock->now();

        return array_values($tournaments->map(static fn (TournamentModel $tournament): PeriodActivityDTO => PeriodActivityDTO::locate(
            $tournament->id,
            static fn (): PeriodActivityDTO => self::activity($tournament, $organizers[$tournament->id] ?? [], $memberRole, $now),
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
                'participants:id,tournament_id,user_id,status,checked_in_at,email_confirmed_at,confirmation_sent_at,created_at',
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
    private static function activity(TournamentModel $tournament, array $organizers, ?string $memberRole, DateTimeImmutable $now): PeriodActivityDTO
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
            attendance: self::attendance($tournament, $startsAt <= $now),
            // The organization is optional in the panel: with none written down, who ran it is not known
            volunteers: $organizers === [] ? null : new ActivityPeopleDTO($organizers),
            place: $event->location,
            eventId: $tournament->event_id,
            access: self::access($tournament, $memberRole),
        );
    }

    /**
     * Nothing starts nor closes a tournament on its own, and one may be played without the site: once
     * its event starts, the arrivals noted are the attendance whatever its status says.
     */
    private static function attendance(TournamentModel $tournament, bool $eventHasStarted): ActivityAttendanceDTO
    {
        $hasStarted = $eventHasStarted || in_array($tournament->status, [TournamentStatus::InProgress, TournamentStatus::Finished], true);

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
     * Whoever arrived, each once: a guest's registration that an account took over does not count, since
     * the account's own says it all.
     *
     * @return Collection<int, ParticipantModel>
     */
    private static function arrivals(TournamentModel $tournament): Collection
    {
        $accounts = $tournament->participants->whereNotNull('user_id');

        return $tournament->participants
            ->whereNotNull('checked_in_at')
            ->reject(static fn (ParticipantModel $participant): bool => $participant->user_id === null
                && $participant->status === ParticipantStatus::Withdrawn
                && $accounts->contains(static fn (ParticipantModel $account): bool => self::tookOver($account, $participant)));
    }

    /**
     * An account with a withdrawn registration of its own takes over a guest's by copying it, and leaves
     * the guest's row behind, withdrawn and with nobody in it. When the address was confirmed and the
     * link sent are never changed afterwards, unlike the arrival, so they tell that row from another
     * guest who left. With no link sent, a confirmation dated when the account's registration was made
     * is its own and not a copy, as in ParticipantModel::scopeClaimedByAnAccount().
     */
    private static function tookOver(ParticipantModel $account, ParticipantModel $guest): bool
    {
        $confirmedAt = $account->email_confirmed_at?->getTimestamp();
        $sentAt = $account->confirmation_sent_at?->getTimestamp();

        return $confirmedAt !== null
            && $confirmedAt === $guest->email_confirmed_at?->getTimestamp()
            && $sentAt === $guest->confirmation_sent_at?->getTimestamp()
            && ($sentAt !== null || $confirmedAt !== $account->created_at?->getTimestamp());
    }

    /**
     * Confirmed, checked in, or registered with nothing pending: neither the organization's approval nor
     * a guest's confirmation of their address. The last ones stay registered until they arrive when there
     * is check-in, when the organization adds them, and in tournaments that started before registrations
     * were admitted on their own.
     */
    private static function hasConfirmedPlace(ParticipantModel $participant, TournamentModel $tournament): bool
    {
        if ($participant->status->canPlay()) {
            return true;
        }

        return $participant->status === ParticipantStatus::Registered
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
