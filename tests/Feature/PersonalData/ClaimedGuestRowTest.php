<?php

declare(strict_types=1);

namespace Modules\Tournaments\Tests\Feature\PersonalData;

use App\Application\Activity\DTOs\ActivityFactDTO;
use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Application\Services\UserServiceInterface;
use App\Application\SiteNotifications\Services\NoticesNamingPeopleInterface;
use App\Domain\PersonalData\ValueObjects\PersonReference;
use App\Domain\Privacy\Enums\RetentionPeriodKey;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Carbon\CarbonImmutable;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Tournaments\Application\DTOs\RegisterParticipantDTO;
use Modules\Tournaments\Application\DTOs\Response\ParticipantResponseDTO;
use Modules\Tournaments\Application\Services\ParticipantManagementServiceInterface;
use Modules\Tournaments\Application\Services\TournamentQueryServiceInterface;
use Modules\Tournaments\Console\Commands\AnonymizeGuestsCommand;
use Modules\Tournaments\Domain\Entities\Participant;
use Modules\Tournaments\Domain\Enums\GuestAccountPolicy;
use Modules\Tournaments\Domain\Enums\ParticipantStatus;
use Modules\Tournaments\Domain\Enums\TournamentStatus;
use Modules\Tournaments\Domain\Repositories\ParticipantRepositoryInterface;
use Modules\Tournaments\Domain\ValueObjects\ParticipantId;
use Modules\Tournaments\Infrastructure\Activity\TournamentActivitySource;
use Modules\Tournaments\Infrastructure\EventParticipants\TournamentEventParticipantSource;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\ParticipantModel;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\TournamentModel;
use Modules\Tournaments\Tests\Support\BuildsPersonalData;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\Support\Modules\ModuleTestCase;
use Tests\Support\Privacy\FakeRetentionPolicy;
use Tests\Support\SiteNotifications\AssertsNamedPeople;

/**
 * Somebody with a withdrawn registration of their account takes over the one they made as a guest:
 * the account's row plays and the guest's stays behind, withdrawn and without the person.
 */
final class ClaimedGuestRowTest extends ModuleTestCase
{
    use AssertsNamedPeople;
    use BuildsPersonalData;

    protected ?string $moduleName = 'tournaments';

    protected bool $autoEnableModule = true;

    private CarbonImmutable $now;

    private TournamentModel $open;

    private UserModel $user;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('es');
        // The address of an account may sign up as a guest
        config()->set('modules.settings.tournaments', ['guest_accounts' => ['mode' => GuestAccountPolicy::AllowGuest->value]]);
        $this->now = CarbonImmutable::parse('2026-11-02 10:00:00', 'Europe/Madrid');
        $this->travelTo($this->now);

        $this->open = $this->tournament(TournamentStatus::RegistrationOpen, ['allow_guests' => true]);
        $this->user = UserModel::factory()->create(['email' => 'ana@example.com']);
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_the_guest_row_left_behind_keeps_nothing_of_the_person(bool $confirmed): void
    {
        [$own, $guest] = $this->signUpTwice($confirmed);
        $links = [(string) $guest->cancellation_token, (string) $guest->confirmation_token];
        $this->keepNoticesNaming($this->named($guest));

        $claimed = $this->registerAccount();

        $this->assertTrue($claimed->claimedGuestRegistration);
        $this->assertSame($own->id, $claimed->id);
        $this->assertNobody($guest);
        $this->assertNoNoticeNames($this->named($guest));
        $this->assertNull($this->service()->findByToken($links[0]));
        $this->assertNull($this->service()->findGuestConfirmation($links[1]));
    }

