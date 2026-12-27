<?php

declare(strict_types=1);

namespace Modules\Tournaments\Tests\Integration\GoneAccounts;

use App\Application\PersonalData\Services\PersonalDataReaderInterface;
use App\Application\Services\UserServiceInterface;
use App\Domain\Events\UserDeactivated;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Infrastructure\Persistence\Eloquent\Models\EventModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Closure;
use Illuminate\Events\CallQueuedListener;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Str;
use Modules\Tournaments\Application\DTOs\RegisterParticipantDTO;
use Modules\Tournaments\Application\Services\AccountPresenceInterface;
use Modules\Tournaments\Application\Services\ParticipantManagementServiceInterface;
use Modules\Tournaments\Domain\Enums\ParticipantStatus;
use Modules\Tournaments\Domain\Enums\TournamentStatus;
use Modules\Tournaments\Domain\Events\ParticipantWithdrawn;
use Modules\Tournaments\Domain\Exceptions\RegistrationsNotReleasedException;
use Modules\Tournaments\Domain\Exceptions\UserNotAllowedToRegisterException;
use Modules\Tournaments\Filament\Resources\TournamentResource;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\ParticipantModel;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\TournamentModel;
use Modules\Tournaments\Jobs\TellOfWithdrawnRegistration;
use Modules\Tournaments\Listeners\ReleaseSpotsOfGoneAccount;
use Modules\Tournaments\Notifications\TournamentManagementNotification;
use Modules\Tournaments\Tests\Support\PinsTheClock;
use PHPUnit\Framework\Attributes\DataProvider;
use RuntimeException;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mime\Email;
use Tests\Support\Modules\ModuleTestCase;

/**
 * An account that is deactivated or anonymized leaves the tournaments that have not started, and only
 * the organization hears of it (tournaments#252). AnonymousNotifiable has no key, so Notification::fake()
 * cannot record it: read the array mailer and the bell.
 */
final class GoneAccountsTest extends ModuleTestCase
{
    use PinsTheClock;

    protected ?string $moduleName = 'tournaments';

    protected bool $autoEnableModule = true;

    private UserModel $gone;

    private UserModel $manager;

    private bool $listenerFails = false;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registerOnAdminPanel([TournamentResource::class]);
        $this->manager = UserModel::factory()->admin()->create();
        $this->gone = UserModel::factory()->create(['name' => 'Ana Ruiz', 'display_name' => 'Ana', 'email' => 'ana@example.test']);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function waysOfLeaving(): array
    {
        return ['deactivated' => ['deactivate'], 'anonymized' => ['anonymize'], 'both, one after the other' => ['both'], 'both at once' => ['at once']];
    }

    #[DataProvider('waysOfLeaving')]
    public function test_every_registration_in_what_has_not_started_is_withdrawn(string $way): void
    {
        $mine = [
            $this->registration($this->tournament(TournamentStatus::RegistrationOpen), ParticipantStatus::Registered),
            $this->registration($this->tournament(TournamentStatus::RegistrationOpen), ParticipantStatus::Confirmed),
            $this->registration($this->tournament(TournamentStatus::RegistrationClosed), ParticipantStatus::CheckedIn),
            $this->registration($this->tournament(TournamentStatus::Draft), ParticipantStatus::Confirmed),
        ];
        $somebodyElses = $this->registration($this->tournament(), user: UserModel::factory()->create());

        $this->leave($way);

        foreach ($mine as $registration) {
            $this->assertStatus(ParticipantStatus::Withdrawn, $registration);
        }
        $this->assertStatus(ParticipantStatus::Confirmed, $somebodyElses);
    }

    #[DataProvider('waysOfLeaving')]
    public function test_what_has_started_or_is_over_does_not_change(string $way): void
    {
        $kept = [
            $this->registration($this->tournament(TournamentStatus::InProgress)),
            $this->registration($this->tournament(TournamentStatus::Finished, '-1 month')),
            $this->registration($this->tournament(TournamentStatus::Cancelled)),
            // Nobody has pressed the button, but the event is on
            $this->registration($this->tournament(TournamentStatus::RegistrationOpen, '-1 minute')),
            $this->registration($this->tournament(TournamentStatus::RegistrationClosed, 'now')),
        ];
        $disqualified = $this->registration($this->tournament(), ParticipantStatus::Disqualified);

        $this->leave($way);

        foreach ($kept as $registration) {
            $this->assertStatus(ParticipantStatus::Confirmed, $registration);
        }
        $this->assertStatus(ParticipantStatus::Disqualified, $disqualified);
        $this->assertSame([], $this->mails());
        $this->assertSame([], $this->bell());
    }

