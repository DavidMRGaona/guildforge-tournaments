<?php

declare(strict_types=1);

namespace Modules\Tournaments\Tests\Feature\Notifications;

use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Application\Services\UserServiceInterface;
use App\Application\SiteNotifications\DTOs\SiteNotificationDTO;
use App\Application\SiteNotifications\DTOs\SiteNotificationItemDTO;
use App\Application\SiteNotifications\Services\NoticesNamingPeopleInterface;
use App\Application\SiteNotifications\Services\SiteNotificationServiceInterface;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Domain\PersonalData\ValueObjects\PersonReference;
use App\Infrastructure\Persistence\Eloquent\Models\EventModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Livewire\Livewire;
use Modules\Tournaments\Application\DTOs\ReportMatchResultDTO;
use Modules\Tournaments\Application\Services\MatchReportingServiceInterface;
use Modules\Tournaments\Console\Commands\AnonymizeGuestsCommand;
use Modules\Tournaments\Domain\Enums\MatchResult;
use Modules\Tournaments\Domain\Enums\TournamentStatus;
use Modules\Tournaments\Domain\Events\ParticipantRegistered;
use Modules\Tournaments\Domain\Events\ParticipantWithdrawn;
use Modules\Tournaments\Domain\Repositories\MatchReportRepositoryInterface;
use Modules\Tournaments\Domain\Repositories\ParticipantRepositoryInterface;
use Modules\Tournaments\Domain\ValueObjects\ParticipantId;
use Modules\Tournaments\Filament\Resources\GameProfileResource;
use Modules\Tournaments\Filament\Resources\TournamentResource;
use Modules\Tournaments\Filament\Resources\TournamentResource\Pages\EditTournament;
use Modules\Tournaments\Filament\Resources\TournamentResource\RelationManagers\ParticipantsRelationManager;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\MatchModel;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\ParticipantModel;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\RoundModel;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\TournamentModel;
use Modules\Tournaments\Infrastructure\PersonalData\ParticipantsPersonalDataSource;
use Modules\Tournaments\Notifications\TournamentManagementNotification;
use Modules\Tournaments\Tests\Support\BuildsPersonalData;
use Modules\Tournaments\Tests\Support\GrantsPermissions;
use PHPUnit\Framework\Attributes\TestWith;
use RuntimeException;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\Support\Modules\ModuleTestCase;
use Tests\Support\Privacy\FakeRetentionPolicy;
use Tests\Support\SiteNotifications\AssertsNamedPeople;

/**
 * The notices of the accounts that manage tournaments name who registers, withdraws, disputes a
 * result or won the match: they say so, and go when that person's data goes.
 */
final class NoticesNamingParticipantsTest extends ModuleTestCase
{
    use AssertsNamedPeople;
    use BuildsPersonalData;
    use GrantsPermissions;
    use InteractsWithModulePanel;

    /** As it is stored: written out here, so changing it by mistake is seen. */
    private const string PARTICIPANT = 'tournaments.participant';

    protected ?string $moduleName = 'tournaments';

    protected bool $autoEnableModule = true;

    private TournamentModel $open;

    private UserModel $manager;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('es');
        $this->registerOnAdminPanel([GameProfileResource::class, TournamentResource::class]);