    public function test_the_counts_and_statuses_of_the_tournament_do_not_change(): void
    {
        [$own, $guest] = $this->signUpTwice();
        $participants = $this->app->make(ParticipantRepositoryInterface::class);

        $this->registerAccount();

        $this->assertSame(ParticipantStatus::Confirmed, $own->refresh()->status);
        $this->assertSame((string) $this->user->id, (string) $own->user_id);
        $this->assertNull($own->anonymized_at);
        $this->assertSame(ParticipantStatus::Withdrawn, $guest->refresh()->status);
        $this->assertNull($guest->user_id);
        $this->assertSame(1, $participants->countActiveByTournament($this->open->id));
        $this->assertSame(2, $participants->countByTournament($this->open->id));
    }

    /**
     * Whoever counts the attendance looks at who holds a place, and the activity at who played: the row
     * left behind is neither, so nobody counts twice, not even as a guest nobody can name.
     */
    public function test_the_person_counts_once_in_the_attendance_and_in_the_activity(): void
    {
        [$own] = $this->signUpTwice();
        $this->registerAccount();
        $participants = $this->app->make(ParticipantRepositoryInterface::class);
        $ids = static fn (array $found): array => array_map(static fn (Participant $participant): string => $participant->id()->value, $found);

        $this->assertSame([$own->id], $ids($participants->findPlayableByEvent($this->open->event_id)));
        $attendance = $this->app->make(TournamentEventParticipantSource::class)->participantsOf($this->open->event_id);
        $this->assertSame([(string) $this->user->id], $attendance->userIds);
        $this->assertSame([], $attendance->guests);
        $this->assertSame(0, $attendance->unidentified);

        $this->playMatch($this->open, $own, null);
        $this->recalculateStandings($this->open);
        $this->open->update(['status' => TournamentStatus::Finished, 'completed_at' => now()]);

        $this->assertSame([$own->id], $ids($participants->findWhoPlayed($this->open->id)));
        $facts = $this->app->make(TournamentActivitySource::class)->facts($this->open->id);
        $this->assertSame([(string) $this->user->id], array_map(static fn (ActivityFactDTO $fact): string => $fact->userId, $facts));
    }

    public function test_the_public_list_shows_the_person_once(): void
    {
        [$own] = $this->signUpTwice();
        $this->registerAccount();

        $listed = $this->app->make(TournamentQueryServiceInterface::class)->getParticipants($this->open->id);

        $this->assertSame([$own->id], array_map(static fn (ParticipantResponseDTO $participant): string => $participant->id, $listed));
    }

    public function test_nothing_is_left_once_the_account_changes_its_email_and_is_anonymized(): void
    {
        $this->signUpTwice();
        $this->registerAccount();
        $this->user->update(['email' => 'otra@example.com']);

        $this->app->make(UserServiceInterface::class)->anonymize((string) $this->user->id);

        $this->assertSame(0, ParticipantModel::query()->where('guest_email', 'ana@example.com')->orWhere('guest_name', 'like', 'Ana%')->count());
    }

    public function test_a_claim_that_cannot_forget_the_notices_changes_nothing(): void
    {
        [$own, $guest] = $this->signUpTwice();
        $notices = $this->createStub(NoticesNamingPeopleInterface::class);
        $notices->method('forget')->willThrowException(new RuntimeException('No notices today'));
        $this->app->instance(NoticesNamingPeopleInterface::class, $notices);

        $this->assertThrows(fn () => $this->registerAccount(), RuntimeException::class);

        $this->assertSame(ParticipantStatus::Withdrawn, $own->refresh()->status);
        $this->assertSame('Ana García', $guest->refresh()->guest_name);
        $this->assertSame(ParticipantStatus::Confirmed, $guest->status);
    }

    public function test_the_person_can_sign_up_again_either_way_afterwards(): void
    {
        [$own, $guest] = $this->signUpTwice();
        $this->registerAccount();

        $this->service()->withdraw($own->id);
        $this->assertSame($own->id, $this->registerAccount()->id);

        $this->service()->withdraw($own->id);
        $again = $this->signUpAsGuest();
        $this->assertNotSame($guest->id, $again->id);
        $this->assertTrue($this->registerAccount()->claimedGuestRegistration);
        $this->assertNobody($again);
        $this->assertSame(1, $this->app->make(ParticipantRepositoryInterface::class)->countActiveByTournament($this->open->id));
    }

