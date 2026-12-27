<?php

declare(strict_types=1);

namespace Modules\Tournaments\Tests\Feature\Http\Controllers;

use App\Infrastructure\Persistence\Eloquent\Models\EventModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Mail\Transport\ArrayTransport;
use Illuminate\Support\Facades\Mail;
use Illuminate\Testing\TestResponse;
use Inertia\Testing\AssertableInertia as Assert;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\MatchModel;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\ParticipantModel;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\RoundModel;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\StandingModel;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\TournamentModel;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Mailer\SentMessage;
use Symfony\Component\Mime\Email;
use Tests\Support\Modules\ModuleTestCase;

/**
 * Other people read the public name of a participant, never the name or the id of the account (#228).
 */
final class PublicNamesTest extends ModuleTestCase
{
    private const string NAMELESS = 'Participante sin nombre público';

    protected ?string $moduleName = 'tournaments';

    protected bool $autoEnableModule = true;

    private TournamentModel $tournament;

    private MatchModel $match;

    private UserModel $one;

    private UserModel $two;

    protected function setUp(): void
    {
        parent::setUp();
        app()->setLocale('es');

        $this->tournament = TournamentModel::create([
            'event_id' => EventModel::factory()->published()->create(['start_date' => now()->subHours(2)])->id,
            'name' => 'Torneo de ejemplo',
            'slug' => 'torneo-de-ejemplo',
            'status' => 'in_progress',
            'started_at' => now()->subHour(),
            'show_participants' => true,
            'result_reporting' => 'players_with_confirmation',
            'notification_email' => 'organizacion@example.com',
        ]);
        $this->one = UserModel::factory()->create(['name' => 'Cuenta Primera', 'display_name' => 'Ana']);
        $this->two = UserModel::factory()->create(['name' => 'Cuenta Segunda', 'display_name' => null]);
        $first = $this->participant($this->one);
        $second = $this->participant($this->two);
        $round = RoundModel::create([
            'tournament_id' => $this->tournament->id,
            'round_number' => 1,
            'status' => 'in_progress',
            'started_at' => now()->subMinutes(30),
        ]);
        $this->match = MatchModel::create([
            'round_id' => $round->id,
            'player_1_id' => $first->id,
            'player_2_id' => $second->id,
            'table_number' => 1,
            'result' => 'not_played',
        ]);

        foreach ([$first, $second] as $index => $participant) {
            StandingModel::create([
                'tournament_id' => $this->tournament->id,
                'participant_id' => $participant->id,
                'rank' => $index + 1,
                'matches_played' => 0,
                'wins' => 0,
                'draws' => 0,
                'losses' => 0,
                'byes' => 0,
                'points' => 0,
            ]);
        }
    }

    public function test_the_list_of_participants_shows_public_names(): void
    {
        $this->tournament->update(['status' => 'registration_open', 'started_at' => null]);

        $response = $this->get(route('tournaments.show', $this->tournament->slug))->assertOk();

        /** @var list<array<string, mixed>> $participants */
        $participants = $response->viewData('page')['props']['participants'];
        $this->assertEqualsCanonicalizing(['Ana', self::NAMELESS], array_column($participants, 'display_name'));
        $this->assertNamesNoAccount($response);
    }

    #[DataProvider('pagesWithStandings')]
    public function test_the_standings_show_public_names(string $route): void
    {
        $response = $this->get(route($route, $this->tournament->slug))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('standings.0.participant_name', 'Ana')
                ->where('standings.1.participant_name', self::NAMELESS));

        $this->assertNamesNoAccount($response);
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function pagesWithStandings(): iterable
    {
        yield 'the tournament' => ['tournaments.show'];
        yield 'the standings' => ['tournaments.standings'];
    }

