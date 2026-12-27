<?php

declare(strict_types=1);

namespace Modules\Tournaments;

use App\Application\Activity\Contracts\ActivitySourceInterface;
use App\Application\Authorization\Services\AuthorizationServiceInterface;
use App\Application\Calendar\Contracts\CalendarAttendanceSourceInterface;
use App\Application\Cookies\DTOs\DeclaredCookieDTO;
use App\Application\Cookies\Services\CookieDeclarationRegistryInterface;
use App\Application\EventParticipants\Contracts\EventParticipantSourceInterface;
use App\Application\Legal\Contracts\PrivacyPolicyPiecesInterface;
use App\Application\Linking\Contracts\LinkableRecordSourceInterface;
use App\Application\Mail\Content\Contracts\EditableMailInterface;
use App\Application\Mail\Contracts\MailSubjectTitleSourceInterface;
use App\Application\Mail\DTOs\MailCategoryDTO;
use App\Application\Media\Contracts\MediaUsageSourceInterface;
use App\Application\Modules\DTOs\ModuleRouteDTO;
use App\Application\Modules\DTOs\NavigationItemDTO;
use App\Application\Modules\DTOs\PagePrefixDTO;
use App\Application\Modules\DTOs\PermissionDTO;
use App\Application\Modules\DTOs\SlotRegistrationDTO;
use App\Application\PeriodActivities\Contracts\PeriodActivitySourceInterface;
use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Application\Profiles\Contracts\ProfileSectionInterface;
use App\Application\Profiles\Contracts\ProfileStatInterface;
use App\Application\Proposals\Contracts\EventProposalRequestInterface;
use App\Application\Search\Contracts\IndexedSearchSourceInterface;
use App\Application\Services\SiteBrandingServiceInterface;
use App\Application\Surveys\Contracts\SurveySubjectSourceInterface;
use App\Domain\Events\UserAnonymized;
use App\Domain\Events\UserDeactivated;
use App\Domain\Navigation\Enums\MenuLocation;
use App\Filament\Resources\EventResource;
use App\Infrastructure\Media\Observers\RefreshMediaUsagesObserver;
use App\Infrastructure\Persistence\Eloquent\Models\EventModel;
use App\Modules\ModuleServiceProvider;
use Filament\Pages\Page;
use Filament\Schemas\Components\Component;
use Illuminate\Cache\RateLimiting\Limit;
use Illuminate\Console\Scheduling\Schedule;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Facades\RateLimiter;
use Inertia\Inertia;
use Livewire\Livewire;
use Modules\Tournaments\Application\DTOs\Response\TournamentResponseDTO;
use Modules\Tournaments\Application\Services\AccountPresenceInterface;
use Modules\Tournaments\Application\Services\GuestConfirmationQueryInterface;
use Modules\Tournaments\Application\Services\GuestRegistrationSettingsInterface;
use Modules\Tournaments\Application\Services\MatchQueryServiceInterface;
use Modules\Tournaments\Application\Services\MatchReportingServiceInterface;
use Modules\Tournaments\Application\Services\MatchResultServiceInterface;
use Modules\Tournaments\Application\Services\ParticipantManagementServiceInterface;
use Modules\Tournaments\Application\Services\ProfileTournamentQueryServiceInterface;
use Modules\Tournaments\Application\Services\RegistrationLockInterface;
use Modules\Tournaments\Application\Services\RoundManagementServiceInterface;
use Modules\Tournaments\Application\Services\RoundQueryServiceInterface;
use Modules\Tournaments\Application\Services\ScoringRuleEvaluatorInterface;
use Modules\Tournaments\Application\Services\StandingsServiceInterface;
use Modules\Tournaments\Application\Services\TournamentLifecycleServiceInterface;
use Modules\Tournaments\Application\Services\TournamentOrganizersInterface;
use Modules\Tournaments\Application\Services\TournamentParticipantInformationInterface;
use Modules\Tournaments\Application\Services\TournamentQueryServiceInterface;
use Modules\Tournaments\Application\Services\UserDataProviderInterface;
use Modules\Tournaments\Console\Commands\AnonymizeGuestsCommand;
use Modules\Tournaments\Console\Commands\ExpireGuestRegistrationsCommand;
use Modules\Tournaments\Console\Commands\SendTournamentRemindersCommand;
use Modules\Tournaments\Domain\Events\GuestConfirmationRequested;
use Modules\Tournaments\Domain\Events\MatchResultDisputed;
use Modules\Tournaments\Domain\Events\MatchResultReported;
use Modules\Tournaments\Domain\Events\ParticipantConfirmed;
use Modules\Tournaments\Domain\Events\ParticipantDisqualified;
use Modules\Tournaments\Domain\Events\ParticipantRegistered;
use Modules\Tournaments\Domain\Events\ParticipantWithdrawn;
use Modules\Tournaments\Domain\Events\TournamentCancelled;
use Modules\Tournaments\Domain\Repositories\GameProfileRepositoryInterface;
use Modules\Tournaments\Domain\Repositories\MatchHistoryRepositoryInterface;
use Modules\Tournaments\Domain\Repositories\MatchReportRepositoryInterface;
use Modules\Tournaments\Domain\Repositories\MatchRepositoryInterface;
use Modules\Tournaments\Domain\Repositories\ParticipantRepositoryInterface;
use Modules\Tournaments\Domain\Repositories\RoundRepositoryInterface;
use Modules\Tournaments\Domain\Repositories\StandingRepositoryInterface;
use Modules\Tournaments\Domain\Repositories\TournamentRepositoryInterface;
use Modules\Tournaments\Domain\Services\Clock;
use Modules\Tournaments\Domain\Services\StandingCalculatorServiceInterface;
use Modules\Tournaments\Domain\Services\SwissPairingServiceInterface;
use Modules\Tournaments\Domain\Services\TiebreakerCalculatorInterface;
use Modules\Tournaments\Filament\Pages\TournamentsSettings;
use Modules\Tournaments\Filament\RelationManagers\TournamentConfigRelationManager;
use Modules\Tournaments\Filament\Resources\GameProfileResource\Pages\CreateGameProfile;
use Modules\Tournaments\Filament\Resources\GameProfileResource\Pages\EditGameProfile;
use Modules\Tournaments\Filament\Resources\GameProfileResource\Pages\ListGameProfiles;
use Modules\Tournaments\Filament\Resources\TournamentResource\Pages\CreateTournament;
use Modules\Tournaments\Filament\Resources\TournamentResource\Pages\EditTournament;
use Modules\Tournaments\Filament\Resources\TournamentResource\Pages\ListTournaments;
use Modules\Tournaments\Filament\Resources\TournamentResource\RelationManagers\MatchesRelationManager;
use Modules\Tournaments\Filament\Resources\TournamentResource\RelationManagers\ParticipantsRelationManager as TournamentParticipantsRelationManager;
use Modules\Tournaments\Filament\Resources\TournamentResource\RelationManagers\RoundsRelationManager;
use Modules\Tournaments\Infrastructure\Activity\AnnouncesActivityChanges;
use Modules\Tournaments\Infrastructure\Activity\TournamentActivitySource;
use Modules\Tournaments\Infrastructure\Calendar\TournamentAttendanceSource;
use Modules\Tournaments\Infrastructure\EventParticipants\TournamentEventParticipantSource;
use Modules\Tournaments\Infrastructure\Legal\PrivacyPolicyLink;
use Modules\Tournaments\Infrastructure\Legal\TournamentsPolicyPieces;
use Modules\Tournaments\Infrastructure\Linking\TournamentLinkableRecordSource;
use Modules\Tournaments\Infrastructure\Mail\TournamentMailSubjectTitleSource;
use Modules\Tournaments\Infrastructure\Media\TournamentMediaSource;
use Modules\Tournaments\Infrastructure\Observers\TournamentObserver;
use Modules\Tournaments\Infrastructure\PeriodActivities\TournamentPeriodActivitySource;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\GameProfileModel;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\TournamentModel;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Repositories\EloquentGameProfileRepository;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Repositories\EloquentMatchHistoryRepository;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Repositories\EloquentMatchReportRepository;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Repositories\EloquentMatchRepository;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Repositories\EloquentParticipantRepository;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Repositories\EloquentRoundRepository;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Repositories\EloquentStandingRepository;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Repositories\EloquentTournamentRepository;
use Modules\Tournaments\Infrastructure\PersonalData\OrganizersPersonalDataSource;
use Modules\Tournaments\Infrastructure\PersonalData\ParticipantsPersonalDataSource;
use Modules\Tournaments\Infrastructure\PersonalData\ResultsPersonalDataSource;
use Modules\Tournaments\Infrastructure\Profiles\TournamentsPlayedProfileStat;
use Modules\Tournaments\Infrastructure\Profiles\TournamentsProfileSection;
use Modules\Tournaments\Infrastructure\Proposals\TournamentProposalRequest;
use Modules\Tournaments\Infrastructure\Search\RefreshesSearchDocuments;
use Modules\Tournaments\Infrastructure\Search\TournamentSearchSource;
use Modules\Tournaments\Infrastructure\Services\DatabaseRegistrationLock;
use Modules\Tournaments\Infrastructure\Services\GuestConfirmationQuery;
use Modules\Tournaments\Infrastructure\Services\GuestRegistrationSettings;
use Modules\Tournaments\Infrastructure\Services\LockedAccountPresence;
use Modules\Tournaments\Infrastructure\Services\MatchQueryService;
use Modules\Tournaments\Infrastructure\Services\MatchReportingService;
use Modules\Tournaments\Infrastructure\Services\MatchResultService;
use Modules\Tournaments\Infrastructure\Services\ParticipantManagementService;
use Modules\Tournaments\Infrastructure\Services\ProfileTournamentQueryService;
use Modules\Tournaments\Infrastructure\Services\ProfileTournamentsDataProvider;
use Modules\Tournaments\Infrastructure\Services\RoundManagementService;
use Modules\Tournaments\Infrastructure\Services\RoundQueryService;
use Modules\Tournaments\Infrastructure\Services\ScoringRuleEvaluator;
use Modules\Tournaments\Infrastructure\Services\StandingCalculatorService;
use Modules\Tournaments\Infrastructure\Services\StandingsService;
use Modules\Tournaments\Infrastructure\Services\SwissPairingService;
use Modules\Tournaments\Infrastructure\Services\SystemClock;
use Modules\Tournaments\Infrastructure\Services\TiebreakerCalculator;
use Modules\Tournaments\Infrastructure\Services\TournamentLifecycleService;
use Modules\Tournaments\Infrastructure\Services\TournamentOrganizers;
use Modules\Tournaments\Infrastructure\Services\TournamentParticipantInformation;
use Modules\Tournaments\Infrastructure\Services\TournamentQueryService;
use Modules\Tournaments\Infrastructure\Services\UserDataProvider;
use Modules\Tournaments\Infrastructure\Surveys\TournamentSurveySubjectSource;
use Modules\Tournaments\Listeners\ReleaseSpotsOfGoneAccount;
use Modules\Tournaments\Listeners\SendGuestConfirmationRequest;
use Modules\Tournaments\Listeners\SendMatchResultDisputedEmails;
use Modules\Tournaments\Listeners\SendMatchResultReportedEmail;
use Modules\Tournaments\Listeners\SendParticipantConfirmedEmail;
use Modules\Tournaments\Listeners\SendParticipantDisqualifiedEmail;
use Modules\Tournaments\Listeners\SendParticipantRegisteredEmails;
use Modules\Tournaments\Listeners\SendParticipantWithdrawnEmail;
use Modules\Tournaments\Listeners\SendTournamentCancelledEmails;
use Modules\Tournaments\Notifications\EditableMails\RegistrationApprovedEditableMail;
use Modules\Tournaments\Notifications\EditableMails\RegistrationConfirmedEditableMail;
use Modules\Tournaments\Notifications\EditableMails\RegistrationReceivedEditableMail;
use Modules\Tournaments\Notifications\EditableMails\TournamentCancelledEditableMail;
use Modules\Tournaments\Notifications\EditableMails\TournamentReminderEditableMail;
use Modules\Tournaments\Notifications\TournamentManagementNotification;
use Modules\Tournaments\Policies\GameProfilePolicy;
use Modules\Tournaments\Policies\TournamentPolicy;
use Symfony\Component\HttpFoundation\Response as HttpResponse;

