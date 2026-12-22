<?php

declare(strict_types=1);

namespace Modules\Tournaments\Tests\Feature\PersonalData;

use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Support\Facades\DB;
use Modules\Tournaments\Domain\Enums\MatchHistoryAction;
use Modules\Tournaments\Domain\Enums\MatchResult;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\MatchModel;
use Modules\Tournaments\Infrastructure\PersonalData\ResultsPersonalDataSource;
use Modules\Tournaments\Tests\Support\BuildsPersonalData;
use Tests\Support\PersonalData\PersonalDataPerson;
use Tests\Support\PersonalData\PersonalDataSourceTestCase;

final class ResultsPersonalDataSourceTest extends PersonalDataSourceTestCase
{
    use BuildsPersonalData;

    protected ?string $moduleName = 'tournaments';

    protected function personalDataSource(): PersonalDataSourceInterface
    {
        return $this->app->make(ResultsPersonalDataSource::class);
    }

    protected function seedPersonalData(PersonalDataSubject $subject, PersonalDataPerson $person): void
    {
        $userId = (string) $subject->userId();
        $tournament = $this->finishedTournament();
        $mine = $this->enroll($tournament, UserModel::query()->findOrFail($userId));
        $opponent = $this->player($tournament, 1, 3.0);
        $this->playMatch($tournament, $mine, $opponent);
        $match = $this->matchOf($mine);
        $match->update(['reported_by_id' => $userId, 'reported_at' => now()->subDay()]);
        $this->historyEntry($match, $userId, "Lo pide {$person->name()}, {$person->normalisedEmail()}");
        $this->disputedReport($match, (string) $opponent->user_id, $userId, "Soy {$person->firstName} y no es así");
    }

    protected function personalDataTables(): array
    {
        return ['tournaments_match_history', 'tournaments_match_reports', 'tournaments_matches'];
    }

    public function test_the_export_holds_what_the_person_reported_disputed_and_changed(): void
    {
        $user = UserModel::factory()->create();
        $opponentUser = UserModel::factory()->create(['name' => 'Rival Secreto']);
        $tournament = $this->finishedTournament(['name' => 'Copa de otoño']);
        $mine = $this->enroll($tournament, $user);
        $opponent = $this->enroll($tournament, $opponentUser);
        $this->playMatch($tournament, $opponent, $mine);
        $match = $this->matchOf($mine);
        $match->update(['reported_by_id' => $user->id, 'reported_at' => now()->subDay(), 'confirmed_by_id' => $opponentUser->id, 'confirmed_at' => now()]);
        $this->historyEntry($match, (string) $user->id, 'Me equivoqué al apuntarlo');
        $this->historyEntry($match, (string) $opponentUser->id, 'Texto del rival', MatchHistoryAction::Confirmed);
        $this->disputedReport($match, (string) $opponentUser->id, (string) $user->id, 'No fue así');

        $export = $this->personalDataSource()->exportFor(PersonalDataSubject::forAccount((string) $user->id));

        $this->assertCount(1, $export->data['reported']);
        $this->assertSame('loss', $export->data['reported'][0]['outcome']);
        $this->assertSame([], $export->data['confirmed']);
        $this->assertCount(1, $export->data['disputes']);
        $this->assertSame('No fue así', $export->data['disputes'][0]['reason']);
        $this->assertCount(1, $export->data['changes']);
        $this->assertSame('Me equivoqué al apuntarlo', $export->data['changes'][0]['reason']);
        $this->assertSame('Copa de otoño', $export->data['changes'][0]['tournament']);
        $this->assertCount(3, $export->records);

        $everything = json_encode([$export->data, $export->records], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('rival', mb_strtolower($everything));
        $this->assertStringNotContainsString((string) $opponentUser->id, $everything);
    }

    public function test_the_export_holds_the_figures_of_the_person_and_never_the_opponents(): void
    {
        $user = UserModel::factory()->create();
        $tournament = $this->finishedTournament(['stat_definitions' => [['key' => 'kills', 'name' => 'Bajas', 'type' => 'integer']]]);
        $mine = $this->enroll($tournament, $user);
        $this->playMatch($tournament, $this->player($tournament, 1), $mine);
        $match = MatchModel::query()->where('player_2_id', $mine->id)->sole();
        $this->disputedReport($match, (string) $user->id, null, null)->update(['player_1_stats' => ['kills' => 91], 'player_2_stats' => ['kills' => 37]]);
        $this->historyEntry($match, (string) $user->id, null)->update([
            'previous_player_1_score' => 20, 'previous_player_2_score' => 5, 'new_player_1_score' => 14, 'new_player_2_score' => 8,
        ]);

        $export = $this->personalDataSource()->exportFor(PersonalDataSubject::forAccount((string) $user->id));

        $this->assertSame(['kills' => 37], $export->data['reported'][0]['own_stats']);
        $this->assertSame('Bajas: 37', $export->records[0]->fields['Tus estadísticas']);
        $this->assertSame('5-20', $export->data['changes'][0]['previous_score']);
        $this->assertSame('8-14', $export->data['changes'][0]['new_score']);
        $this->assertSame('5-20', $export->records[1]->fields['Tanteo anterior']);
        $this->assertSame('8-14', $export->records[1]->fields['Tanteo nuevo']);
        $this->assertStringNotContainsString('91', json_encode([$export->data['reported'][0]['own_stats'], $export->records[0]->fields['Tus estadísticas']], JSON_THROW_ON_ERROR));
    }

    public function test_erasing_empties_what_the_person_wrote_and_keeps_what_changed(): void
    {
        $organizer = UserModel::factory()->create();
        $tournament = $this->finishedTournament();
        $first = $this->guest($tournament);
        $this->playMatch($tournament, $first, $this->guest($tournament, 'Luis Pérez', 'luis@example.com'));
        $match = $this->matchOf($first);
        $entry = $this->historyEntry($match, (string) $organizer->id, 'Lo escribí yo');
        $report = $this->disputedReport($match, (string) $organizer->id, (string) $organizer->id, 'Lo escribí yo también');

        DB::transaction(fn () => $this->personalDataSource()->eraseFor(PersonalDataSubject::forAccount((string) $organizer->id)));

        $entry->refresh();
        $this->assertNull($entry->reason);
        $this->assertSame(MatchResult::NotPlayed, $entry->new_result);
        $this->assertSame((string) $organizer->id, $entry->changed_by_id);
        $report->refresh();
        $this->assertNull($report->dispute_reason);
        $this->assertNotNull($report->disputed_at, 'It is still a result somebody did not accept.');
    }
}