    public function test_the_place_is_free_for_somebody_else(): void
    {
        $tournament = $this->tournament(maxParticipants: 1);
        $this->registration($tournament);
        $this->leave('deactivate');

        $other = UserModel::factory()->create();
        app(ParticipantManagementServiceInterface::class)->register(new RegisterParticipantDTO(tournamentId: $tournament->id, userId: $other->id));

        $this->assertDatabaseHas('tournaments_participants', ['tournament_id' => $tournament->id, 'user_id' => $other->id, 'status' => 'confirmed']);
    }

    public function test_the_organization_is_told_as_of_any_withdrawal_and_the_person_is_not(): void
    {
        $this->registration($this->tournament());

        $this->leave('deactivate');

        $this->assertCount(1, $this->bell());
        $this->assertStringContainsString('Ana Ruiz', $this->bell()[0]['title']);
        $this->assertSame([$this->gone->id], json_decode((string) $this->bell()[0]['actors'], true));
        $mails = $this->mails();
        $this->assertSame(['torneos@example.test'], array_column($mails, 'to'));
        // By the public name: the address may be anybody's (tournaments#259)
        $this->assertStringContainsString('Ana', $mails[0]['text']);
        $this->assertStringNotContainsString('Ruiz', $mails[0]['text']);
        $this->assertStringNotContainsString('ana@example.test', $mails[0]['text']);
        $this->assertStringNotContainsString('Email:', $mails[0]['text']);
    }

    public function test_an_anonymized_person_is_named_to_nobody(): void
    {
        $this->registration($this->tournament());

        $this->leave('anonymize');

        $this->assertSame([], $this->bell());
        $mails = $this->mails();
        $this->assertSame(['torneos@example.test'], array_column($mails, 'to'));
        $this->assertStringNotContainsString('Ana', $mails[0]['text']);
    }

    public function test_somebody_anonymized_while_the_job_works_is_named_to_nobody(): void
    {
        $registration = $this->registration($this->tournament());
        DB::table('users')->where('id', $this->gone->id)->update(['deleted_at' => now()]);
        $presence = $this->app->make(AccountPresenceInterface::class);
        // Erased by somebody else after the job chose the registrations, just before it holds the account
        $this->app->instance(AccountPresenceInterface::class, new readonly class($presence) implements AccountPresenceInterface
        {
            public function __construct(private AccountPresenceInterface $presence) {}

            public function holding(string $userId, Closure $callback): mixed
            {
                DB::table('users')->where('id', $userId)->update(['anonymized_at' => now()]);

                return $this->presence->holding($userId, $callback);
            }
        });

        $this->releaseAgain();

        $this->assertStatus(ParticipantStatus::Withdrawn, $registration);
        $this->assertSame([], $this->bell());
        $this->assertStringNotContainsString('Ana', $this->mails()[0]['text']);
    }

    public function test_a_registration_made_as_a_guest_with_the_verified_address_is_theirs(): void
    {
        $theirs = $this->guest('Ana@example.test ');
        $somebodyElses = $this->guest('luis@example.test');

        $this->leave('deactivate');

        $this->assertStatus(ParticipantStatus::Withdrawn, $theirs);
        $this->assertStatus(ParticipantStatus::Confirmed, $somebodyElses);
        $this->assertCount(1, $this->mails());
        $this->assertCount(1, $this->bell());
    }

    /**
     * The address of the tournament may be anybody's: it reads the name given without an account, and
     * nothing tells it there was one, nor its name (tournaments#259).
     */
    public function test_a_registration_made_as_a_guest_is_told_by_the_name_given_then(): void
    {
        $this->guest('ana@example.test', 'Ana');

        $this->leave('deactivate');

        $mails = $this->mails();
        $this->assertSame(['torneos@example.test'], array_column($mails, 'to'));
        $this->assertStringContainsString('Ana', $mails[0]['text']);
        $this->assertStringNotContainsString('Ruiz', $mails[0]['text']);
        // The bell of the managers says what the panel shows of that registration
        $this->assertStringContainsString('Ana', $this->bell()[0]['title']);
        $this->assertStringNotContainsString('Ruiz', $this->bell()[0]['title']);
    }

    public function test_a_guest_of_an_account_anonymized_while_the_job_works_is_named_to_nobody(): void
    {
        $registration = $this->guest('ana@example.test', 'Ana');

        app(ParticipantManagementServiceInterface::class)->withdrawGoneAccount($registration->id, null);

        $this->assertStatus(ParticipantStatus::Withdrawn, $registration);
        $this->assertStringNotContainsString('Ana', $this->mails()[0]['text']);
    }