final class TournamentsServiceProvider extends ModuleServiceProvider
{
    /** Mail category keys: stored with each person's choice, so they never change. */
    public const string MAIL_REGISTRATIONS = 'tournaments.registrations';

    public const string MAIL_RESULTS = 'tournaments.results';

    public const string MAIL_REMINDERS = 'tournaments.reminders';

    /** Bell only: registrations, withdrawals and disputed results, for the accounts that manage tournaments. */
    public const string MAIL_MANAGEMENT = 'tournaments.management';

    public function moduleName(): string
    {
        return 'tournaments';
    }

    public function register(): void
    {
        parent::register();

        $this->registerModelExtensions();
        $this->registerRepositories();
        $this->registerDomainServices();
        $this->registerApplicationServices();
    }

    public function boot(): void
    {
        parent::boot();

        $this->registerEventListeners();
        $this->registerModelObservers();
        $this->registerCommands();
        $this->registerSchedule();
        $this->registerRateLimiters();
        $this->declareGuestCookie();
        $this->shareInertiaData();
        $this->shareProfileTournamentsData();
        $this->registerLivewireComponents();
        $this->registerFilamentExtensions();
    }

    /**
     * The browser remembers guest registrations in a `preferences` cookie, declared in the core's
     * registry: a cookie consent module, when installed, lists it in its banner.
     */
    private function declareGuestCookie(): void
    {
        $this->callAfterResolving(
            CookieDeclarationRegistryInterface::class,
            function (CookieDeclarationRegistryInterface $registry): void {
                $registry->declare(new DeclaredCookieDTO(
                    name: 'tn_guest_registrations',
                    categorySlug: 'preferences',
                    // The association's name from the site settings, APP_NAME when it is blank
                    provider: $this->app->make(SiteBrandingServiceInterface::class)->siteName(),
                    purpose: (string) __('tournaments::messages.cookies.guest_registrations_purpose'),
                    duration: (string) __('tournaments::messages.cookies.guest_registrations_duration'),
                ));
            },
        );
    }

