<?php

declare(strict_types=1);

namespace Modules\Tournaments\Tests\Feature\Filament;

use App\Infrastructure\Persistence\Eloquent\Models\EventModel;
use Filament\GlobalSearch\GlobalSearchResult;
use Illuminate\Contracts\Support\Htmlable;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use Modules\Tournaments\Domain\Enums\TournamentStatus;
use Modules\Tournaments\Filament\Resources\GameProfileResource;
use Modules\Tournaments\Filament\Resources\TournamentResource;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\GameProfileModel;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\TournamentModel;
use Tests\Support\Authorization\CreatesUsersWithPermissions;
use Tests\Support\Filament\AdminPanel;
use Tests\Support\Filament\AssertsGlobalSearchConvention;
use Tests\Support\Modules\InteractsWithModulePanel;
use Tests\Support\Modules\ModuleTestCase;

/**
 * The panel search (Cmd/Ctrl+K) finds tournaments by name, telling them apart by event and
 * status, and game profiles by name (tournaments#209).
 */
final class PanelSearchTest extends ModuleTestCase
{
    use AssertsGlobalSearchConvention;
    use CreatesUsersWithPermissions;
    use InteractsWithModulePanel;

    protected ?string $moduleName = 'tournaments';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->registerOnAdminPanel([GameProfileResource::class, TournamentResource::class]);
        $this->actingAsPanelAdmin();
    }

    public function test_every_resource_says_how_the_panel_search_finds_it(): void
    {
        $this->assertPanelResourcesDeclareGlobalSearch('Modules\\Tournaments\\');
    }

    public function test_a_tournament_is_found_by_its_name_with_its_event_and_status(): void
    {
        $event = EventModel::factory()->create(['title' => 'Jornadas de otoño']);
        $this->tournament('Gran torneo de Warhammer', $event, TournamentStatus::RegistrationOpen);

        $result = $this->only($this->search('Warhammer'), TournamentResource::class);

        $this->assertSame('Gran torneo de Warhammer', $this->title($result));
        $this->assertSame([
            __('tournaments::messages.resource.fields.event') => 'Jornadas de otoño',
            __('tournaments::messages.fields.status') => TournamentStatus::RegistrationOpen->label(),
        ], $result->details);
    }

    public function test_a_game_profile_is_found_by_its_name(): void
    {
        GameProfileModel::query()->create([
            'id' => (string) Str::uuid(),
            'name' => 'Perfil de pruebas único',
            'stat_definitions' => [],
            'scoring_rules' => [],
            'tiebreaker_config' => [],
            'pairing_config' => [],
            'is_system' => false,
        ]);

        $result = $this->only($this->search('pruebas único'), GameProfileResource::class);

        $this->assertSame('Perfil de pruebas único', $this->title($result));
    }

    public function test_whoever_may_only_view_tournaments_goes_to_the_list_searched_by_its_name(): void
    {
        $this->actingAs($this->editorWithPermissions(['tournaments:tournaments.view_any']));
        $this->tournament('Gran torneo de Warhammer');

        $result = $this->only($this->search('Warhammer'), TournamentResource::class);

        $this->assertSame(
            TournamentResource::getUrl('index', ['search' => 'Gran torneo de Warhammer']),
            $result->url,
        );
    }

    public function test_nobody_without_the_tournaments_permissions_finds_them(): void
    {
        $this->actingAs($this->editorWithPermissions(['events.view_any']));
        $this->tournament('Gran torneo de Warhammer');

        $this->assertSame([], $this->group($this->search('Warhammer'), TournamentResource::class));
    }

    private function tournament(string $name, ?EventModel $event = null, TournamentStatus $status = TournamentStatus::Draft): TournamentModel
    {
        return TournamentModel::create([
            'id' => (string) Str::uuid(),
            'event_id' => ($event ?? EventModel::factory()->create())->id,
            'name' => $name,
            'slug' => Str::slug($name).'-'.Str::random(4),
            'status' => $status->value,
            'result_reporting' => 'admin_only',
        ])->refresh();
    }

    /**
     * @return array<string, list<GlobalSearchResult>>
     */
    private function search(string $query): array
    {
        $provider = AdminPanel::get()->getGlobalSearchProvider();
        $this->assertNotNull($provider);
        $results = $provider->getResults($query);
        $this->assertNotNull($results);

        $groups = [];

        foreach ($results->getCategories() as $group => $groupResults) {
            $groups[(string) $group] = array_values(array_filter(
                $groupResults instanceof Collection ? $groupResults->all() : (array) $groupResults,
                static fn (mixed $result): bool => $result instanceof GlobalSearchResult,
            ));
        }

        return $groups;
    }

    /**
     * @param  array<string, list<GlobalSearchResult>>  $results
     * @param  class-string<TournamentResource|GameProfileResource>  $resource
     * @return list<GlobalSearchResult>
     */
    private function group(array $results, string $resource): array
    {
        return $results[mb_ucfirst($resource::getPluralModelLabel())] ?? [];
    }

    /**
     * @param  array<string, list<GlobalSearchResult>>  $results
     * @param  class-string<TournamentResource|GameProfileResource>  $resource
     */
    private function only(array $results, string $resource): GlobalSearchResult
    {
        $group = $this->group($results, $resource);
        $this->assertCount(1, $group);

        return $group[0];
    }

    private function title(GlobalSearchResult $result): string
    {
        return $result->title instanceof Htmlable ? $result->title->toHtml() : $result->title;
    }
}