        $this->open = $this->tournament(TournamentStatus::RegistrationOpen, ['allow_guests' => true, 'result_reporting' => 'players_with_confirmation']);
        $this->manager = $this->userWith('tournaments:tournaments.manage_participants', 'tournaments:tournaments.report_results');
    }

    /**
     * @param  TournamentManagementNotification::REGISTERED|TournamentManagementNotification::WITHDRAWN  $kind
     */
    #[TestWith([TournamentManagementNotification::REGISTERED])]
    #[TestWith([TournamentManagementNotification::WITHDRAWN])]
    public function test_a_notice_names_the_registration_of_a_guest(string $kind): void
    {
        $guest = $this->guest($this->open);

        $this->assertNoticeNames([$this->named($guest)], $this->noticeAbout($guest, $kind));
    }

    /**
     * @param  TournamentManagementNotification::REGISTERED|TournamentManagementNotification::WITHDRAWN  $kind
     */
    #[TestWith([TournamentManagementNotification::REGISTERED])]
    #[TestWith([TournamentManagementNotification::WITHDRAWN])]
    public function test_a_notice_names_the_registration_of_an_account_besides_the_account(string $kind): void
    {
        $user = UserModel::factory()->create();
        $participant = $this->entry($user);

        $this->assertNoticeNames([PersonReference::account($user->id), $this->named($participant)], $this->noticeAbout($participant, $kind));
    }

    public function test_every_listener_says_whom_its_notice_names(): void
    {
        $guest = $this->guest($this->open);
        $this->registered($guest);
        $this->assertSame([$this->named($guest)->value()], $this->storedReferences());
        $this->app->make(SiteNotificationServiceInterface::class)->markAllRead($this->manager);

        event(ParticipantWithdrawn::create($guest->id, $this->open->id, null, 'ana@example.com', 'Ana García'));
        $this->assertSame(2, DB::table('site_notification_people')->where('reference', $this->named($guest)->value())->count());
    }

    public function test_a_dispute_names_the_winner_who_did_not_cause_it(): void
    {
        [$one, $two] = $this->disputedMatch(MatchResult::PlayerOneWin);

        $notice = $this->onlyNotice();
        $this->assertStringContainsString('Luis', $notice->title);
        $this->assertStringContainsString('Ana', (string) $notice->body);
        $this->assertEqualsCanonicalizing([
            $this->named($one)->value(),
            $this->named($two)->value(),
            PersonReference::account($one->user_id)->value(),
            // The core keeps the actor as a reference too
            PersonReference::account($two->user_id)->value(),
        ], $this->storedReferences());
    }

    public function test_a_dispute_of_a_draw_names_only_who_disputes_it(): void
    {
        [, $two] = $this->disputedMatch(MatchResult::Draw);

        $this->assertStringNotContainsString('Ana', (string) $this->onlyNotice()->body);
        $this->assertEqualsCanonicalizing([$this->named($two)->value(), PersonReference::account($two->user_id)->value()], $this->storedReferences());
    }

    public function test_erasing_a_guest_forgets_their_notices_and_nobody_elses(): void
    {
        $guest = $this->guest($this->open);
        $other = $this->guest($this->open, 'Luis Pérez', 'luis@example.com');
        $this->keepNoticesNaming($this->named($guest));
        $this->keepNoticesNaming($this->named($other));

        $this->erase(PersonalDataSubject::forEmail('ana@example.com'));

        $this->assertNoNoticeNames($this->named($guest));
        $this->assertSame([1, 1], $this->noticesNaming($this->named($other)));
    }

    public function test_anonymizing_an_account_forgets_what_names_its_registration_as_a_guest(): void
    {
        $user = UserModel::factory()->create();
        $guest = $this->guest($this->open);
        $this->registered($guest);
        $this->assertStringContainsString('Ana García', $this->onlyNotice()->title);
        // Taken to an account since: only the registration tells whose the notice is
        $guest->update(['user_id' => $user->id, 'guest_name' => null, 'guest_email' => null]);

        $this->app->make(UserServiceInterface::class)->anonymize($user->id);

        $this->assertNoNoticeNames($this->named($guest));
        $this->assertSame([], $this->notices());
    }

    public function test_a_group_goes_whole_with_the_guest_it_names(): void
    {
        $guest = $this->guest($this->open);
        $this->registered($guest);
        $this->registered($this->entry(UserModel::factory()->create(['name' => 'Luis'])));
        $this->assertSame(2, $this->onlyNotice()->count);

        $this->erase(PersonalDataSubject::forEmail('ana@example.com'));

        $this->assertSame([], $this->notices());
    }

    public function test_the_period_of_the_guests_forgets_their_notices(): void
    {
        $this->app->make(Kernel::class)->registerCommand($this->app->make(AnonymizeGuestsCommand::class));
        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::defaults());
        $guest = $this->guest($this->finishedTournament(['completed_at' => now()->subDays(91)]));
        $this->keepNoticesNaming($this->named($guest));

        Artisan::call('tournaments:anonymize-guests');

        $this->assertNotNull($guest->refresh()->anonymized_at);
        $this->assertNoNoticeNames($this->named($guest));
    }

    public function test_an_erasure_that_cannot_forget_the_notices_erases_nothing(): void
    {
        $guest = $this->guest($this->open);
        $this->failToForget();

        try {
            $this->erase(PersonalDataSubject::forEmail('ana@example.com'));
            $this->fail('The erasure went on.');
        } catch (RuntimeException $e) {
            $this->assertSame('No notices today', $e->getMessage());
        }

        $this->assertSame('Ana García', $guest->refresh()->guest_name);
    }

    public function test_deleting_participants_from_the_panel_forgets_their_notices(): void
    {
        $this->actingAsPanelAdmin();
        $one = $this->guest($this->open);
        $two = $this->guest($this->open, 'Luis Pérez', 'luis@example.com');
        $three = $this->entry(UserModel::factory()->create());
        array_map(fn (ParticipantModel $participant) => $this->keepNoticesNaming($this->named($participant)), [$one, $two, $three]);

        $list = Livewire::test(ParticipantsRelationManager::class, ['ownerRecord' => $this->open->refresh(), 'pageClass' => EditTournament::class]);
        $list->callTableAction('delete', $one);
        $this->assertNoNoticeNames($this->named($one));
        $list->callTableBulkAction('delete', [$two, $three]);

        $this->assertSame(0, $this->open->participants()->count());
        $this->assertNoNoticeNames($this->named($two));
        $this->assertNoNoticeNames($this->named($three));
    }

    public function test_deleting_a_participant_through_the_repository_forgets_their_notices(): void
    {
        $guest = $this->guest($this->open);
        $this->keepNoticesNaming($this->named($guest));

        $this->app->make(ParticipantRepositoryInterface::class)->delete(ParticipantId::fromString($guest->id));

        $this->assertNull($guest->fresh());
        $this->assertNoNoticeNames($this->named($guest));
    }

    public function test_a_participant_stays_when_their_notices_cannot_be_forgotten(): void
    {
        $guest = $this->guest($this->open);
        $this->failToForget();

        $this->assertThrows(static fn () => $guest->delete(), RuntimeException::class);

        $this->assertTrue(ParticipantModel::query()->whereKey($guest->id)->exists());
    }

    public function test_deleting_a_participant_locks_the_tournament_before_anything_else(): void
    {
        $guest = $this->guest($this->open);
        DB::enableQueryLog();

        $guest->delete();

        // The order of an erasure, so neither waits for the other: tournament, participant, notices
        $tables = array_values(array_filter(array_map(
            static fn (array $query): ?string => preg_match('/"(tournaments_tournaments|tournaments_participants|user_mail_digest_items|site_notifications)"/', (string) $query['query'], $table) === 1 ? $table[1] : null,
            DB::getQueryLog(),
        )));
        $this->assertSame(['tournaments_tournaments', 'tournaments_participants', 'user_mail_digest_items', 'site_notifications'], array_values(array_unique($tables)));
    }

    public function test_deleting_a_tournament_or_its_event_forgets_the_notices_that_name_its_participants(): void
    {
        $guest = $this->guest($this->open);
        $another = $this->tournament(TournamentStatus::RegistrationOpen);
        $elsewhere = $this->guest($another);
        $this->keepNoticesNaming($this->named($guest));
        $this->keepNoticesNaming($this->named($elsewhere));

        $this->open->delete();
        $this->assertNoNoticeNames($this->named($guest));
        $this->assertSame([1, 1], $this->noticesNaming($this->named($elsewhere)));

        EventModel::query()->findOrFail($another->event_id)->delete();
        $this->assertNull($elsewhere->fresh());
        $this->assertNoNoticeNames($this->named($elsewhere));
    }

    public function test_a_notice_still_in_the_queue_never_reaches_the_bell_once_the_guest_is_erased(): void
    {
        $this->queueNotices();
        $guest = $this->guest($this->open);
        $staying = $this->guest($this->open, 'Luis Pérez', 'luis@example.com');
        $this->registered($guest);
        $this->registered($staying);

        $this->erase(PersonalDataSubject::forEmail('ana@example.com'));
        $this->workTheQueue();

        $notice = $this->onlyNotice();
        $this->assertSame(1, $notice->count);
        $this->assertStringContainsString('Luis Pérez', $notice->title);
    }

    public function test_a_notice_still_in_the_queue_never_reaches_the_bell_once_the_registration_is_deleted(): void
    {
        $this->queueNotices();
        $guest = $this->guest($this->open);
        $this->registered($guest);

        $guest->delete();
        $this->workTheQueue();

        $this->assertSame([], $this->notices());
    }

    public function test_a_notice_still_in_the_queue_finds_the_account_that_took_the_registration_erased(): void
    {
        $this->queueNotices();
        $user = UserModel::factory()->create();
        $guest = $this->guest($this->open);
        $this->registered($guest);
        $guest->update(['user_id' => $user->id, 'guest_name' => null, 'guest_email' => null]);

        $this->app->make(UserServiceInterface::class)->anonymize($user->id);
        $this->workTheQueue();

        $this->assertSame([], $this->notices());
    }

    public function test_a_dispute_still_in_the_queue_arrives_without_the_winner_once_erased(): void
    {
        $this->queueNotices();
        [$one, $two] = $this->disputedMatch(MatchResult::PlayerOneWin);

        $this->app->make(UserServiceInterface::class)->anonymize((string) $one->user_id);
        $this->workTheQueue();

        // Somebody still has to decide the result
        $notice = $this->onlyNotice();
        $this->assertStringContainsString('Luis', $notice->title);
        $this->assertNull($notice->body);
        $this->assertEqualsCanonicalizing([$this->named($two)->value(), PersonReference::account($two->user_id)->value()], $this->storedReferences());
    }

    public function test_a_dispute_still_in_the_queue_arrives_without_who_disputed_it_once_erased(): void
    {
        $this->queueNotices();
        [$one, $two] = $this->disputedMatch(MatchResult::PlayerOneWin);

        $this->app->make(UserServiceInterface::class)->anonymize((string) $two->user_id);
        $this->workTheQueue();

        $notice = $this->onlyNotice();
        $this->assertStringNotContainsString('Luis', $notice->title);
        $this->assertStringContainsString(__('tournaments::messages.participants.unknown'), $notice->title);
        $this->assertStringContainsString('Ana', (string) $notice->body);
        $this->assertEqualsCanonicalizing([$this->named($one)->value(), PersonReference::account($one->user_id)->value()], $this->storedReferences());
    }

    public function test_a_notice_queued_before_it_said_whom_it_names_is_kept_only_for_an_account(): void
    {
        $user = UserModel::factory()->create();

        $this->assertNull($this->queuedBefore(TournamentManagementNotification::REGISTERED, null, '1 de 8')->toSiteNotification($this->manager));
        $this->assertSame('1 de 8', $this->queuedBefore(TournamentManagementNotification::REGISTERED, $user->id, '1 de 8')->toSiteNotification($this->manager)?->body);

        // The result may name a winner nobody can look for
        $dispute = $this->queuedBefore(TournamentManagementNotification::DISPUTED, $user->id, 'Gana Luis')->toSiteNotification($this->manager);
        $this->assertNotNull($dispute);
        $this->assertNull($dispute->body);
    }

    /**
     * @param  TournamentManagementNotification::REGISTERED|TournamentManagementNotification::DISPUTED  $kind
     */
    private function queuedBefore(string $kind, ?string $actorId, string $body): TournamentManagementNotification
    {
        return new TournamentManagementNotification(
            kind: $kind,
            tournamentId: $this->open->id,
            tournamentName: 'Torneo de prueba',
            actorName: 'Ana García',
            actorId: $actorId,
            body: $body,
        );
    }

    private function named(ParticipantModel $participant): PersonReference
    {
        return PersonReference::of(self::PARTICIPANT, $participant->id);
    }

    /**
     * @param  TournamentManagementNotification::REGISTERED|TournamentManagementNotification::WITHDRAWN  $kind
     */
    private function noticeAbout(ParticipantModel $participant, string $kind): ?SiteNotificationDTO
    {
        return (new TournamentManagementNotification(
            kind: $kind,
            tournamentId: $this->open->id,
            tournamentName: 'Torneo de prueba',
            actorName: 'Ana García',
            actorId: $participant->user_id,
            participantId: $participant->id,
        ))->toSiteNotification($this->manager);
    }

    private function entry(UserModel $user): ParticipantModel
    {
        return ParticipantModel::create(['tournament_id' => $this->open->id, 'user_id' => $user->id, 'status' => 'confirmed']);
    }

    private function registered(ParticipantModel $participant): void
    {
        event(ParticipantRegistered::create($participant->id, $this->open->id, $participant->user_id, $participant->guest_email, $participant->user_id === null));
    }

    /**
     * Ana reports the result and Luis disputes it.
     *
     * @return array{ParticipantModel, ParticipantModel} Ana and Luis
     */
    private function disputedMatch(MatchResult $result): array
    {
        $one = $this->entry(UserModel::factory()->create(['name' => 'Ana']));
        $two = $this->entry(UserModel::factory()->create(['name' => 'Luis']));
        $this->open->update(['status' => 'in_progress']);
        $round = RoundModel::create(['tournament_id' => $this->open->id, 'round_number' => 1, 'status' => 'in_progress']);
        $match = MatchModel::create(['round_id' => $round->id, 'player_1_id' => $one->id, 'player_2_id' => $two->id, 'result' => 'not_played']);
        $reporting = $this->app->make(MatchReportingServiceInterface::class);
        $reporting->report(new ReportMatchResultDTO(matchId: $match->id, result: $result, reportedById: (string) $one->user_id));
        $report = $this->app->make(MatchReportRepositoryInterface::class)->find($match->id);
        $this->assertNotNull($report);
        $reporting->dispute($match->id, (string) $two->user_id, 'No fue así', $report->fingerprint());

        return [$one, $two];
    }

    private function erase(PersonalDataSubject $subject): void
    {
        DB::transaction(fn () => $this->app->make(ParticipantsPersonalDataSource::class)->eraseFor($subject));
    }

    private function failToForget(): void
    {
        $notices = $this->createStub(NoticesNamingPeopleInterface::class);
        $notices->method('forget')->willThrowException(new RuntimeException('No notices today'));
        $this->app->instance(NoticesNamingPeopleInterface::class, $notices);
    }

    private function queueNotices(): void
    {
        config()->set('queue.default', 'database');
    }

    /** One job at a time until none is left, as a worker does. */
    private function workTheQueue(): void
    {
        $this->assertGreaterThan(0, DB::table('jobs')->count());

        for ($left = 50; $left > 0 && DB::table('jobs')->exists(); $left--) {
            Artisan::call('queue:work', ['--once' => true, '--sleep' => 0]);
        }

        $this->assertSame(0, DB::table('jobs')->count());
        $this->assertSame(0, DB::table('failed_jobs')->count());
    }

    /**
     * @return list<SiteNotificationItemDTO>
     */
    private function notices(): array
    {
        return $this->app->make(SiteNotificationServiceInterface::class)->latest($this->manager, 10);
    }

    private function onlyNotice(): SiteNotificationItemDTO
    {
        $notices = $this->notices();
        $this->assertCount(1, $notices);

        return $notices[0];
    }

    /**
     * @return list<string> Whom the manager's notices name.
     */
    private function storedReferences(): array
    {
        return array_values(DB::table('site_notification_people')
            ->whereIn('site_notification_id', DB::table('site_notifications')->where('user_id', $this->manager->id)->select('id'))
            ->pluck('reference')
            ->map(static fn (mixed $reference): string => is_string($reference) ? $reference : '')
            ->all());
    }
}