    private function registerCommands(): void
    {
        if ($this->app->runningInConsole()) {
            $this->commands([
                AnonymizeGuestsCommand::class,
                ExpireGuestRegistrationsCommand::class,
                SendTournamentRemindersCommand::class,
            ]);
        }
    }

    /**
     * Unconfirmed guest registrations lapse with the clock, and guests lose their data once the
     * site's retention period has passed.
     */
    private function registerSchedule(): void
    {
        $this->callAfterResolving(Schedule::class, function (Schedule $schedule): void {
            $schedule->command('tournaments:expire-guest-registrations')
                ->everyFiveMinutes()
                // A run takes seconds; a killed one must not block the expiry for a day
                ->withoutOverlapping(10);

            $schedule->command('tournaments:anonymize-guests')
                ->dailyAt('04:20')
                ->withoutOverlapping(60);

            // Does nothing until reminders are enabled in the module settings
            $schedule->command('tournaments:send-reminders')
                ->hourly()
                ->withoutOverlapping(10);
        });
    }

    private function registerEventListeners(): void
    {
        Event::listen(ParticipantRegistered::class, SendParticipantRegisteredEmails::class);
        Event::listen(ParticipantWithdrawn::class, SendParticipantWithdrawnEmail::class);
        Event::listen(GuestConfirmationRequested::class, SendGuestConfirmationRequest::class);
        Event::listen(TournamentCancelled::class, SendTournamentCancelledEmails::class);
        Event::listen(ParticipantDisqualified::class, SendParticipantDisqualifiedEmail::class);
        Event::listen(ParticipantConfirmed::class, SendParticipantConfirmedEmail::class);
        Event::listen(MatchResultReported::class, SendMatchResultReportedEmail::class);
        Event::listen(MatchResultDisputed::class, SendMatchResultDisputedEmails::class);
        // An account that goes leaves the tournaments that have not started
        Event::listen([UserDeactivated::class, UserAnonymized::class], ReleaseSpotsOfGoneAccount::class);
    }

