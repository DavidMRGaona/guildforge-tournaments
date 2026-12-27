<?php

declare(strict_types=1);

namespace Modules\Tournaments\Tests\Feature\Privacy;

use App\Domain\PeriodActivities\ValueObjects\ActivityPeriod;
use App\Infrastructure\Persistence\Eloquent\Models\EventModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use DateTimeImmutable;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Modules\Tournaments\Application\DTOs\RegisterParticipantDTO;
use Modules\Tournaments\Application\DTOs\ReportMatchResultDTO;
use Modules\Tournaments\Application\Services\MatchReportingServiceInterface;
use Modules\Tournaments\Application\Services\ParticipantManagementServiceInterface;
use Modules\Tournaments\Domain\Enums\MatchResult;
use Modules\Tournaments\Domain\Enums\TournamentStatus;
use Modules\Tournaments\Domain\Repositories\MatchReportRepositoryInterface;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\MatchModel;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\TournamentModel;
use Modules\Tournaments\Tests\Support\BuildsPersonalData;
use Modules\Tournaments\Tests\Support\GrantsPermissions;
use Modules\Tournaments\TournamentsServiceProvider;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mime\Email;
use Tests\Support\Modules\ModuleTestCase;

/**
 * The account name (`users.name`), usually the person's own full name, never leaves the team
 * (tournaments#259). Nobody who plays here has a public name, and the whole of each answer is read, not
 * only what the page draws.
 */
final class AccountNameNeverShownTest extends ModuleTestCase
{
    use BuildsPersonalData;
    use GrantsPermissions;

    private const string UNNAMED = 'Participante sin nombre público';

    /** Written by hand in the tournament: it may be anybody's */
    private const string ADDRESS = 'mailbox@example.com';

    protected ?string $moduleName = 'tournaments';

    protected bool $autoEnableModule = true;

    private UserModel $one;

    private UserModel $two;

    protected function setUp(): void
    {
        parent::setUp();

        app()->setLocale('es');
        $this->one = UserModel::factory()->create(['name' => 'Primerareal Secretísima', 'display_name' => null, 'email' => 'one@example.com']);
        $this->two = UserModel::factory()->create(['name' => 'Segundoreal Secretísima', 'display_name' => " \u{A0}", 'email' => 'two@example.com']);
    }

    public function test_the_mails_to_the_address_about_registrations_name_nobody(): void
    {
        $tournament = $this->openTournament();
        $service = $this->app->make(ParticipantManagementServiceInterface::class);

        $registration = $service->register(new RegisterParticipantDTO(tournamentId: $tournament->id, userId: (string) $this->one->id));
        $service->withdraw($registration->id);

        $this->assertTheAddressReadsNoAccountName(2);
    }

    /** An account that is gone is no longer found as the others are, and its withdrawal carries its name */
    public function test_the_mail_to_the_address_about_an_account_that_left_names_nobody(): void
    {
        $tournament = $this->openTournament();
        $this->enroll($tournament, $this->one);

        $this->one->delete();

        $this->assertTheAddressReadsNoAccountName(1);
    }

    public function test_the_mail_to_the_address_about_a_disputed_result_names_nobody(): void
    {
        $this->disputedMatch();

        // The reporter hears of it too, and reads nobody's account name but their own
        $this->assertStringNotContainsString('Segundoreal', $this->mailsTo('one@example.com'));
        $this->assertStringNotContainsString('Primerareal', $this->mailsTo('two@example.com'));
        $this->assertTheAddressReadsNoAccountName(1);
    }

    /** Whoever signed up without an account goes on being read by the name they gave */
    public function test_the_address_still_reads_the_name_a_guest_gave(): void
    {
        $guest = $this->guest($this->openTournament(), 'Eva Invitada', 'eva@example.com');

        $this->app->make(ParticipantManagementServiceInterface::class)->withdraw($guest->id);

        $this->assertStringContainsString('Eva Invitada', $this->mailsTo(self::ADDRESS));
    }

    /** Whoever manages tournaments is the team, and goes on reading who it is */
    public function test_the_bell_of_the_team_still_says_who_it_is(): void
    {
        $manager = $this->userWith('tournaments:tournaments.manage_participants');

        $this->app->make(ParticipantManagementServiceInterface::class)
            ->register(new RegisterParticipantDTO(tournamentId: $this->openTournament()->id, userId: (string) $this->one->id));

        $this->assertStringContainsString('Primerareal Secretísima', DB::table('site_notifications')->where('user_id', $manager->id)->pluck('title')->implode(' '));
    }

    public function test_no_page_carries_an_account_name(): void
    {
        $open = $this->openTournament();
        $event = $open->event;
        $this->assertNotNull($event);
        $this->enroll($open, $this->one);
        $match = $this->disputedMatch();
        $played = $match->round->tournament;
        $this->recalculateStandings($played);
        $viewer = UserModel::factory()->create(['name' => 'Ana Cuenta', 'display_name' => 'Ana']);

        $urls = ['/torneos', '/calendario', "/eventos/{$event->slug}"];
        foreach ([$open, $played] as $tournament) {
            $urls[] = "/torneos/{$tournament->slug}";
            $urls[] = "/torneos/{$tournament->slug}/clasificacion";
            $urls[] = "/torneos/{$tournament->slug}/rondas";
        }

        foreach ([null, $viewer] as $who) {
            foreach ($urls as $url) {
                $response = $who instanceof UserModel ? $this->actingAs($who)->get($url) : $this->get($url);
                $response->assertOk();
                $this->assertNamesNobody((string) $response->getContent(), $url);
            }
        }

        // The rival, whose own registration and match are on their pages
        $this->two->forceFill(['display_name' => 'Luis'])->save();
        foreach (["/torneos/{$played->slug}", '/torneos/mis-torneos', '/perfil'] as $url) {
            $response = $this->actingAs($this->two)->get($url);
            $response->assertOk();
            $this->assertStringNotContainsString('Primerareal', (string) $response->getContent(), $url);
        }
    }

