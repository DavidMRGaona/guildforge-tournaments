<?php

declare(strict_types=1);

namespace Modules\Tournaments\Tests\Feature\Filament;

use App\Domain\Text\ParticipantInformation;
use App\Filament\Resources\EventResource\Pages\EditEvent;
use App\Infrastructure\Persistence\Eloquent\Models\EventModel;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Livewire\Features\SupportTesting\Testable;
use Livewire\Livewire;
use Mockery;
use Modules\Tournaments\Domain\Enums\TournamentStatus;
use Modules\Tournaments\Filament\RelationManagers\TournamentConfigRelationManager;
use Modules\Tournaments\Filament\Resources\TournamentResource;
use Modules\Tournaments\Filament\Resources\TournamentResource\Pages\EditTournament;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\TournamentModel;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\Support\Modules\ModuleTestCase;

/**
 * «Información para los inscritos» is edited in the panel at any time, also once the tournament is
 * published or under way, and each change is logged with who made it, never the text (tournaments#212).
 */
final class TournamentParticipantInformationPanelTest extends ModuleTestCase
{
    use InteractsWithModulePanel;

    protected ?string $moduleName = 'tournaments';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registerOnAdminPanel([TournamentResource::class]);
        $this->actingAsPanelAdmin();
    }

    /**
     * @return array<string, array{TournamentStatus}>
     */
    public static function statuses(): array
    {
        return [
            'draft' => [TournamentStatus::Draft],
            'registration open' => [TournamentStatus::RegistrationOpen],
            'in progress' => [TournamentStatus::InProgress],
            'finished' => [TournamentStatus::Finished],
        ];
    }

    #[DataProvider('statuses')]
    public function test_it_is_saved_whatever_the_state_of_the_tournament(TournamentStatus $status): void
    {
        $tournament = $this->tournament($status);

        Livewire::test(EditTournament::class, ['record' => $tournament->getRouteKey()])
            ->fillForm(['participant_information' => "Trae tu lista impresa.\nAula 3."])
            ->call('save')
            ->assertHasNoFormErrors();

        $this->assertSame("Trae tu lista impresa.\nAula 3.", $tournament->refresh()->participant_information);
    }

    public function test_the_maximum_counts_a_line_break_once(): void
    {
        $tournament = $this->tournament(TournamentStatus::RegistrationOpen);
        $text = str_repeat("ñ\r\n", intdiv(ParticipantInformation::MAX_LENGTH, 2));

        Livewire::test(EditTournament::class, ['record' => $tournament->getRouteKey()])
            ->fillForm(['participant_information' => $text])
            ->call('save')
            ->assertHasNoFormErrors();

        Livewire::test(EditTournament::class, ['record' => $tournament->getRouteKey()])
            ->fillForm(['participant_information' => str_repeat('a', ParticipantInformation::MAX_LENGTH + 1)])
            ->call('save')
            ->assertHasFormErrors(['participant_information']);
    }

    public function test_a_change_is_logged_with_who_made_it_and_never_the_text(): void
    {
        $tournament = $this->tournament(TournamentStatus::RegistrationOpen);
        $log = Log::spy();

        Livewire::test(EditTournament::class, ['record' => $tournament->getRouteKey()])
            ->fillForm(['participant_information' => 'Clave del wifi: secreta'])
            ->call('save')
            ->assertHasNoFormErrors();

        $log->shouldHaveReceived('info')
            ->once()
            ->with('Tournament participant information changed.', ['tournament_id' => $tournament->id, 'actor_id' => auth()->id()]);
    }

    public function test_saving_without_changing_it_logs_nothing(): void
    {
        $tournament = $this->tournament(TournamentStatus::RegistrationOpen);
        $tournament->update(['participant_information' => 'Aula 3.']);
        $log = Log::spy();

        Livewire::test(EditTournament::class, ['record' => $tournament->getRouteKey()])
            ->fillForm(['name' => 'Otro nombre'])
            ->call('save')
            ->assertHasNoFormErrors();

        $log->shouldNotHaveReceived('info', ['Tournament participant information changed.', Mockery::any()]);
    }

    public function test_a_tournament_created_with_it_logs_once_and_a_later_save_without_it_nothing(): void
    {
        $log = Log::spy();

        $tournament = $this->tournament(TournamentStatus::Draft, 'Aula 3.');
        $tournament->update(['name' => 'Otro nombre']);

        $log->shouldHaveReceived('info')
            ->once()
            ->with('Tournament participant information changed.', ['tournament_id' => $tournament->id, 'actor_id' => auth()->id()]);
    }

    public function test_the_event_s_tournament_tab_shows_and_saves_it_once_published_and_logs_the_change(): void
    {
        $tournament = $this->tournament(TournamentStatus::InProgress, 'Aula 3.');
        $log = Log::spy();

        $this->eventTab($tournament)
            ->assertSet('configData.participant_information', 'Aula 3.')
            ->set('configData.participant_information', "Aula 4.\r\nLlama al timbre.")
            ->call('save')
            ->assertHasNoErrors();

        $this->assertSame("Aula 4.\r\nLlama al timbre.", $tournament->refresh()->participant_information);
        $log->shouldHaveReceived('info')
            ->once()
            ->with('Tournament participant information changed.', ['tournament_id' => $tournament->id, 'actor_id' => auth()->id()]);
    }

    public function test_the_event_s_tournament_tab_refuses_a_text_too_long(): void
    {
        $tournament = $this->tournament(TournamentStatus::RegistrationOpen);

        $this->eventTab($tournament)
            ->set('configData.participant_information', str_repeat('a', ParticipantInformation::MAX_LENGTH + 1))
            ->call('save')
            ->assertHasErrors(['configData.participant_information']);

        $this->assertNull($tournament->refresh()->participant_information);
    }

    public function test_creating_a_tournament_with_only_blanks_logs_nothing(): void
    {
        $log = Log::spy();

        $this->tournament(TournamentStatus::Draft, " \n\u{00A0}\u{200B}");

        $log->shouldNotHaveReceived('info', ['Tournament participant information changed.', Mockery::any()]);
    }

    /**
     * @return Testable<TournamentConfigRelationManager>
     */
    private function eventTab(TournamentModel $tournament): Testable
    {
        $event = EventModel::query()->findOrFail($tournament->event_id);

        return Livewire::test(TournamentConfigRelationManager::class, ['ownerRecord' => $event, 'pageClass' => EditEvent::class]);
    }

    private function tournament(TournamentStatus $status, ?string $participantInformation = null): TournamentModel
    {
        return TournamentModel::create([
            'id' => (string) Str::uuid(),
            'event_id' => EventModel::factory()->create(['is_published' => true])->id,
            'name' => 'Torneo de ejemplo',
            'slug' => 'torneo-de-ejemplo-'.Str::lower(Str::random(6)),
            'status' => $status->value,
            'result_reporting' => 'admin_only',
            'notification_email' => 'organizacion@example.com',
            'participant_information' => $participantInformation,
        ]);
    }
}