    /**
     * Guest registrations per IP, from the module settings; signed-in users are not limited (the
     * route is shared). The guest confirmation link (page and button) per IP, wide enough for a
     * person and tight enough to stop guessing tokens. The public check-in per IP, for everyone,
     * so emails cannot be tried in bulk. Over any limit: a translated message, never an error page.
     */
    private function registerRateLimiters(): void
    {
        RateLimiter::for('tournaments-guest-registration', static function (Request $request): Limit|array {
            if ($request->user() !== null) {
                return Limit::none();
            }

            $settings = app(GuestRegistrationSettingsInterface::class);
            $ip = $request->ip() ?? 'unknown';
            $tooMany = static function (Request $request, array $headers): HttpResponse {
                $message = (string) __('tournaments::messages.errors.too_many_registration_attempts');

                // Inertia visits go back to the form with the error, like any other refusal
                if ($request->header('X-Inertia') === null && $request->expectsJson()) {
                    return response()->json(['message' => $message], 429, $headers);
                }

                return back()->withErrors(['registration' => $message])->with('error', $message);
            };

            return [
                Limit::perMinute($settings->perMinute())->by('tn-guest-min|'.$ip)->response($tooMany),
                Limit::perHour($settings->perHour())->by('tn-guest-hour|'.$ip)->response($tooMany),
            ];
        });

        RateLimiter::for('tournaments-guest-confirmation', static function (Request $request): array {
            $ip = $request->ip() ?? 'unknown';
            $tooMany = static function (Request $request, array $headers): HttpResponse {
                $message = (string) __('tournaments::messages.guest_confirmation.too_many_attempts');

                return $request->expectsJson()
                    ? response()->json(['message' => $message], 429, $headers)
                    : response($message, 429, $headers);
            };

            // Distinct keys: limits sharing a key would share one counter
            return [
                Limit::perMinute(20)->by('minute:'.$ip)->response($tooMany),
                Limit::perHour(100)->by('hour:'.$ip)->response($tooMany),
            ];
        });

        RateLimiter::for('tournaments-match-report', static function (Request $request): Limit {
            $tooMany = static fn (Request $request, array $headers): HttpResponse => response()->json(
                ['message' => __('tournaments::messages.my_match.errors.too_many_attempts')],
                429,
                $headers,
            );

            return Limit::perMinute(10)->by('user:'.($request->user()?->getAuthIdentifier() ?? $request->ip()))->response($tooMany);
        });

        RateLimiter::for('tournaments-public-check-in', static function (Request $request): array {
            $ip = $request->ip() ?? 'unknown';
            $tooMany = static function (Request $request, array $headers): HttpResponse {
                $message = (string) __('tournaments::messages.check_in.too_many_attempts');

                // Inertia visits go back to the form with the error, like any other refusal
                if ($request->header('X-Inertia') === null && $request->expectsJson()) {
                    return response()->json(['message' => $message], 429, $headers);
                }

                return back()->withErrors(['check_in' => $message])->with('error', $message);
            };

            // Distinct keys: limits sharing a key would share one counter
            return [
                Limit::perMinute(10)->by('tn-check-in-min|'.$ip)->response($tooMany),
                Limit::perHour(60)->by('tn-check-in-hour|'.$ip)->response($tooMany),
            ];
        });
    }

    /**
     * Keeps the media library's index of uses up to date when a tournament is saved or deleted. A
     * save that leaves the image, the status (a draft's image is hidden) and the name (its title)
     * alone refreshes nothing.
     */
    private function refreshMediaUsagesOnChange(): void
    {
        $observer = new RefreshMediaUsagesObserver(
            TournamentMediaSource::TYPE,
            static fn (Model $tournament): array => $tournament->wasRecentlyCreated || $tournament->wasChanged(['image_public_id', 'status', 'name'])
                ? [(string) $tournament->getKey()]
                : [],
        );

        TournamentModel::saved($observer->saved(...));
        TournamentModel::deleted($observer->deleted(...));
    }

    private function registerModelObservers(): void
    {
        TournamentModel::observe(TournamentObserver::class);
        RefreshesSearchDocuments::register();
        AnnouncesActivityChanges::register();
        $this->refreshMediaUsagesOnChange();

        // The database would drop an event's tournament by cascade, unseen: delete it as a model
        // first, so it is told to the surveys (and its image removed)
        EventModel::deleting(static function (EventModel $event): void {
            TournamentModel::query()->where('event_id', $event->getKey())->first()?->delete();
        });
    }

    private function registerModelExtensions(): void
    {
        EventModel::resolveRelationUsing('tournament', fn (EventModel $eventModel) => $eventModel->hasOne(TournamentModel::class, 'event_id', 'id'));
    }

    private function registerRepositories(): void
    {
        $this->app->bind(
            TournamentRepositoryInterface::class,
            EloquentTournamentRepository::class
        );

        $this->app->bind(
            ParticipantRepositoryInterface::class,
            EloquentParticipantRepository::class
        );

        $this->app->bind(
            RoundRepositoryInterface::class,
            EloquentRoundRepository::class
        );

        $this->app->bind(
            MatchRepositoryInterface::class,
            EloquentMatchRepository::class
        );

        $this->app->bind(
            MatchHistoryRepositoryInterface::class,
            EloquentMatchHistoryRepository::class
        );

        $this->app->bind(
            MatchReportRepositoryInterface::class,
            EloquentMatchReportRepository::class
        );

        $this->app->bind(
            StandingRepositoryInterface::class,
            EloquentStandingRepository::class
        );

        $this->app->bind(
            GameProfileRepositoryInterface::class,
            EloquentGameProfileRepository::class
        );
    }