    public function test_nothing_handed_to_the_core_or_other_modules_carries_an_account_name(): void
    {
        $finished = $this->finishedTournament();
        $this->player($finished, 1, user: $this->one);
        $this->player($finished, 2, user: $this->two);
        $this->organize($finished, $this->one);
        $provider = $this->app->getProvider(TournamentsServiceProvider::class);
        $this->assertInstanceOf(TournamentsServiceProvider::class, $provider);
        $viewer = (string) $this->two->id;
        $from = new DateTimeImmutable('-1 year');
        $to = new DateTimeImmutable('+1 year');
        $read = [];

        foreach ($provider->registerSearchSources() as $source) {
            $read[] = iterator_to_array($this->app->make($source)->documents(), false);
        }

        foreach ($provider->registerActivitySources() as $source) {
            $read[] = $this->app->make($source)->facts($finished->id);
            $read[] = $this->app->make($source)->describe([$finished->id], null);
        }

        foreach ($provider->registerPeriodActivitySources() as $source) {
            // An answer hides the accounts when it is dumped, so its texts are read one by one
            foreach ($this->app->make($source)->activities(new ActivityPeriod($from, $to)) as $activity) {
                $read[] = [$activity->title, $activity->place, $activity->campaign, $activity->gameSystem];
            }
        }

        foreach ($provider->registerSurveySubjectSources() as $source) {
            $read[] = $this->app->make($source)->find($finished->id);
            $read[] = $this->app->make($source)->audience($finished->id);
        }

        foreach ($provider->registerEventParticipantSources() as $source) {
            $read[] = $this->app->make($source)->participantsOf($finished->event_id);
        }

        foreach ($provider->registerLinkableRecordSources() as $source) {
            $read[] = $this->app->make($source)->find($finished->id, $viewer);
        }

        foreach ($provider->registerCalendarAttendanceSources() as $source) {
            $read[] = $this->app->make($source)->attendedEntries($viewer, $from, $to);
        }

        foreach ($provider->registerProfileSections() as $section) {
            $read[] = $this->app->make($section)->props($this->ownerDto($this->one), $this->two);
        }

        $this->assertCount(10, array_filter($read));
        $this->assertNamesNobody(print_r($read, true));
    }

    private function openTournament(): TournamentModel
    {
        return $this->tournament(
            TournamentStatus::RegistrationOpen,
            ['notification_email' => self::ADDRESS, 'show_participants' => true, 'allow_guests' => true],
            EventModel::factory()->published()->create(['start_date' => now()->addWeek(), 'end_date' => now()->addWeek()->addHours(4)]),
        );
    }

    private function disputedMatch(): MatchModel
    {
        $tournament = $this->tournament(TournamentStatus::InProgress, [
            'notification_email' => self::ADDRESS, 'show_participants' => true, 'result_reporting' => 'players_with_confirmation',
        ]);
        $first = $this->enroll($tournament, $this->one);
        $this->playMatch($tournament, $first, $this->enroll($tournament, $this->two));
        $match = $this->matchOf($first);
        $match->round->update(['status' => 'in_progress']);
        $match->update(['result' => MatchResult::NotPlayed->value]);

        $reporting = $this->app->make(MatchReportingServiceInterface::class);
        $reporting->report(new ReportMatchResultDTO($match->id, MatchResult::PlayerOneWin, (string) $this->one->id));
        $seen = (string) $this->app->make(MatchReportRepositoryInterface::class)->find($match->id)?->fingerprint();
        $reporting->dispute($match->id, (string) $this->two->id, 'Empatamos', $seen);

        return $match->refresh();
    }

    private function assertTheAddressReadsNoAccountName(int $mails): void
    {
        $text = $this->mailsTo(self::ADDRESS, $mails);

        $this->assertStringContainsString(self::UNNAMED, $text);
        $this->assertNamesNobody($text);
    }

    /**
     * Subject and both parts of the mails sent to an address.
     */
    private function mailsTo(string $address, ?int $expected = null): string
    {
        $transport = Mail::mailer('array')->getSymfonyTransport();
        $this->assertInstanceOf(ArrayTransport::class, $transport);
        $texts = [];

        /** @var SentMessage $message */
        foreach ($transport->messages()->all() as $message) {
            $email = $message->getOriginalMessage();
            $this->assertInstanceOf(Email::class, $email);

            if ($email->getTo()[0]->getAddress() === $address) {
                $texts[] = $email->getSubject().$email->getHtmlBody().$email->getTextBody();
            }
        }

        if ($expected !== null) {
            $this->assertCount($expected, $texts);
        }

        return implode("\n", $texts);
    }

    private function assertNamesNobody(string $content, string $where = ''): void
    {
        foreach (['Primerareal', 'Segundoreal', 'Secretísima', 'Secret\u00edsima', 'Secret&iacute;sima'] as $piece) {
            $this->assertStringNotContainsString($piece, $content, $where);
        }
    }
}