    #[TestWith([true])]
    #[TestWith([false])]
    public function test_the_daily_task_cleans_the_rows_claimed_before(bool $confirmed): void
    {
        [$own, $guest] = $this->signUpTwice($confirmed);
        $this->claimAsBefore($own, $guest);
        $this->user->update(['email' => 'otra@example.com']);
        $this->keepNoticesNaming($this->named($guest));

        $this->runTheDailyTask();

        $this->assertNobody($guest);
        $this->assertNoNoticeNames($this->named($guest));
        $this->assertNull($own->refresh()->anonymized_at);
        $anonymizedAt = $guest->refresh()->anonymized_at;
        $this->travel(1)->day();
        $this->runTheDailyTask();
        $this->assertEquals($anonymizedAt, $guest->refresh()->anonymized_at);
    }

    public function test_the_daily_task_cleans_a_guest_the_organization_added_and_the_account_claimed_before(): void
    {
        $own = $this->withdrawnRegistration();
        $this->travel(5)->minutes();
        $added = $this->service()->registerByOrganization(
            new RegisterParticipantDTO(tournamentId: $this->open->id, guestName: 'Ana García', guestEmail: 'ana@example.com'),
            ParticipantStatus::Confirmed,
        );
        $guest = ParticipantModel::query()->findOrFail($added->id);
        $this->assertNull($guest->confirmation_sent_at);
        $this->claimAsBefore($own, $guest);

        $this->runTheDailyTask();

        $this->assertNobody($guest);
    }

    public function test_the_daily_task_leaves_every_other_withdrawn_guest_until_their_period(): void
    {
        [$own] = $this->signUpTwice();
        // Withdrew themselves: their link stays
        $this->registerAccount();
        $withdrew = $this->signUpAsGuest('Luis Pérez', 'luis@example.com');
        $this->service()->withdraw($withdrew->id);
        // From before the links, in the same second as the registration of an account
        $legacy = $this->guest($this->open, 'Eva Ruiz', 'eva@example.com', [
            'status' => ParticipantStatus::Withdrawn->value,
            'cancellation_token' => null,
            'confirmation_token' => null,
        ]);
        $account = $this->enroll($this->open, UserModel::factory()->create());
        // As both were marked when the confirmation arrived: with the moment they were created
        ParticipantModel::query()->whereKey([$legacy->id, $account->id])->update(['created_at' => $this->now, 'email_confirmed_at' => $this->now]);

        $this->runTheDailyTask();

        $this->assertSame('Luis Pérez', $withdrew->refresh()->guest_name);
        $this->assertSame('luis@example.com', $withdrew->guest_email);
        $this->assertSame('eva@example.com', $legacy->refresh()->guest_email);
        $this->assertSame(ParticipantStatus::Confirmed, $own->refresh()->status);
    }

    public function test_the_daily_task_goes_on_when_the_rows_claimed_before_cannot_be_read(): void
    {
        [$own, $guest] = $this->signUpTwice();
        $this->claimAsBefore($own, $guest);
        $erased = $this->guest($this->open, 'Invitado/a', null, ['anonymized_at' => now()]);
        $this->playMatch($this->open, $erased, null);
        $reason = $this->historyEntry($this->matchOf($erased), (string) $this->user->id, 'Eva Ruiz no vino');
        DB::beforeExecuting(static function (string $query): void {
            if (str_contains($query, 'as "own"')) {
                throw new RuntimeException('ana@example.com could not be read');
            }
        });
        $log = Log::spy();

        $this->runTheDailyTask();

        // The step that comes after
        $this->assertNull($reason->refresh()->reason);
        $this->assertSame('ana@example.com', $guest->refresh()->guest_email);
        $log->shouldHaveReceived('warning')->once()->withArgs(static fn (string $message, array $context): bool => $context === ['exception' => RuntimeException::class]);
    }