    private function registerDomainServices(): void
    {
        $this->app->bind(
            SwissPairingServiceInterface::class,
            SwissPairingService::class
        );

        $this->app->bind(
            StandingCalculatorServiceInterface::class,
            StandingCalculatorService::class
        );

        $this->app->bind(
            TiebreakerCalculatorInterface::class,
            TiebreakerCalculator::class
        );

        $this->app->bind(
            Clock::class,
            SystemClock::class
        );
    }

    private function registerApplicationServices(): void
    {
        $this->app->bind(
            TournamentQueryServiceInterface::class,
            TournamentQueryService::class
        );

        $this->app->bind(AccountPresenceInterface::class, LockedAccountPresence::class);

        $this->app->bind(
            ParticipantManagementServiceInterface::class,
            ParticipantManagementService::class
        );

        $this->app->bind(
            RoundQueryServiceInterface::class,
            RoundQueryService::class
        );

        $this->app->bind(
            UserDataProviderInterface::class,
            UserDataProvider::class
        );

        $this->app->bind(
            MatchQueryServiceInterface::class,
            MatchQueryService::class
        );

        $this->app->bind(
            StandingsServiceInterface::class,
            StandingsService::class
        );

        $this->app->bind(
            RoundManagementServiceInterface::class,
            RoundManagementService::class
        );

        $this->app->bind(
            MatchResultServiceInterface::class,
            MatchResultService::class
        );

        $this->app->bind(
            MatchReportingServiceInterface::class,
            MatchReportingService::class
        );

        $this->app->bind(
            ScoringRuleEvaluatorInterface::class,
            ScoringRuleEvaluator::class
        );

        $this->app->bind(
            GuestRegistrationSettingsInterface::class,
            GuestRegistrationSettings::class
        );

        $this->app->bind(
            RegistrationLockInterface::class,
            DatabaseRegistrationLock::class
        );

        $this->app->bind(
            GuestConfirmationQueryInterface::class,
            GuestConfirmationQuery::class
        );

        $this->app->bind(
            TournamentOrganizersInterface::class,
            TournamentOrganizers::class
        );

        $this->app->bind(
            TournamentParticipantInformationInterface::class,
            TournamentParticipantInformation::class
        );

        $this->app->bind(
            TournamentLifecycleServiceInterface::class,
            TournamentLifecycleService::class
        );

        $this->app->bind(
            ProfileTournamentQueryServiceInterface::class,
            ProfileTournamentQueryService::class
        );
    }

    private function registerLivewireComponents(): void
    {
        if (! class_exists(Livewire::class)) {
            return;
        }

        // Event extension relation managers
        Livewire::component(
            'modules.tournaments.filament.relation-managers.tournament-config-relation-manager',
            TournamentConfigRelationManager::class
        );

        // TournamentResource pages
        Livewire::component(
            'modules.tournaments.filament.resources.tournament-resource.pages.list-tournaments',
            ListTournaments::class
        );

        Livewire::component(
            'modules.tournaments.filament.resources.tournament-resource.pages.create-tournament',
            CreateTournament::class
        );

        Livewire::component(
            'modules.tournaments.filament.resources.tournament-resource.pages.edit-tournament',
            EditTournament::class
        );

        // TournamentResource relation managers
        Livewire::component(
            'modules.tournaments.filament.resources.tournament-resource.relation-managers.participants-relation-manager',
            TournamentParticipantsRelationManager::class
        );

        Livewire::component(
            'modules.tournaments.filament.resources.tournament-resource.relation-managers.rounds-relation-manager',
            RoundsRelationManager::class
        );

        Livewire::component(
            'modules.tournaments.filament.resources.tournament-resource.relation-managers.matches-relation-manager',
            MatchesRelationManager::class
        );

        // GameProfileResource pages
        Livewire::component(
            'modules.tournaments.filament.resources.game-profile-resource.pages.list-game-profiles',
            ListGameProfiles::class
        );

        Livewire::component(
            'modules.tournaments.filament.resources.game-profile-resource.pages.create-game-profile',
            CreateGameProfile::class
        );

        Livewire::component(
            'modules.tournaments.filament.resources.game-profile-resource.pages.edit-game-profile',
            EditGameProfile::class
        );
    }

    private function registerFilamentExtensions(): void
    {
        if (! class_exists(EventResource::class)) {
            return;
        }

        EventResource::extendRelations([
            TournamentConfigRelationManager::class,
        ]);
    }

    private function shareInertiaData(): void
    {
        Inertia::share([
            'tournament' => $this->getTournamentForCurrentRoute(...),
            'userRegistration' => $this->getUserRegistrationForCurrentRoute(...),
            'canRegister' => $this->getCanRegisterForCurrentRoute(...),
            'guestConfirmation' => $this->getGuestConfirmationForCurrentRoute(...),
            'tournamentPrivacyPolicyUrl' => $this->getPrivacyPolicyUrlForCurrentRoute(...),
        ]);
    }

