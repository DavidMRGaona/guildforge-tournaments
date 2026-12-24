<?php

declare(strict_types=1);

namespace Modules\Tournaments\Tests\Feature\PeriodActivities;

use App\Application\Authorization\Services\AssociationMembershipServiceInterface;
use App\Application\PeriodActivities\Contracts\PeriodActivitySourceInterface;
use App\Application\PeriodActivities\DTOs\ActivityPeopleDTO;
use App\Application\PeriodActivities\DTOs\PeriodActivityDTO;
use App\Application\PeriodActivities\Services\PeriodActivitiesInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Application\Services\UserServiceInterface;
use App\Domain\PeriodActivities\AttendanceBasis;
use App\Domain\PeriodActivities\Exceptions\InvalidPeriodActivityException;
use App\Domain\PeriodActivities\PeriodActivityAccess;
use App\Domain\PeriodActivities\PeriodActivityKind;
use App\Domain\PeriodActivities\PeriodActivityRule;
use App\Domain\PeriodActivities\ValueObjects\ActivityPeriod;
use App\Infrastructure\Persistence\Eloquent\Models\EventModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Modules\Tournaments\Application\DTOs\RegisterParticipantDTO;
use Modules\Tournaments\Application\Services\ParticipantManagementServiceInterface;
use Modules\Tournaments\Domain\Enums\ParticipantStatus;
use Modules\Tournaments\Domain\Enums\TournamentStatus;
use Modules\Tournaments\Infrastructure\PeriodActivities\TournamentPeriodActivitySource;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\ParticipantModel;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\TournamentModel;
use Modules\Tournaments\Infrastructure\PersonalData\ParticipantEraser;
use Modules\Tournaments\Tests\Support\BuildsPersonalData;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\Support\PeriodActivities\PeriodActivitySourceTestCase;

/**
 * The tournaments held in a period (core#1021): the contract's checks, and what it cannot check, which
 * is whom the module counts, how it says they were counted and who could take part.
 */
final class TournamentPeriodActivitySourceTest extends PeriodActivitySourceTestCase
{
    use BuildsPersonalData;

    protected ?string $moduleName = 'tournaments';

    protected function periodActivitySource(): PeriodActivitySourceInterface
    {
        return $this->app->make(TournamentPeriodActivitySource::class);
    }

    protected function createPeriodActivity(DateTimeImmutable $startsAt): string
    {
        $tournament = $this->held(startsAt: $startsAt);
        $this->arrival($tournament);
        $this->guest($tournament);
        $this->organize($tournament, UserModel::factory()->create());

        return $tournament->id;
    }

    protected function createUncountedPeriodActivity(DateTimeImmutable $startsAt): string
    {
        return $this->held(TournamentStatus::Draft, startsAt: $startsAt)->id;
    }

    public function test_it_says_what_the_event_does_and_leaves_the_price_to_it(): void
    {
        $event = $this->eventAt($this->at('2026-05-16 10:00'), ['location' => 'Local social', 'member_price' => 3, 'non_member_price' => 5]);
        $tournament = $this->finishedTournament(['name' => 'Torneo de primavera'], $event);

        $activity = $this->activityOf($tournament);

        $this->assertSame(PeriodActivityKind::Tournament, $activity->kind);
        $this->assertSame('Torneo de primavera', $activity->title);
        $this->assertSame($this->at('2026-05-16 10:00')->getTimestamp(), $activity->startsAt->getTimestamp());
        $this->assertSame($this->at('2026-05-16 16:00')->getTimestamp(), $activity->endsAt?->getTimestamp());
        $this->assertSame('Local social', $activity->place);
        $this->assertSame((string) $event->id, $activity->eventId);
        $this->assertNull($activity->price);
        $this->assertNull($activity->campaign);
        $this->assertNull($activity->gameSystem);
    }

