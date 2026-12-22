<?php

declare(strict_types=1);

namespace Modules\Tournaments\Tests\Feature\Console;

use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Domain\Privacy\Enums\RetentionPeriodKey;
use App\Infrastructure\Persistence\Eloquent\Models\EventModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Carbon\CarbonInterface;
use Illuminate\Console\Scheduling\Event as ScheduledEvent;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Illuminate\Testing\PendingCommand;
use Modules\Tournaments\Application\Services\RegistrationLockInterface;
use Modules\Tournaments\Application\Services\TournamentLifecycleServiceInterface;
use Modules\Tournaments\Console\Commands\AnonymizeGuestsCommand;
use Modules\Tournaments\Domain\Enums\MatchResult;
use Modules\Tournaments\Domain\Enums\ParticipantStatus;
use Modules\Tournaments\Domain\Enums\RoundStatus;
use Modules\Tournaments\Domain\Enums\TournamentStatus;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\ParticipantModel;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\RoundModel;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\TournamentModel;
use Modules\Tournaments\Tests\Support\BuildsPersonalData;
use Modules\Tournaments\Tests\Support\PinsTheClock;
use RuntimeException;
use Tests\Support\Modules\ModuleTestCase;
use Tests\Support\Privacy\FakeRetentionPolicy;

/**
 * Guests lose their data the chosen days after their tournament ended or was cancelled.
 */
final class AnonymizeGuestsCommandTest extends ModuleTestCase
{
    use BuildsPersonalData;
    use PinsTheClock;