    /**
     * What the guest form of the event page says before submitting.
     *
     * @return array{mode: 'hold'|'wait', expires_at: string|null}|null
     */
    private function getGuestConfirmationForCurrentRoute(): ?array
    {
        $eventId = $this->getEventIdFromCurrentRoute();
        if ($eventId === null) {
            return null;
        }

        $tournament = $this->findTournamentByEventId($eventId);
        if (! $tournament instanceof TournamentResponseDTO) {
            return null;
        }

        return app(GuestConfirmationQueryInterface::class)->forTournament($tournament->id);
    }

    /**
     * Where the guest form of the event page links the privacy policy: null without such a form too.
     */
    private function getPrivacyPolicyUrlForCurrentRoute(): ?string
    {
        $eventId = auth()->guest() ? $this->getEventIdFromCurrentRoute() : null;

        return $eventId !== null && $this->findTournamentByEventId($eventId) instanceof TournamentResponseDTO
            ? app(PrivacyPolicyLink::class)->url()
            : null;
    }

    /**
     * Share profile tournaments data via Inertia for the account settings page.
     */
    private function shareProfileTournamentsData(): void
    {
        if (! class_exists(Inertia::class)) {
            return;
        }

        Inertia::share('profileTournaments', function (): ?array {
            $route = request()->route();
            if ($route?->getName() !== 'profile.show') {
                return null;
            }

            $user = auth()->user();
            if ($user === null) {
                return null;
            }

            $provider = app(ProfileTournamentsDataProvider::class);

            return $provider->getDataForUser((string) $user->id);
        });

        Inertia::share('profileTournamentsTotal', function (): ?int {
            $route = request()->route();
            if ($route?->getName() !== 'profile.show') {
                return null;
            }

            $user = auth()->user();
            if ($user === null) {
                return null;
            }

            $provider = app(ProfileTournamentsDataProvider::class);
            $data = $provider->getDataForUser((string) $user->id);

            return $data['total'] ?? 0;
        });
    }

    /**
     * @return array<string, mixed>|null
     */
    private function getTournamentForCurrentRoute(): ?array
    {
        $eventId = $this->getEventIdFromCurrentRoute();
        if ($eventId === null) {
            return null;
        }

        $tournament = $this->findTournamentByEventId($eventId);

        return $tournament?->toArray();
    }

    /**
     * @return array<string, mixed>|null
     */
    private function getUserRegistrationForCurrentRoute(): ?array
    {
        $user = auth()->user();
        if ($user === null) {
            return null;
        }

        $eventId = $this->getEventIdFromCurrentRoute();
        if ($eventId === null) {
            return null;
        }

        $tournament = $this->findTournamentByEventId($eventId);
        if (! $tournament instanceof TournamentResponseDTO) {
            return null;
        }

        $participantService = app(ParticipantManagementServiceInterface::class);
        $registration = $participantService->findByUserAndTournament(
            (string) $user->id,
            $tournament->id
        );

        return $registration?->toArray();
    }

    private function getCanRegisterForCurrentRoute(): bool
    {
        $eventId = $this->getEventIdFromCurrentRoute();
        if ($eventId === null) {
            return false;
        }

        $tournament = $this->findTournamentByEventId($eventId);
        if (! $tournament instanceof TournamentResponseDTO) {
            return false;
        }

        $tournamentQuery = app(TournamentQueryServiceInterface::class);
        $user = auth()->user();
        if ($user !== null) {
            $userDataProvider = app(UserDataProviderInterface::class);

            return $tournamentQuery->canUserRegister(
                $tournament->id,
                (string) $user->id,
                $userDataProvider->getUserRoles((string) $user->id)
            );
        }

        return $tournamentQuery->canUserRegister(
            $tournament->id,
            null,
            []
        );
    }

    /**
     * The event page asks for its tournament in several props: resolve it once per request.
     */
    private function findTournamentByEventId(string $eventId): ?TournamentResponseDTO
    {
        $key = 'tournaments.by_event.'.$eventId;
        $attributes = request()->attributes;

        if (! $attributes->has($key)) {
            $attributes->set($key, app(TournamentQueryServiceInterface::class)->findByEventId($eventId));
        }

        $tournament = $attributes->get($key);

        // A draft is not public yet, as on its own pages
        return $tournament instanceof TournamentResponseDTO && ! $tournament->isDraft() ? $tournament : null;
    }

    private function getEventIdFromCurrentRoute(): ?string
    {
        $route = request()->route();
        if ($route === null || $route->getName() !== 'events.show') {
            return null;
        }

        $slug = $route->parameter('slug');
        if (! is_string($slug)) {
            return null;
        }

        $event = EventModel::query()
            ->where('slug', $slug)
            ->where('is_published', true)
            ->first(['id']);

        return $event?->id;
    }

