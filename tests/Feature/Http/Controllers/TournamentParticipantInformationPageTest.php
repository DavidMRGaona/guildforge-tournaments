<?php

declare(strict_types=1);

namespace Modules\Tournaments\Tests\Feature\Http\Controllers;

use App\Infrastructure\Persistence\Eloquent\Models\EventModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Support\Str;
use Inertia\Testing\AssertableInertia as Assert;
use Modules\Tournaments\Domain\Enums\ParticipantStatus;
use Modules\Tournaments\Domain\Enums\TournamentStatus;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\ParticipantModel;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\TournamentModel;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Modules\ModuleTestCase;

/**
 * «Información para los inscritos» on the tournament's page (tournaments#212): only people
 * registered for it and its organizers get the lines; everybody else an empty list, never the text.
 */
final class TournamentParticipantInformationPageTest extends ModuleTestCase
{
    protected ?string $moduleName = 'tournaments';

    protected bool $autoEnableModule = true;

    private const string TEXT = "Trae tu lista impresa.\nMás detalles en https://example.com/bases";

    /**
     * @return array<string, array{ParticipantStatus}>
     */
    public static function activeRegistrations(): array
    {
        return [
            'registered' => [ParticipantStatus::Registered],
            'confirmed' => [ParticipantStatus::Confirmed],
            'checked in' => [ParticipantStatus::CheckedIn],
        ];
    }

    #[DataProvider('activeRegistrations')]
    public function test_a_registered_person_sees_the_lines(ParticipantStatus $status): void
    {
        $tournament = $this->tournament();
        $user = UserModel::factory()->create();
        $this->register($tournament, $user, $status);

        $this->actingAs($user)->get(route('tournaments.show', $tournament->slug))
            ->assertOk()
            ->assertInertia(fn (Assert $page) => $page
                ->where('participantInformation', [
                    [['text' => 'Trae tu lista impresa.', 'href' => null]],
                    [['text' => 'Más detalles en ', 'href' => null], ['text' => 'https://example.com/bases', 'href' => 'https://example.com/bases']],
                ]));
    }

    public function test_an_organizer_sees_the_lines(): void
    {
        $tournament = $this->tournament();
        $organizer = UserModel::factory()->create();
        $tournament->organizers()->attach($organizer->id);

        $this->actingAs($organizer)->get(route('tournaments.show', $tournament->slug))
            ->assertInertia(fn (Assert $page) => $page->where('participantInformation.0.0.text', 'Trae tu lista impresa.'));
    }

    /**
     * @return array<string, array{ParticipantStatus}>
     */
    public static function endedRegistrations(): array
    {
        return [
            'withdrawn' => [ParticipantStatus::Withdrawn],
            'disqualified' => [ParticipantStatus::Disqualified],
            'expired' => [ParticipantStatus::Expired],
        ];
    }

    #[DataProvider('endedRegistrations')]
    public function test_a_registration_no_longer_active_sees_nothing(ParticipantStatus $status): void
    {
        $tournament = $this->tournament();
        $user = UserModel::factory()->create();
        $this->register($tournament, $user, $status);

        $this->actingAs($user)->get(route('tournaments.show', $tournament->slug))
            ->assertInertia(fn (Assert $page) => $page->where('participantInformation', []));
    }

    public function test_another_member_sees_nothing(): void
    {
        $tournament = $this->tournament();
        $this->register($tournament, UserModel::factory()->create(), ParticipantStatus::Confirmed);

        $this->actingAs(UserModel::factory()->create())->get(route('tournaments.show', $tournament->slug))
            ->assertInertia(fn (Assert $page) => $page->where('participantInformation', []));
    }

    public function test_a_visitor_sees_nothing_and_the_text_is_nowhere_in_the_page(): void
    {
        $tournament = $this->tournament();

        $response = $this->get(route('tournaments.show', $tournament->slug));

        $response->assertOk()->assertInertia(fn (Assert $page) => $page->where('participantInformation', []));
        $this->assertStringNotContainsString('Trae tu lista impresa', (string) $response->getContent());
    }

    public function test_the_text_never_travels_with_the_tournament(): void
    {
        $tournament = $this->tournament();
        $user = UserModel::factory()->create();
        $this->register($tournament, $user, ParticipantStatus::Confirmed);

        $this->actingAs($user)->get(route('tournaments.show', $tournament->slug))
            ->assertInertia(fn (Assert $page) => $page->missing('tournament.participant_information')->missing('tournament.participantInformation'));
    }

    public function test_no_text_gives_no_lines(): void
    {
        $tournament = $this->tournament(" \n\u{00A0} ");
        $user = UserModel::factory()->create();
        $this->register($tournament, $user, ParticipantStatus::Confirmed);

        $this->actingAs($user)->get(route('tournaments.show', $tournament->slug))
            ->assertInertia(fn (Assert $page) => $page->where('participantInformation', []));
    }

    private function register(TournamentModel $tournament, UserModel $user, ParticipantStatus $status): void
    {
        ParticipantModel::create([
            'id' => (string) Str::uuid(),
            'tournament_id' => $tournament->id,
            'user_id' => $user->id,
            'status' => $status->value,
            'registered_at' => now(),
        ]);
    }

    private function tournament(?string $text = self::TEXT): TournamentModel
    {
        return TournamentModel::create([
            'id' => (string) Str::uuid(),
            'event_id' => EventModel::factory()->published()->create(['start_date' => now()->addWeek()])->id,
            'name' => 'Torneo de ejemplo',
            'slug' => 'torneo-'.Str::lower(Str::random(10)),
            'status' => TournamentStatus::RegistrationOpen->value,
            'result_reporting' => 'admin_only',
            'notification_email' => 'organizacion@example.com',
            'participant_information' => $text,
        ]);
    }
}