    public function test_an_end_stored_before_the_start_is_not_known(): void
    {
        $event = $this->eventAt($this->at('2026-05-16 10:00'));
        $event->update(['end_date' => $event->start_date->copy()->subMinutes(15)]);

        $this->assertNull($this->activityOf($this->finishedTournament([], $event))->endsAt);
    }

    public function test_only_tournaments_the_site_shows_are_reported(): void
    {
        $shown = array_map(
            fn (TournamentStatus $status): string => $this->held($status)->id,
            [TournamentStatus::RegistrationOpen, TournamentStatus::RegistrationClosed, TournamentStatus::InProgress, TournamentStatus::Finished],
        );
        $this->held(TournamentStatus::Cancelled);
        $this->held(TournamentStatus::Draft);
        $this->finishedTournament([], $this->eventAt($this->at('2026-05-16 17:00'), ['is_published' => false]));

        $this->assertEqualsCanonicalizing($shown, array_map(
            static fn (PeriodActivityDTO $activity): string => $activity->id,
            $this->periodActivitySource()->activities($this->in2026()),
        ));
    }

    #[TestWith([TournamentStatus::RegistrationOpen])]
    #[TestWith([TournamentStatus::InProgress])]
    #[TestWith([TournamentStatus::Finished])]
    public function test_without_check_in_whoever_has_a_confirmed_place_counts(TournamentStatus $status): void
    {
        // Whoever is registered still waits for the organization's approval
        $tournament = $this->held($status, ['requires_manual_confirmation' => true]);
        $accounts = [
            $this->registration($tournament, ParticipantStatus::Confirmed)->user_id,
            // The panel may note an arrival anyway
            $this->arrival($tournament)->user_id,
        ];
        $this->guest($tournament);
        foreach ([ParticipantStatus::Registered, ParticipantStatus::Withdrawn, ParticipantStatus::Disqualified, ParticipantStatus::Expired] as $without) {
            $this->registration($tournament, $without);
            $this->guest($tournament, email: $without->value.'@example.com', attributes: ['status' => $without->value]);
        }

        $attendance = $this->activityOf($tournament)->attendance;

        $this->assertSame(AttendanceBasis::ConfirmedRegistrations, $attendance->basis);
        $this->assertPeople($accounts, 1, $attendance->people);
    }

    #[TestWith([TournamentStatus::InProgress])]
    #[TestWith([TournamentStatus::Finished])]
    public function test_with_check_in_whoever_arrived_counts_whatever_happened_to_them_later(TournamentStatus $status): void
    {
        $tournament = $this->held($status, ['requires_check_in' => true]);
        $accounts = [
            $this->arrival($tournament)->user_id,
            $this->arrival($tournament, ParticipantStatus::Withdrawn)->user_id,
            $this->arrival($tournament, ParticipantStatus::Disqualified)->user_id,
        ];
        $this->guest($tournament, attributes: ['status' => ParticipantStatus::CheckedIn->value, 'checked_in_at' => now()]);
        $this->guest($tournament, email: 'left@example.com', attributes: ['status' => ParticipantStatus::Withdrawn->value, 'checked_in_at' => now()]);
        // They never came
        foreach (ParticipantStatus::cases() as $absent) {
            if ($absent !== ParticipantStatus::CheckedIn) {
                $this->registration($tournament, $absent);
            }
        }

        $attendance = $this->activityOf($tournament)->attendance;

        $this->assertSame(AttendanceBasis::Actual, $attendance->basis);
        $this->assertPeople($accounts, 2, $attendance->people);
    }