    /**
     * Mail categories people choose from in their account settings (core ≥ 3.47). The mail to the
     * organization's mailbox and to guests has none: there is no account to choose.
     *
     * @return list<MailCategoryDTO>
     */
    public function registerMailCategories(): array
    {
        return [
            MailCategoryDTO::mandatory(
                key: self::MAIL_REGISTRATIONS,
                section: 'tournaments::mail.categories.section',
                label: 'tournaments::mail.categories.registrations.label',
                description: 'tournaments::mail.categories.registrations.description',
                reason: 'tournaments::mail.categories.registrations.reason',
                site: true,
            ),
            MailCategoryDTO::mandatory(
                key: self::MAIL_RESULTS,
                section: 'tournaments::mail.categories.section',
                label: 'tournaments::mail.categories.results.label',
                description: 'tournaments::mail.categories.results.description',
                reason: 'tournaments::mail.categories.results.reason',
                site: true,
            ),
            MailCategoryDTO::optional(
                key: self::MAIL_REMINDERS,
                section: 'tournaments::mail.categories.section',
                label: 'tournaments::mail.categories.reminders.label',
                description: 'tournaments::mail.categories.reminders.description',
                site: true,
            ),
            // The tournament's address keeps getting these by mail; the accounts see them in the bell
            MailCategoryDTO::optional(
                key: self::MAIL_MANAGEMENT,
                section: 'tournaments::mail.categories.section',
                label: 'tournaments::mail.categories.management.label',
                description: 'tournaments::mail.categories.management.description',
                audience: static fn (object $user): bool => app(AuthorizationServiceInterface::class)->can($user, TournamentManagementNotification::permissionFor(TournamentManagementNotification::REGISTERED))
                    || app(AuthorizationServiceInterface::class)->can($user, TournamentManagementNotification::permissionFor(TournamentManagementNotification::DISPUTED)),
                site: true,
                mail: false,
            ),
        ];
    }

    /**
     * The mails a participant receives, which the association may adapt from the panel
     * (tournaments#212). The mails to the organization, the results and disqualification ones and
     * a guest's confirmation request (a signed link) stay as they are.
     *
     * @return list<class-string<EditableMailInterface>>
     */
    public function registerEditableMails(): array
    {
        return [
            RegistrationReceivedEditableMail::class,
            RegistrationConfirmedEditableMail::class,
            RegistrationApprovedEditableMail::class,
            TournamentReminderEditableMail::class,
            TournamentCancelledEditableMail::class,
        ];
    }

    /**
     * What the module keeps of people (core#1055): their registrations, what they did with results
     * and the tournaments they organize.
     *
     * @return list<class-string<PersonalDataSourceInterface>>
     */
    public function registerPersonalDataSources(): array
    {
        return [
            ParticipantsPersonalDataSource::class,
            ResultsPersonalDataSource::class,
            OrganizersPersonalDataSource::class,
        ];
    }

    /**
     * What the privacy policy says about the module (core >= 3.128, core#1278).
     *
     * @return array<class-string<PrivacyPolicyPiecesInterface>>
     */
    public function registerPrivacyPolicyPieces(): array
    {
        return [TournamentsPolicyPieces::class];
    }

    /**
     * Finished tournaments as activity (core contract, #774): who played and where they
     * finished, for whoever keeps a record of it (the achievements module).
     *
     * @return array<class-string<ActivitySourceInterface>>
     */
    public function registerActivitySources(): array
    {
        return [
            TournamentActivitySource::class,
        ];
    }

    /**
     * The tournaments held in a period, with how many people took part (core contract, #1021), for
     * the association's report of its activities.
     *
     * @return array<class-string<PeriodActivitySourceInterface>>
     */
    public function registerPeriodActivitySources(): array
    {
        return [
            TournamentPeriodActivitySource::class,
        ];
    }

    /**
     * What the tournaments somebody muted are called now (core contract, #1229). An older core
     * never asks for it.
     *
     * @return array<class-string<MailSubjectTitleSourceInterface>>
     */
    public function registerMailSubjectTitleSources(): array
    {
        return [TournamentMailSubjectTitleSource::class];
    }

    /**
     * Tournaments as survey subjects (core contract): asked only when a surveys module is
     * installed.
     *
     * @return array<class-string<SurveySubjectSourceInterface>>
     */
    public function registerSurveySubjectSources(): array
    {
        return [
            TournamentSurveySubjectSource::class,
        ];
    }

    /**
     * Who takes part in an event through its tournament (core contract, core#1004): the event's
     * surveys and its change notices reach the players, never the organizers for organizing.
     *
     * @return array<class-string<EventParticipantSourceInterface>>
     */
    public function registerEventParticipantSources(): array
    {
        return [
            TournamentEventParticipantSource::class,
        ];
    }

    /**
     * «¿Habrá torneo?» in event proposals (core ≥ 3.64): approving one creates the draft tournament.
     *
     * @return array<class-string<EventProposalRequestInterface>>
     */
    public function registerEventProposalRequests(): array
    {
        return [
            TournamentProposalRequest::class,
        ];
    }

    /**
     * Tournaments a person plays in or organizes, in their personal calendar (core ≥ 3.38).
     *
     * @return array<class-string<CalendarAttendanceSourceInterface>>
     */
    public function registerCalendarAttendanceSources(): array
    {
        return [
            TournamentAttendanceSource::class,
        ];
    }

    /**
     * The image of each tournament in the panel media library (core ≥ 3.53).
     *
     * @return array<class-string<MediaUsageSourceInterface>>
     */
    public function registerMediaSources(): array
    {
        return [
            TournamentMediaSource::class,
        ];
    }

    /**
     * Tournaments of the public listing in the site search (core ≥ 3.36).
     *
     * @return array<class-string<IndexedSearchSourceInterface>>
     */
    public function registerSearchSources(): array
    {
        return [
            TournamentSearchSource::class,
        ];
    }

    /**
     * Tournaments as records other modules can link to (core ≥ 3.68).
     *
     * @return array<class-string<LinkableRecordSourceInterface>>
     */
    public function registerLinkableRecordSources(): array
    {
        return [
            TournamentLinkableRecordSource::class,
        ];
    }