    public function test_the_rounds_show_public_names_and_not_who_recorded_a_result(): void
    {
        $this->match->update([
            'result' => 'player_one_win',
            'reported_by_id' => $this->one->id,
            'reported_at' => now(),
            'confirmed_by_id' => $this->two->id,
            'confirmed_at' => now(),
        ]);

        $response = $this->get(route('tournaments.rounds', $this->tournament->slug))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('rounds.0.matches.0.player_1_name', 'Ana')
                ->where('rounds.0.matches.0.player_2_name', self::NAMELESS)
                ->where('rounds.0.matches.0.is_confirmed', true));

        $this->assertNamesNoAccount($response);
    }

    public function test_a_player_sees_the_public_name_of_the_rival(): void
    {
        $this->two->update(['display_name' => 'Luis']);
        $this->actingAs($this->two)
            ->postJson("/torneos/partidas/{$this->match->id}/resultado", ['result' => 'player_two_win'])
            ->assertOk();

        $this->actingAs($this->one)
            ->get(route('tournaments.show', $this->tournament->slug))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('myMatch.opponent_name', 'Luis')
                ->where('myMatch.report.reported_by_name', 'Luis')
                ->missing('myMatch.report.reported_by_id'))
            ->assertDontSee('Cuenta Segunda')
            ->assertDontSee($this->two->id);

        $this->actingAs($this->two)
            ->get(route('tournaments.my-tournaments'))
            ->assertOk()
            ->assertSee('Ana')
            ->assertDontSee('Cuenta Primera');
    }

    public function test_the_mails_name_everybody_in_public(): void
    {
        // Who has no public name cannot report nor dispute: the core asks for one first
        $this->two->update(['display_name' => 'Luis']);
        $this->actingAs($this->one)
            ->postJson("/torneos/partidas/{$this->match->id}/resultado", ['result' => 'player_one_win'])
            ->assertOk();

        $toRival = $this->mailsTo($this->two->email);
        // Greeted by their own name
        $this->assertStringContainsString('Cuenta Segunda', $toRival);
        $this->assertStringContainsString('Ana', $toRival);
        $this->assertStringNotContainsString('Cuenta Primera', $toRival);

        $report = $this->actingAs($this->two)
            ->get(route('tournaments.show', $this->tournament->slug))
            ->viewData('page')['props']['myMatch']['report'];
        $this->postJson("/torneos/partidas/{$this->match->id}/discutir", ['report' => $report['fingerprint'], 'reason' => 'Empatamos'])
            ->assertOk();

        $toReporter = $this->mailsTo($this->one->email);
        $this->assertStringContainsString('Luis', $toReporter);
        $this->assertStringNotContainsString('Cuenta Segunda', $toReporter);
        // The address is written by hand and may be anybody's (tournaments#259)
        $toAddress = $this->mailsTo('organizacion@example.com');
        $this->assertStringContainsString('Luis', $toAddress);
        $this->assertStringNotContainsString('Cuenta', $toAddress);
    }

    /**
     * @param  TestResponse<Response>  $response
     */
    private function assertNamesNoAccount(TestResponse $response): void
    {
        foreach ([$this->one, $this->two] as $account) {
            $response->assertDontSee($account->name)->assertDontSee($account->id);
        }
    }

    /**
     * Subject and text of every mail sent to an address.
     */
    private function mailsTo(string $address): string
    {
        $transport = Mail::mailer('array')->getSymfonyTransport();
        $this->assertInstanceOf(ArrayTransport::class, $transport);
        $texts = '';

        /** @var SentMessage $message */
        foreach ($transport->messages()->all() as $message) {
            $email = $message->getOriginalMessage();
            $this->assertInstanceOf(Email::class, $email);

            if ($email->getTo()[0]->getAddress() === $address) {
                $texts .= $email->getSubject().$email->getHtmlBody().$email->getTextBody();
            }
        }

        return $texts;
    }

    private function participant(UserModel $user): ParticipantModel
    {
        return ParticipantModel::create([
            'tournament_id' => $this->tournament->id,
            'user_id' => $user->id,
            'status' => 'confirmed',
            'registered_at' => now()->subDay(),
        ]);
    }
}