    #[TestWith([TournamentStatus::RegistrationOpen])]
    #[TestWith([TournamentStatus::RegistrationClosed])]
    public function test_early_arrivals_say_nothing_before_either_starts(TournamentStatus $status): void
    {
        $this->travelTo($this->at('2026-05-16 16:59'));
        $tournament = $this->held($status, ['requires_check_in' => true, 'requires_manual_confirmation' => true]);
        $accounts = [
            $this->registration($tournament, ParticipantStatus::Confirmed)->user_id,
            $this->arrival($tournament)->user_id,
        ];
        $this->arrival($tournament, ParticipantStatus::Withdrawn);
        // Still to be approved
        $this->registration($tournament, ParticipantStatus::Registered);

        $attendance = $this->activityOf($tournament)->attendance;

        $this->assertSame(AttendanceBasis::ConfirmedRegistrations, $attendance->basis);
        $this->assertPeople($accounts, 0, $attendance->people);
    }

    /** Nothing starts nor closes a tournament on its own: the organization may play it without the site */
    #[TestWith([TournamentStatus::InProgress, '2026-05-16 16:50'])]
    #[TestWith([TournamentStatus::RegistrationOpen, '2026-05-16 17:00'])]
    #[TestWith([TournamentStatus::RegistrationClosed, '2027-01-15 12:00'])]
    public function test_arrivals_count_once_the_tournament_or_its_event_starts(TournamentStatus $status, string $now): void
    {
        $this->travelTo($this->at($now));
        $tournament = $this->held($status, ['requires_check_in' => true]);
        $accounts = [
            $this->arrival($tournament)->user_id,
            $this->arrival($tournament, ParticipantStatus::Withdrawn)->user_id,
        ];
        foreach (range(1, 3) as $ignored) {
            $this->registration($tournament, ParticipantStatus::Registered);
        }

        $attendance = $this->activityOf($tournament)->attendance;

        $this->assertSame(AttendanceBasis::Actual, $attendance->basis);
        $this->assertPeople($accounts, 0, $attendance->people);
    }

    /**
     * What the organization adds from the panel stays «registered», and so did the web's registrations
     * before they were admitted on their own.
     */
    #[TestWith([true])]
    #[TestWith([false])]
    public function test_a_registration_with_nothing_pending_is_a_confirmed_place(bool $checkIn): void
    {
        $tournament = $this->held(attributes: ['requires_check_in' => $checkIn, 'allow_guests' => true]);
        $service = $this->app->make(ParticipantManagementServiceInterface::class);
        $user = UserModel::factory()->create();
        $service->registerByOrganization(new RegisterParticipantDTO(tournamentId: $tournament->id, userId: (string) $user->id));
        // Added with only a name: there is no address to confirm
        $service->registerByOrganization(new RegisterParticipantDTO(tournamentId: $tournament->id, guestName: 'Invitada'));
        $this->guest($tournament, attributes: ['status' => ParticipantStatus::Registered->value]);
        // Never followed the link sent to them
        $this->guest($tournament, email: 'pending@example.com', attributes: ['status' => ParticipantStatus::Registered->value, 'email_confirmed_at' => null]);
        $this->registration($tournament, ParticipantStatus::Withdrawn);

        $before = $this->activityOf($tournament)->attendance;

        $this->assertSame(AttendanceBasis::ConfirmedRegistrations, $before->basis);
        $this->assertPeople([(string) $user->id], 2, $before->people);

        // Without their addresses, the one who never confirmed is still told from the rest
        $this->app->make(ParticipantEraser::class)->guests(static fn (Builder $guests): Builder => $guests->where('tournament_id', $tournament->id));
        $this->assertEquals($before, $this->activityOf($tournament)->attendance);
    }

    /** A tournament that was played had people in it: without a single arrival, nobody noted who came */
    public function test_a_tournament_held_without_noting_any_arrival_falls_back_to_its_registrations(): void
    {
        $tournament = $this->held(attributes: ['requires_check_in' => true, 'requires_manual_confirmation' => true]);
        $player = $this->registration($tournament, ParticipantStatus::Confirmed);

        $attendance = $this->activityOf($tournament)->attendance;

        $this->assertSame(AttendanceBasis::ConfirmedRegistrations, $attendance->basis);
        $this->assertPeople([$player->user_id], 0, $attendance->people);
    }