    /**
     * The «Torneos» section of the public profile (core ≥ 3.79).
     *
     * @return array<class-string<ProfileSectionInterface>>
     */
    public function registerProfileSections(): array
    {
        return [
            TournamentsProfileSection::class,
        ];
    }

    /**
     * The «Torneos jugados» counter of the public profile (core ≥ 3.79).
     *
     * @return array<class-string<ProfileStatInterface>>
     */
    public function registerProfileStats(): array
    {
        return [
            TournamentsPlayedProfileStat::class,
        ];
    }

    /**
     * Register policies provided by this module.
     *
     * @return array<class-string, class-string>
     */
    public function registerPolicies(): array
    {
        return [
            TournamentModel::class => TournamentPolicy::class,
            GameProfileModel::class => GameProfilePolicy::class,
        ];
    }

    /**
     * Register navigation items provided by this module.
     *
     * @return array<NavigationItemDTO>
     */
    public function registerNavigation(): array
    {
        return [
            new NavigationItemDTO(
                label: __('tournaments::messages.public.title'),
                route: 'tournaments.index',
                icon: 'heroicon-o-trophy',
                group: MenuLocation::Header->value,
                sort: 25, // Between Eventos (20) and Calendario (30)
                module: $this->moduleName(),
            ),
        ];
    }

    /**
     * Register public routes for menu item configuration.
     *
     * @return array<ModuleRouteDTO>
     */
    public function registerRoutes(): array
    {
        return [
            new ModuleRouteDTO(
                routeName: 'tournaments.index',
                label: __('tournaments::messages.public.title'),
                module: $this->moduleName(),
            ),
        ];
    }

    /**
     * @return array<PermissionDTO>
     */
    public function registerPermissions(): array
    {
        return [
            new PermissionDTO(
                name: 'tournaments.view_any',
                label: __('tournaments::messages.permissions.view_any'),
                group: __('tournaments::messages.navigation'),
                module: 'tournaments',
            ),
            new PermissionDTO(
                name: 'tournaments.view',
                label: __('tournaments::messages.permissions.view'),
                group: __('tournaments::messages.navigation'),
                module: 'tournaments',
            ),
            new PermissionDTO(
                name: 'tournaments.create',
                label: __('tournaments::messages.permissions.create'),
                group: __('tournaments::messages.navigation'),
                module: 'tournaments',
            ),
            new PermissionDTO(
                name: 'tournaments.update',
                label: __('tournaments::messages.permissions.update'),
                group: __('tournaments::messages.navigation'),
                module: 'tournaments',
            ),
            new PermissionDTO(
                name: 'tournaments.delete',
                label: __('tournaments::messages.permissions.delete'),
                group: __('tournaments::messages.navigation'),
                module: 'tournaments',
                roles: [],
            ),
            new PermissionDTO(
                name: 'tournaments.manage_config',
                label: __('tournaments::messages.permissions.manage_config'),
                group: __('tournaments::messages.navigation'),
                module: 'tournaments',
            ),
            new PermissionDTO(
                name: 'tournaments.manage_settings',
                label: __('tournaments::messages.permissions.manage_settings'),
                group: __('tournaments::messages.navigation'),
                module: 'tournaments',
            ),
            new PermissionDTO(
                name: 'tournaments.report_results',
                label: __('tournaments::messages.permissions.report_results'),
                group: __('tournaments::messages.navigation'),
                module: 'tournaments',
            ),
            new PermissionDTO(
                name: 'tournaments.manage_participants',
                label: __('tournaments::messages.permissions.manage_participants'),
                group: __('tournaments::messages.navigation'),
                module: 'tournaments',
            ),
        ];
    }

    /**
     * The settings are edited on the module's own page in the settings cluster, not on the generic one.
     *
     * @return array<Component>
     */
    public function getSettingsSchema(): array
    {
        return [];
    }

    /**
     * @return class-string<Page>
     */
    public function getSettingsPage(): string
    {
        return TournamentsSettings::class;
    }

    /**
     * @return array<class-string<Page>>
     */
    public function registerFilamentPages(): array
    {
        return [
            TournamentsSettings::class,
        ];
    }

    /**
     * Register slots provided by this module.
     *
     * @return array<SlotRegistrationDTO>
     */
    public function registerSlots(): array
    {
        return [
            new SlotRegistrationDTO(
                slot: 'event-detail-actions',
                component: 'components/EventTournamentSection.vue',
                module: $this->moduleName(),
                order: 20, // After game-tables (10)
                props: [],
                dataKeys: ['tournament', 'userRegistration', 'canRegister', 'guestConfirmation', 'tournamentPrivacyPolicyUrl'],
            ),
            new SlotRegistrationDTO(
                slot: 'profile-sections',
                component: 'components/profile/ProfileTournamentsSection.vue',
                module: $this->moduleName(),
                order: 20, // After game-tables (10, 15)
                props: [],
                dataKeys: ['profileTournaments'],
                profileTab: [
                    'tabId' => 'tournaments',
                    'icon' => 'trophy',
                    'labelKey' => 'tournaments.profile.tabLabel',
                    'badgeKey' => 'profileTournamentsTotal',
                ],
            ),
        ];
    }

    /**
     * Register page prefixes provided by this module.
     * Allows module Vue pages to be resolved by Inertia.
     *
     * @return array<PagePrefixDTO>
     */
    public function registerPagePrefixes(): array
    {
        return [
            new PagePrefixDTO(prefix: 'Tournaments', module: $this->moduleName(), usesCoreLayout: true),
        ];
    }
}