    #[TestWith(['off'])]
    #[TestWith(['unreadable'])]
    public function test_the_daily_task_touches_nothing_without_a_period(string $period): void
    {
        [$own, $guest] = $this->signUpTwice();
        $this->claimAsBefore($own, $guest);

        $this->runTheDailyTask($period === 'off'
            ? FakeRetentionPolicy::defaults()->disabled(RetentionPeriodKey::GuestAnonymization)
            : FakeRetentionPolicy::failing());

        $this->assertSame('ana@example.com', $guest->refresh()->guest_email);
    }

    /**
     * Ana registers with her account and withdraws, then signs up as a guest with the same address.
     *
     * @return array{ParticipantModel, ParticipantModel} Of the account and of the guest
     */
    private function signUpTwice(bool $confirmed = true): array
    {
        $own = $this->withdrawnRegistration();
        $this->travel(5)->minutes();

        return [$own, $this->signUpAsGuest(confirmed: $confirmed)];
    }

    private function withdrawnRegistration(): ParticipantModel
    {
        $registration = $this->registerAccount();
        $this->service()->withdraw($registration->id);

        return ParticipantModel::query()->findOrFail($registration->id);
    }

    private function registerAccount(): ParticipantResponseDTO
    {
        return $this->service()->register(new RegisterParticipantDTO(tournamentId: $this->open->id, userId: (string) $this->user->id));
    }

    private function signUpAsGuest(string $name = 'Ana García', string $email = 'ana@example.com', bool $confirmed = true): ParticipantModel
    {
        $this->service()->registerGuest(new RegisterParticipantDTO(
            tournamentId: $this->open->id,
            guestName: $name,
            guestEmail: $email,
            fingerprint: hash('sha256', $email),
        ));
        $guest = ParticipantModel::query()->where('guest_email', $email)->firstOrFail();

        if ($confirmed) {
            $this->travel(1)->minute();
            $this->service()->confirmGuestEmail((string) $guest->confirmation_token);
        }

        return $guest->refresh();
    }

    /**
     * The claim as it was until now: the same two rows saved, and the guest's kept the person.
     */
    private function claimAsBefore(ParticipantModel $own, ParticipantModel $guest): void
    {
        $this->travel(5)->minutes();
        $participants = $this->app->make(ParticipantRepositoryInterface::class);
        $account = $participants->findOrFail(ParticipantId::fromString($own->id));
        $left = $participants->findOrFail(ParticipantId::fromString($guest->id));
        $account->takeOverGuestRegistration($left, now()->toDateTimeImmutable());
        $left->handOverToAccount();
        $participants->save($left);
        $participants->save($account);
        $this->assertSame('ana@example.com', $guest->refresh()->guest_email);
    }

    private function runTheDailyTask(?FakeRetentionPolicy $policy = null): void
    {
        $this->app->make(Kernel::class)->registerCommand($this->app->make(AnonymizeGuestsCommand::class));
        $this->app->instance(RetentionPolicyInterface::class, $policy ?? FakeRetentionPolicy::defaults());

        $this->assertSame(0, Artisan::call('tournaments:anonymize-guests'));
    }

    private function assertNobody(ParticipantModel $guest): void
    {
        $guest->refresh();
        $this->assertSame('Invitado/a', $guest->guest_name);
        $this->assertNull($guest->guest_email);
        $this->assertNull($guest->fingerprint);
        $this->assertNull($guest->cancellation_token);
        $this->assertNull($guest->confirmation_token);
        $this->assertNotNull($guest->anonymized_at);
        $this->assertSame(ParticipantStatus::Withdrawn, $guest->status);
        $this->assertNull($guest->user_id);
    }

    private function named(ParticipantModel $participant): PersonReference
    {
        return PersonReference::of('tournaments.participant', $participant->id);
    }

    private function service(): ParticipantManagementServiceInterface
    {
        return $this->app->make(ParticipantManagementServiceInterface::class);
    }
}