    #[DataProvider('waysOfLeaving')]
    public function test_a_guest_who_may_be_somebody_else_with_the_same_address_stays(string $way): void
    {
        $tournament = $this->tournament();
        $own = $this->registration($tournament);
        $kept = [
            $this->guest('ana@example.test', 'Luis Ruiz'),
            $this->guest('ana@example.test', 'Ana Ruiz Gil'),
            // The account had its own in the same tournament
            $this->guest('ana@example.test', 'Ana', $tournament),
        ];

        $this->leave($way);
        $this->releaseAgain();

        $this->assertStatus(ParticipantStatus::Withdrawn, $own);
        foreach ($kept as $registration) {
            $this->assertStatus(ParticipantStatus::Confirmed, $registration);
        }
    }

    /**
     * Its data goes in the same transaction that deactivates it, or without deactivating it at all, so
     * the jobs find neither name nor address.
     *
     * @return array<string, array{string}>
     */
    public static function erasedAtOnce(): array
    {
        return ['deactivated and anonymized at once' => ['at once'], 'anonymized only' => ['anonymize']];
    }

    #[DataProvider('erasedAtOnce')]
    public function test_the_registrations_of_an_account_erased_at_once_are_withdrawn(string $way): void
    {
        $own = $this->registration($this->tournament());
        $asGuest = $this->guest('Ana@example.test', 'ANA  Ruíz');

        $this->leave($way);

        $this->assertStatus(ParticipantStatus::Withdrawn, $own);
        $this->assertStatus(ParticipantStatus::Withdrawn, $asGuest);
        $this->assertNull($asGuest->guest_email);
        $this->assertSame([], $this->bell());
        $mails = $this->mails();
        $this->assertSame(['torneos@example.test', 'torneos@example.test'], array_column($mails, 'to'));
        $this->assertStringNotContainsStringIgnoringCase('ana', $mails[0]['text'].$mails[1]['text']);
    }

    /**
     * @return array<string, array{bool}>
     */
    public static function newOrReused(): array
    {
        return ['a new registration' => [false], 'one withdrawn before, taken up again' => [true]];
    }

    #[DataProvider('newOrReused')]
    public function test_a_registration_made_as_a_guest_after_leaving_is_kept(bool $reused): void
    {
        config()->set('modules.settings.tournaments.guest_accounts.mode', 'allow_guest');
        $tournament = $this->tournament();
        $tournament->update(['allow_guests' => true]);
        $participants = app(ParticipantManagementServiceInterface::class);
        $form = new RegisterParticipantDTO(tournamentId: $tournament->id, guestName: 'Ana Ruiz', guestEmail: 'ana@example.test');

        if ($reused) {
            $participants->withdraw((string) $participants->registerGuest($form)->participantId);
        }

        $this->leave('deactivate');
        $this->travel(1)->minutes();
        $registration = ParticipantModel::query()->findOrFail($participants->registerGuest($form)->participantId);
        $this->assertSame(1, ParticipantModel::query()->count());
        $status = $registration->status;

        $this->releaseAgain();
        $this->leave('anonymize');

        $this->assertTrue($status->isActive());
        $this->assertStatus($status, $registration);
        $this->assertNull($registration->guest_email);
    }

    public function test_looking_at_what_would_go_withdraws_nothing_and_tells_nobody(): void
    {
        $registrations = [$this->registration($this->tournament()), $this->guest('ana@example.test')];
        $before = DB::table('tournaments_participants')->orderBy('id')->get()->all();
        Queue::fake();

        $this->assertTrue(app(PersonalDataReaderInterface::class)->previewErasure(PersonalDataSubject::forAccount($this->gone->id, 'ana@example.test'))->isRead());

        $this->assertEquals($before, DB::table('tournaments_participants')->orderBy('id')->get()->all());
        $this->assertStatus(ParticipantStatus::Confirmed, $registrations[1]);
        Queue::assertNotPushed(TellOfWithdrawnRegistration::class);
        $this->assertSame([], $this->mails());
        $this->assertSame([], $this->bell());
    }

