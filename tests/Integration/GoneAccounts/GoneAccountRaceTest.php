<?php

declare(strict_types=1);

namespace Modules\Tournaments\Tests\Integration\GoneAccounts;

use App\Infrastructure\Persistence\Eloquent\Models\EventModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Carbon\CarbonImmutable;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Modules\Tournaments\Application\DTOs\RegisterParticipantDTO;
use Modules\Tournaments\Application\Services\ParticipantManagementServiceInterface;
use Modules\Tournaments\Domain\Enums\ParticipantStatus;
use Modules\Tournaments\Domain\Exceptions\RegistrationsNotReleasedException;
use Modules\Tournaments\Domain\Exceptions\UserNotAllowedToRegisterException;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\ParticipantModel;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\TournamentModel;
use Modules\Tournaments\Infrastructure\Services\GoneAccountRegistrations;
use Modules\Tournaments\Tests\Support\TwoConnections;
use PHPUnit\Framework\Attributes\RequiresEnvironmentVariable;
use Tests\Support\Modules\ModuleTestCase;

/**
 * An account leaving or coming back while its registrations are withdrawn or made, on two real
 * connections (PostgreSQL only).
 */
// Skipped before anything boots: with no wrapping transaction, booting on SQLite would leave the
// in-memory database marked as migrated for the next test classes
#[RequiresEnvironmentVariable('DB_CONNECTION', 'pgsql')]
final class GoneAccountRaceTest extends ModuleTestCase
{
    use RefreshDatabase;
    use TwoConnections;

    protected ?string $moduleName = 'tournaments';

    protected bool $autoEnableModule = true;

    private UserModel $user;

    private TournamentModel $tournament;

    protected function setUp(): void
    {
        parent::setUp();

        $this->user = UserModel::factory()->create();
        $event = EventModel::factory()->published()->create(['start_date' => now()->addWeek(), 'end_date' => now()->addWeek()->addHours(4)]);
        $this->tournament = TournamentModel::create([
            'id' => (string) Str::uuid(),
            'event_id' => $event->id,
            'name' => 'Torneo',
            'slug' => 'torneo',
            'status' => 'registration_open',
            'score_weights' => [['name' => 'Victoria', 'key' => 'win', 'points' => 3]],
            'tiebreakers' => ['buchholz'],
            'result_reporting' => 'admin_only',
            'notification_email' => 'torneos@example.test',
        ]);
    }

    public function test_signing_up_waits_for_whoever_deactivates_the_account_and_is_then_refused(): void
    {
        $signUp = fn () => $this->app->make(ParticipantManagementServiceInterface::class)
            ->register(new RegisterParticipantDTO(tournamentId: $this->tournament->id, userId: $this->user->id));
        $this->startChanging(CarbonImmutable::now());

        $this->assertWaitsFor('for no key update', $signUp);
        DB::commit();

        try {
            $this->onSecond($signUp);
            $this->fail('Signing up should have been refused');
        } catch (UserNotAllowedToRegisterException) {
            $this->assertSame(0, ParticipantModel::query()->count());
        }
    }

    public function test_the_release_waits_for_a_restoration_and_then_takes_nothing_away(): void
    {
        $registration = $this->registration();
        DB::table('users')->where('id', $this->user->id)->update(['deleted_at' => now()]);
        $this->startChanging(null);

        $this->assertReleaseWaits();
        DB::commit();
        $this->release();

        $this->assertSame(ParticipantStatus::Confirmed, $registration->refresh()->status);
    }

    public function test_a_tournament_that_starts_just_then_keeps_the_registration(): void
    {
        $registration = $this->registration();
        DB::table('users')->where('id', $this->user->id)->update(['deleted_at' => now()]);
        DB::beginTransaction();
        TournamentModel::query()->whereKey($this->tournament->id)->update(['status' => 'in_progress']);

        $this->assertReleaseWaits();
        DB::commit();
        $this->release();

        $this->assertSame(ParticipantStatus::Confirmed, $registration->refresh()->status);
    }

    public function test_a_tournament_busy_with_something_else_loses_the_registration_afterwards(): void
    {
        $registration = $this->registration();
        DB::table('users')->where('id', $this->user->id)->update(['deleted_at' => now()]);
        DB::beginTransaction();
        TournamentModel::query()->whereKey($this->tournament->id)->update(['name' => 'Otro nombre']);

        $this->assertReleaseWaits();
        DB::commit();
        $this->release();

        $this->assertSame(ParticipantStatus::Withdrawn, $registration->refresh()->status);
    }

    private function release(): void
    {
        $this->onSecond(fn () => $this->app->make(GoneAccountRegistrations::class)->release($this->user->id));
    }

    private function assertReleaseWaits(): void
    {
        try {
            $this->release();
            $this->fail('It did not wait');
        } catch (RegistrationsNotReleasedException) {
            $this->addToAssertionCount(1);
        }
    }

    private function registration(): ParticipantModel
    {
        return ParticipantModel::create([
            'id' => (string) Str::uuid(),
            'tournament_id' => $this->tournament->id,
            'user_id' => $this->user->id,
            'status' => ParticipantStatus::Confirmed->value,
            'registered_at' => now(),
        ]);
    }

    /** Left uncommitted: its row lock stays held */
    private function startChanging(?CarbonImmutable $deletedAt): void
    {
        DB::beginTransaction();
        DB::table('users')->where('id', $this->user->id)->update(['deleted_at' => $deletedAt]);
    }
}