    protected ?string $moduleName = 'tournaments';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->app->make(Kernel::class)->registerCommand($this->app->make(AnonymizeGuestsCommand::class));
        $this->retention(FakeRetentionPolicy::defaults());
    }

    public function test_only_guests_of_tournaments_past_the_period_are_anonymized(): void
    {
        $past = $this->guest($this->finishedTournament(['completed_at' => now()->subDays(91)]));
        $recent = $this->guest($this->finishedTournament(['completed_at' => now()->subDays(89)]));

        $this->runCommand();

        $this->assertAnonymous($past);
        $this->assertNamed($recent);
    }

    public function test_the_period_is_the_one_chosen_in_the_panel(): void
    {
        $this->retention(FakeRetentionPolicy::defaults()->with(RetentionPeriodKey::GuestAnonymization, 30));
        $guest = $this->guest($this->finishedTournament(['completed_at' => now()->subDays(31)]));

        $this->runCommand();

        $this->assertAnonymous($guest);
    }

    public function test_nothing_is_touched_while_the_period_is_off(): void
    {
        $this->retention(FakeRetentionPolicy::defaults()->disabled(RetentionPeriodKey::GuestAnonymization));
        $guest = $this->guest($this->finishedTournament(['completed_at' => now()->subYears(5)]));

        $this->runCommand();

        $this->assertNamed($guest);
    }

    public function test_nothing_is_touched_when_the_period_cannot_be_read(): void
    {
        $this->retention(FakeRetentionPolicy::failing());
        $guest = $this->guest($this->finishedTournament(['completed_at' => now()->subYears(5)]));

        $this->runCommand();

        $this->assertNamed($guest);
    }

    public function test_a_cancelled_tournament_counts_from_its_cancellation(): void
    {
        // The tournament stamps its own changes with the real clock
        $this->travelBack();
        $tournament = $this->tournament(TournamentStatus::RegistrationOpen);
        $guest = $this->guest($tournament);
        $this->app->make(TournamentLifecycleServiceInterface::class)->cancel($tournament->id);
        $this->assertNotNull($tournament->refresh()->cancelled_at);

        $this->travel(89)->days();
        // A later change of its row does not start the period again
        $tournament->update(['description' => 'Se canceló por la lluvia']);
        $this->runCommand();
        $this->assertNamed($guest);

        $this->travel(2)->days();
        $this->runCommand();
        $this->assertAnonymous($guest);
    }

    public function test_a_tournament_no_longer_cancelled_forgets_when_it_was(): void
    {
        $tournament = $this->tournament(TournamentStatus::Cancelled, ['cancelled_at' => now()->subYear()]);

        // Inside a transaction, as every change of status: it cannot wait for the commit
        DB::transaction(static fn (): bool => $tournament->update(['status' => TournamentStatus::RegistrationOpen]));

        $this->assertNull($tournament->refresh()->cancelled_at);
    }

    public function test_the_texts_about_the_matches_of_an_anonymized_guest_go_too_and_a_later_result_is_still_recorded(): void
    {
        $tournament = $this->unclosed(now()->subDays(91));
        $guest = $this->guest($tournament);
        $this->playMatch($tournament, $guest, $this->guest($tournament, 'Luis Pérez', 'luis@example.com'));
        $match = $this->matchOf($guest);
        $organizer = (string) UserModel::factory()->create()->id;
        $entry = $this->historyEntry($match, $organizer, 'Ana García llegó tarde');

        $this->runCommand();
        $this->assertAnonymous($guest);
        $this->assertNull($entry->refresh()->reason);

        $match->update(['result' => MatchResult::PlayerTwoWin->value, 'reported_at' => now()]);
        $this->runCommand();

        $this->assertAnonymous($guest);
        $this->assertSame(MatchResult::PlayerTwoWin, $match->refresh()->result);
    }

    public function test_a_guest_whose_data_was_written_back_is_cleaned_again_and_a_clean_one_is_left_alone(): void
    {
        $tournament = $this->finishedTournament(['completed_at' => now()->subDays(91)]);
        $back = $this->guest($tournament);
        $clean = $this->guest($tournament, 'Luis Pérez', 'luis@example.com');
        $this->runCommand();
        $cleanedAt = $clean->refresh()->anonymized_at;
        // As a save of the whole row read before the erasure would leave it
        $back->update(['guest_name' => 'Ana García', 'guest_email' => 'ana@example.com', 'cancellation_token' => 'enlace']);

        $this->travel(1)->day();
        $this->runCommand();

        $this->assertAnonymous($back);
        $this->assertEquals($cleanedAt, $clean->refresh()->anonymized_at);
    }

    public function test_a_reason_written_after_the_guest_was_anonymized_goes_in_the_next_run(): void
    {
        $tournament = $this->finishedTournament(['completed_at' => now()->subDays(91)]);
        $guest = $this->guest($tournament);
        $this->playMatch($tournament, $guest, null);
        $other = $this->player($this->finishedTournament(), 1);
        $organizer = (string) UserModel::factory()->create()->id;
        $this->runCommand();
        $later = $this->historyEntry($this->matchOf($guest), $organizer, 'Ana García no llegó a jugar');
        $kept = $this->historyEntry($this->matchOf($other), $organizer, 'Otro enfrentamiento');

        $this->runCommand();

        $this->assertNull($later->refresh()->reason);
        $this->assertSame('Otro enfrentamiento', $kept->refresh()->reason);

        $this->retention(FakeRetentionPolicy::defaults()->disabled(RetentionPeriodKey::GuestAnonymization));
        $later->update(['reason' => 'Con el plazo desactivado se queda']);
        $this->runCommand();
        $this->assertNotNull($later->refresh()->reason);
    }

    public function test_a_tournament_nobody_closed_counts_from_the_end_of_its_event(): void
    {
        $past = $this->guest($this->unclosed(now()->subDays(91)));
        $recent = $this->guest($this->unclosed(now()->subDays(89)));

        $this->runCommand();

        $this->assertAnonymous($past);
        $this->assertNamed($recent);
    }

    public function test_a_tournament_still_played_after_its_event_keeps_its_guests(): void
    {
        $tournament = $this->unclosed(now()->subDays(200));
        $guest = $this->guest($tournament);
        $this->playMatch($tournament, $guest, null);
        RoundModel::query()->where('tournament_id', $tournament->id)->update([
            'status' => RoundStatus::Finished->value,
            'completed_at' => now()->subDays(20),
        ]);

        $this->runCommand();
        $this->assertNamed($guest);

        $this->travel(71)->days();
        $this->runCommand();
        $this->assertAnonymous($guest);
    }

    public function test_every_guest_goes_whatever_became_of_the_registration_and_accounts_stay(): void
    {
        $tournament = $this->finishedTournament(['completed_at' => now()->subDays(91)]);
        $withdrawn = $this->guest($tournament, attributes: ['status' => ParticipantStatus::Withdrawn->value]);
        $expired = $this->guest($tournament, 'Eva Ruiz', 'eva@example.com', ['status' => ParticipantStatus::Expired->value, 'email_confirmed_at' => null]);
        $withoutEmail = $this->guest($tournament, 'Luis Pérez', null, ['cancellation_token' => null, 'confirmation_token' => null, 'fingerprint' => null]);
        $user = UserModel::factory()->create();
        $account = $this->enroll($tournament, $user);

        $this->runCommand();

        $this->assertAnonymous($withdrawn);
        $this->assertAnonymous($expired);
        $this->assertAnonymous($withoutEmail);
        $this->assertSame(ParticipantStatus::Expired, $expired->refresh()->status);
        $this->assertSame((string) $user->id, $account->refresh()->user_id);
    }

    public function test_it_can_run_again_without_touching_what_is_done(): void
    {
        $guest = $this->guest($this->finishedTournament(['completed_at' => now()->subDays(91)]));
        $this->runCommand();
        $anonymizedAt = $guest->refresh()->anonymized_at;

        $this->travel(1)->day();
        $this->runCommand();

        $this->assertEquals($anonymizedAt, $guest->refresh()->anonymized_at);
    }

    public function test_a_tournament_that_fails_does_not_stop_the_rest_and_the_log_names_nobody(): void
    {
        $broken = $this->finishedTournament(['completed_at' => now()->subDays(91)]);
        $kept = $this->guest($broken);
        $done = $this->guest($this->finishedTournament(['completed_at' => now()->subDays(91)]), 'Luis Pérez', 'luis@example.com');

        $real = $this->app->make(RegistrationLockInterface::class);
        $this->app->instance(RegistrationLockInterface::class, new readonly class($real, $broken->id) implements RegistrationLockInterface
        {
            public function __construct(private RegistrationLockInterface $real, private string $broken) {}

            public function forTournament(string $tournamentId, \Closure $callback): mixed
            {
                if ($tournamentId === $this->broken) {
                    throw new RuntimeException('ana@example.com could not be read');
                }

                return $this->real->forTournament($tournamentId, $callback);
            }

            public function forParticipant(string $participantId, \Closure $callback): mixed
            {
                return $this->real->forParticipant($participantId, $callback);
            }

            public function forConfirmationToken(string $token, \Closure $callback): mixed
            {
                return $this->real->forConfirmationToken($token, $callback);
            }
        });
        $log = Log::spy();

        $this->runCommand();

        $this->assertNamed($kept);
        $this->assertAnonymous($done);
        $log->shouldHaveReceived('warning')->once()->withArgs(static fn (string $message, array $context): bool => $context === [
            'tournament_id' => $broken->id,
            'exception' => RuntimeException::class,
        ]);
        $log->shouldHaveReceived('info')->once()->withArgs(static fn (string $message, array $context): bool => $context === ['anonymized' => 1]);
    }

    public function test_the_command_is_scheduled_once_a_day(): void
    {
        $events = collect(app(Schedule::class)->events())
            ->filter(static fn (ScheduledEvent $event): bool => str_contains((string) $event->command, 'tournaments:anonymize-guests'));

        $this->assertCount(1, $events);
        $event = $events->first();
        $this->assertInstanceOf(ScheduledEvent::class, $event);
        $this->assertMatchesRegularExpression('/^\d+ \d+ \* \* \*$/', $event->expression);
    }

    private function retention(FakeRetentionPolicy $policy): void
    {
        $this->app->instance(RetentionPolicyInterface::class, $policy);
    }

    private function unclosed(CarbonInterface $eventEnd): TournamentModel
    {
        return $this->tournament(TournamentStatus::InProgress, [], EventModel::factory()->published()->create([
            'start_date' => $eventEnd->copy()->subHours(6),
            'end_date' => $eventEnd,
        ]));
    }

    private function runCommand(): void
    {
        $command = $this->artisan('tournaments:anonymize-guests');
        $this->assertInstanceOf(PendingCommand::class, $command);
        $command->assertExitCode(0)->run();
    }

    private function assertAnonymous(ParticipantModel $guest): void
    {
        $guest->refresh();
        $this->assertSame('Invitado/a', $guest->guest_name);
        $this->assertNull($guest->guest_email);
        $this->assertNull($guest->cancellation_token);
        $this->assertNull($guest->confirmation_token);
        $this->assertNull($guest->fingerprint);
        $this->assertNotNull($guest->anonymized_at);
    }

    private function assertNamed(ParticipantModel $guest): void
    {
        $guest->refresh();
        $this->assertNotSame('Invitado/a', $guest->guest_name);
        $this->assertNotNull($guest->guest_email);
        $this->assertNull($guest->anonymized_at);
    }
}