    public function test_a_notice_that_fails_undoes_no_erasure_and_is_tried_again(): void
    {
        $registration = $this->guest('ana@example.test');
        Queue::fake();
        $this->leave('anonymize');

        /** @var TellOfWithdrawnRegistration $job */
        $job = Queue::pushed(TellOfWithdrawnRegistration::class)->sole();
        $this->assertSame([3, [30, 120]], [$job->tries, $job->backoff]);
        $this->assertStringNotContainsStringIgnoringCase('ana@', serialize($job));
        $this->assertStatus(ParticipantStatus::Withdrawn, $registration);

        $this->listenerFails = true;
        Event::listen(ParticipantWithdrawn::class, function (): void {
            if ($this->listenerFails) {
                throw new RuntimeException('Fallo con ana@example.test dentro');
            }
        });

        try {
            $job->handle();
            $this->fail('It should have asked for another try');
        } catch (RegistrationsNotReleasedException $exception) {
            $this->assertStringNotContainsString('ana@', $exception->getMessage());
            $this->assertNull($exception->getPrevious());
        }
    }

    public function test_an_address_nobody_verified_proves_nothing(): void
    {
        $this->gone->forceFill(['email_verified_at' => null])->saveQuietly();
        $guest = $this->guest('ana@example.test');

        $this->leave('deactivate');

        $this->assertStatus(ParticipantStatus::Confirmed, $guest);
    }

    public function test_whoever_organizes_keeps_the_role(): void
    {
        $tournament = $this->tournament();
        DB::table('tournaments_organizers')->insert(['tournament_id' => $tournament->id, 'user_id' => $this->gone->id]);

        $this->leave('deactivate');

        $this->assertDatabaseHas('tournaments_organizers', ['tournament_id' => $tournament->id, 'user_id' => $this->gone->id]);
    }

    public function test_whoever_comes_back_signs_up_again(): void
    {
        $tournament = $this->tournament();
        $registration = $this->registration($tournament);
        $this->leave('deactivate');

        $this->gone->restore();
        $this->assertStatus(ParticipantStatus::Withdrawn, $registration);

        app(ParticipantManagementServiceInterface::class)->register(new RegisterParticipantDTO(tournamentId: $tournament->id, userId: $this->gone->id));
        $this->assertStatus(ParticipantStatus::Confirmed, $registration);

        // The same job once more, late: the account is there again
        $this->releaseAgain();
        $this->assertStatus(ParticipantStatus::Confirmed, $registration);
    }

    public function test_running_it_again_changes_nothing(): void
    {
        $this->registration($this->tournament());
        $this->leave('deactivate');
        $before = DB::table('tournaments_participants')->get()->all();

        $this->travel(5)->minutes();
        $this->releaseAgain();

        $this->assertEquals($before, DB::table('tournaments_participants')->get()->all());
        $this->assertCount(1, $this->mails());
        $this->assertCount(1, $this->bell());
    }

    public function test_one_that_fails_holds_up_no_other_and_is_tried_again(): void
    {
        $log = Log::spy();
        $registrations = [$this->registration($this->tournament()), $this->registration($this->tournament())];
        usort($registrations, static fn (ParticipantModel $a, ParticipantModel $b): int => $a->tournament_id <=> $b->tournament_id);
        [$stuck, $other] = $registrations;
        DB::table('users')->where('id', $this->gone->id)->update(['deleted_at' => now()]);
        $this->listenerFails = true;
        Event::listen(function (ParticipantWithdrawn $event) use ($stuck): void {
            if ($this->listenerFails && $event->participantId === $stuck->id) {
                throw new RuntimeException('Fallo con ana@example.test dentro');
            }
        });

        try {
            $this->releaseAgain();
            $this->fail('It should have asked for another try');
        } catch (RegistrationsNotReleasedException $exception) {
            $this->assertStringContainsString($this->gone->id, $exception->getMessage());
            $this->assertStringNotContainsString('ana@', $exception->getMessage());
            $this->assertNull($exception->getPrevious());
        }

        $this->assertStatus(ParticipantStatus::Confirmed, $stuck);
        $this->assertStatus(ParticipantStatus::Withdrawn, $other);
        $log->shouldHaveReceived('warning')->once()->withArgs(fn (string $message, array $context): bool => $context === [
            'user_id' => $this->gone->id,
            'participant_id' => $stuck->id,
            'exception' => RuntimeException::class,
        ]);

        $this->listenerFails = false;
        $this->releaseAgain();
        $this->assertStatus(ParticipantStatus::Withdrawn, $stuck);
    }

    public function test_it_is_queued_after_the_commit_and_tried_three_times(): void
    {
        Queue::fake();
        $registration = $this->registration($this->tournament());

        $this->leave('deactivate');

        Queue::assertPushed(CallQueuedListener::class, static fn (CallQueuedListener $job): bool => $job->class === ReleaseSpotsOfGoneAccount::class
            && $job->afterCommit === true
            && $job->tries === 3
            && json_encode($job->backoff) === '[30,120]');
        $this->assertStatus(ParticipantStatus::Confirmed, $registration);

        // Recovered before the job runs: nothing is lost
        $this->gone->restore();
        $this->releaseAgain();
        $this->assertStatus(ParticipantStatus::Confirmed, $registration);
    }