    /**
     * Somebody with a withdrawn registration of their account takes over the one they made as a guest,
     * already arrived: both rows keep the arrival, and they are one person. So they are if they then
     * withdraw and come back, which starts their arrival anew.
     */
    #[TestWith([false, true])]
    #[TestWith([false, false])]
    #[TestWith([true, true])]
    #[TestWith([true, false])]
    public function test_a_guest_who_arrived_and_moved_to_their_account_counts_once(bool $comesBack, bool $signedUpOnTheSite): void
    {
        $this->travelTo($this->at('2026-05-16 15:00'));
        $tournament = $this->held(TournamentStatus::RegistrationOpen, ['allow_guests' => true, 'requires_check_in' => true]);
        $user = UserModel::factory()->create(['email' => 'ana@example.com']);
        $own = $this->enroll($tournament, $user, ParticipantStatus::Withdrawn);
        $this->travel(5)->minutes();
        // Whoever the organization adds is sent no link
        $guest = $this->guest($tournament, attributes: ['confirmation_sent_at' => $signedUpOnTheSite ? now()->subDays(3) : null]);
        $service = $this->app->make(ParticipantManagementServiceInterface::class);
        $register = new RegisterParticipantDTO(tournamentId: $tournament->id, userId: (string) $user->id);
        $service->checkIn($guest->id);
        $service->register($register);
        $this->assertNotNull($guest->refresh()->checked_in_at, 'The row left behind keeps the arrival.');
        if ($comesBack) {
            $service->withdraw($own->id);
            $service->register($register);
            $this->travel(5)->minutes();
            $service->checkIn($own->id);
        }
        $tournament->update(['status' => TournamentStatus::InProgress]);

        $attendance = $this->activityOf($tournament)->attendance;

        $this->assertSame(AttendanceBasis::Actual, $attendance->basis);
        $this->assertPeople([(string) $user->id], 0, $attendance->people);
    }