    public function test_an_account_that_is_gone_gets_no_place(): void
    {
        $tournament = $this->tournament();
        DB::table('users')->where('id', $this->gone->id)->update(['deleted_at' => now()]);
        $dto = new RegisterParticipantDTO(tournamentId: $tournament->id, userId: $this->gone->id);

        foreach (['register', 'registerByOrganization'] as $signUp) {
            try {
                app(ParticipantManagementServiceInterface::class)->{$signUp}($dto);
                $this->fail($signUp.' should have been refused');
            } catch (UserNotAllowedToRegisterException) {
                $this->assertDatabaseCount('tournaments_participants', 0);
            }
        }
    }

    private function leave(string $way): void
    {
        // Whatever was made in the test comes before
        $this->travel(1)->minutes();

        if ($way === 'at once') {
            // As when the administration deletes an account in use
            DB::transaction(fn () => $this->leave('both'));

            return;
        }

        if ($way !== 'anonymize') {
            $this->gone->delete();
        }

        if ($way !== 'deactivate') {
            $this->app->make(UserServiceInterface::class)->anonymize($this->gone->id);
        }
    }

    private function releaseAgain(): void
    {
        $this->app->make(ReleaseSpotsOfGoneAccount::class)->handle(new UserDeactivated($this->gone->id));
    }

    private function tournament(TournamentStatus $status = TournamentStatus::RegistrationOpen, string $starts = '+1 week', ?int $maxParticipants = null): TournamentModel
    {
        $startsAt = now()->modify($starts);
        $event = EventModel::factory()->published()->create(['start_date' => $startsAt, 'end_date' => $startsAt->copy()->addHours(4)]);
        $id = (string) Str::uuid();

        return TournamentModel::create([
            'id' => $id,
            'event_id' => $event->id,
            'name' => 'Torneo '.$id,
            'slug' => 'torneo-'.$id,
            'status' => $status->value,
            'score_weights' => [['name' => 'Victoria', 'key' => 'win', 'points' => 3]],
            'tiebreakers' => ['buchholz'],
            'result_reporting' => 'admin_only',
            'notification_email' => 'torneos@example.test',
            'max_participants' => $maxParticipants,
        ]);
    }

    private function registration(TournamentModel $tournament, ParticipantStatus $status = ParticipantStatus::Confirmed, ?UserModel $user = null): ParticipantModel
    {
        return ParticipantModel::create([
            'id' => (string) Str::uuid(),
            'tournament_id' => $tournament->id,
            'user_id' => ($user ?? $this->gone)->id,
            'status' => $status->value,
            'registered_at' => now()->subDay(),
        ]);
    }

    private function guest(string $email, string $name = 'Ana', ?TournamentModel $tournament = null): ParticipantModel
    {
        return ParticipantModel::create([
            'id' => (string) Str::uuid(),
            'tournament_id' => ($tournament ?? $this->tournament())->id,
            'guest_name' => $name,
            'guest_email' => $email,
            'status' => ParticipantStatus::Confirmed->value,
            'registered_at' => now()->subDay(),
            'email_confirmed_at' => now()->subDay(),
        ]);
    }

    /**
     * @return list<array{to: string, text: string}>
     */
    private function mails(): array
    {
        $transport = Mail::mailer('array')->getSymfonyTransport();
        $this->assertInstanceOf(ArrayTransport::class, $transport);

        return array_values(array_map(function (SentMessage $message): array {
            $email = $message->getOriginalMessage();
            $this->assertInstanceOf(Email::class, $email);

            return ['to' => $email->getTo()[0]->getAddress(), 'text' => (string) $email->getTextBody()];
        }, $transport->messages()->all()));
    }

    /**
     * What the manager's bell says about tournaments.
     *
     * @return list<array{title: string, actors: string|null}>
     */
    private function bell(): array
    {
        $rows = DB::table('site_notifications')
            ->where('user_id', $this->manager->id)
            ->where('subject_type', TournamentManagementNotification::SUBJECT_TYPE)
            ->get(['title', 'actor_ids']);

        return array_values($rows->map(static fn (object $row): array => ['title' => $row->title, 'actors' => $row->actor_ids])->all());
    }

    private function assertStatus(ParticipantStatus $status, ParticipantModel $registration): void
    {
        $this->assertSame($status, $registration->refresh()->status);
    }
}