    /**
     * Dates alike do not make one person of a guest and somebody with an account who took over a guest's
     * registration, or was added by the organization at the same time.
     *
     * @param  array<string, string|null>  $account
     * @param  array<string, string|null>  $guest
     */
    #[TestWith([['confirmation_sent_at' => '2026-05-01 10:00'], ['confirmation_sent_at' => '2026-05-01 10:01']])]
    #[TestWith([['confirmation_sent_at' => '2026-05-01 10:00'], ['confirmation_sent_at' => '2026-05-01 10:00', 'email_confirmed_at' => '2026-05-01 12:01']])]
    #[TestWith([['confirmation_sent_at' => '2026-05-01 10:00'], ['confirmation_sent_at' => '2026-05-01 10:00', 'status' => 'checked_in']])]
    #[TestWith([['confirmation_sent_at' => null, 'created_at' => '2026-05-01 12:00'], []])]
    #[TestWith([['confirmation_sent_at' => null, 'email_confirmed_at' => null], ['email_confirmed_at' => null]])]
    public function test_a_guest_who_arrived_and_left_is_not_taken_for_somebody_else(array $account, array $guest): void
    {
        $tournament = $this->held(attributes: ['requires_check_in' => true]);
        $arrival = $this->arrival($tournament);
        $arrival->forceFill(['checked_in_at' => '2026-05-16 16:30', 'email_confirmed_at' => '2026-05-01 12:00', ...$account])->save();
        $this->guest($tournament, attributes: [
            'status' => ParticipantStatus::Withdrawn->value,
            'checked_in_at' => '2026-05-16 16:30',
            'email_confirmed_at' => '2026-05-01 12:00',
            ...$guest,
        ]);

        $this->assertPeople([$arrival->user_id], 1, $this->activityOf($tournament)->attendance->people);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_erasing_the_guests_does_not_change_the_figure(bool $checkIn): void
    {
        $tournament = $this->held(attributes: ['requires_check_in' => $checkIn]);
        $arrived = ['status' => ParticipantStatus::CheckedIn->value, 'checked_in_at' => now()];
        $this->guest($tournament, attributes: $arrived);
        $this->guest($tournament, email: null, attributes: $arrived);
        $before = $this->activityOf($tournament)->attendance;

        $this->app->make(ParticipantEraser::class)->guests(static fn (Builder $guests): Builder => $guests->where('tournament_id', $tournament->id));

        $this->assertDatabaseMissing('tournaments_participants', ['guest_email' => 'ana@example.com']);
        $this->assertPeople([], 2, $before->people);
        $this->assertEquals($before, $this->activityOf($tournament)->attendance);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_a_deactivated_or_anonymized_account_still_counts(bool $checkIn): void
    {
        $tournament = $this->held(attributes: ['requires_check_in' => $checkIn]);
        [$active, $deactivated, $anonymized] = UserModel::factory()->count(3)->create()->all();
        foreach ([$active, $deactivated, $anonymized] as $user) {
            $this->arrival($tournament, user: $user);
            $this->organize($tournament, $user);
        }

        $deactivated->delete();
        $this->app->make(UserServiceInterface::class)->anonymize((string) $anonymized->id);

        $everybody = [(string) $active->id, (string) $deactivated->id, (string) $anonymized->id];
        $reported = $this->activityOf($tournament);
        $this->assertPeople($everybody, 0, $reported->attendance->people);
        $this->assertPeople($everybody, 0, $reported->volunteers);

        // What a consumer gets, through the core's reader
        $result = $this->app->make(PeriodActivitiesInterface::class)->activities($this->in2026())->find(TournamentPeriodActivitySource::TYPE);
        $this->assertTrue($result?->isRead());
        $this->assertCount(1, $result->activities);
        $known = [(string) $active->id, (string) $deactivated->id];
        $this->assertPeople($known, 0, $result->activities[0]->attendance->people, unidentified: 1);
        $this->assertPeople($known, 0, $result->activities[0]->volunteers, unidentified: 1);
    }

    public function test_the_organizers_are_the_volunteers_and_do_not_attend(): void
    {
        $tournament = $this->held();
        $organizer = UserModel::factory()->create();
        $this->organize($tournament, $organizer);
        $this->organize($this->held(), UserModel::factory()->create());

        $activity = $this->activityOf($tournament);

        $this->assertPeople([(string) $organizer->id], 0, $activity->volunteers);
        $this->assertPeople([], 0, $activity->attendance->people);
    }

    /** The organization is optional in the panel: an empty one says nobody wrote it down, not that nobody ran it */
    public function test_a_tournament_without_organizers_does_not_know_its_volunteers(): void
    {
        $this->assertNull($this->activityOf($this->held())->volunteers);
    }

    /**
     * @param  list<string>|null  $roles
     */
    #[TestWith([true, null, PeriodActivityAccess::Open])]
    #[TestWith([true, ['socio'], PeriodActivityAccess::Open])]
    #[TestWith([false, null, PeriodActivityAccess::AccountOnly])]
    #[TestWith([false, [], PeriodActivityAccess::AccountOnly])]
    #[TestWith([false, ['socio'], PeriodActivityAccess::MembersOnly])]
    #[TestWith([false, ['socio', 'socio'], PeriodActivityAccess::MembersOnly])]
    #[TestWith([false, ['socio', 'editor'], PeriodActivityAccess::AccountOnly])]
    #[TestWith([false, ['member'], PeriodActivityAccess::AccountOnly])]
    public function test_who_could_take_part(bool $guests, ?array $roles, PeriodActivityAccess $access): void
    {
        $tournament = $this->held(attributes: ['allow_guests' => $guests, 'allowed_roles' => $roles]);

        $this->assertSame($access, $this->activityOf($tournament)->access);
    }

    public function test_the_role_of_the_association_is_the_one_the_site_chose(): void
    {
        $this->app->make(SettingsServiceInterface::class)->set(AssociationMembershipServiceInterface::SETTING_KEY, 'asociado');
        $chosen = $this->held(attributes: ['allowed_roles' => ['asociado']]);
        $another = $this->held(attributes: ['allowed_roles' => ['socio']]);

        $this->assertSame(PeriodActivityAccess::MembersOnly, $this->activityOf($chosen)->access);
        $this->assertSame(PeriodActivityAccess::AccountOnly, $this->activityOf($another)->access);
    }

    public function test_a_broken_tournament_is_told_by_its_id(): void
    {
        $tournament = $this->held(attributes: ['name' => ' ']);

        try {
            $this->periodActivitySource()->activities($this->in2026());
            $this->fail('A tournament without a name cannot be reported.');
        } catch (InvalidPeriodActivityException $exception) {
            $this->assertSame(PeriodActivityRule::BlankTitle, $exception->rule);
            $this->assertSame($tournament->id, $exception->activityId);
        }
    }

    public function test_what_cannot_be_read_goes_up_and_the_core_takes_it_as_failed(): void
    {
        $this->held();
        $membership = $this->createStub(AssociationMembershipServiceInterface::class);
        $membership->method('roleName')->willThrowException(new RuntimeException('unreadable'));
        $this->app->instance(AssociationMembershipServiceInterface::class, $membership);

        $result = $this->app->make(PeriodActivitiesInterface::class)->activities($this->in2026())->find(TournamentPeriodActivitySource::TYPE);

        $this->assertNotNull($result);
        $this->assertFalse($result->isRead());
    }

    /** The instant the site's clocks show that time */
    private function at(string $wallTime): DateTimeImmutable
    {
        return $this->app->make(TimezoneServiceInterface::class)->fromDisplayWallTime($wallTime);
    }

    private function in2026(): ActivityPeriod
    {
        return new ActivityPeriod($this->at('2026-01-01 00:00'), $this->at('2027-01-01 00:00'));
    }

    /**
     * A tournament of a published event of 2026.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function held(TournamentStatus $status = TournamentStatus::Finished, array $attributes = [], ?DateTimeImmutable $startsAt = null): TournamentModel
    {
        return $this->tournament($status, $attributes, $this->eventAt($startsAt ?? $this->at('2026-05-16 17:00')));
    }

    /**
     * @param  array<string, mixed>  $attributes
     */
    private function eventAt(DateTimeImmutable $startsAt, array $attributes = []): EventModel
    {
        return EventModel::factory()->published()->create(['start_date' => $startsAt, 'end_date' => $startsAt->modify('+6 hours'), ...$attributes]);
    }

    private function registration(TournamentModel $tournament, ParticipantStatus $status): ParticipantModel
    {
        return $this->enroll($tournament, UserModel::factory()->create(), $status);
    }

    /** Somebody with an account who was checked in, and what became of them since */
    private function arrival(TournamentModel $tournament, ParticipantStatus $status = ParticipantStatus::CheckedIn, ?UserModel $user = null): ParticipantModel
    {
        $participant = $this->enroll($tournament, $user ?? UserModel::factory()->create(), $status);
        $participant->update(['checked_in_at' => now()]);

        return $participant;
    }

    private function activityOf(TournamentModel $tournament): PeriodActivityDTO
    {
        foreach ($this->periodActivitySource()->activities($this->in2026()) as $activity) {
            if ($activity->id === Str::lower($tournament->id)) {
                return $activity;
            }
        }

        $this->fail('The tournament is not reported.');
    }

    /**
     * @param  list<string|null>  $userIds
     */
    private function assertPeople(array $userIds, int $guests, ?ActivityPeopleDTO $people, int $unidentified = 0): void
    {
        $this->assertNotNull($people);
        $this->assertEqualsCanonicalizing($userIds, $people->userIds);
        $this->assertSame($guests, $people->guests);
        $this->assertSame($unidentified, $people->unidentified);
    }
}
