<?php

declare(strict_types=1);

namespace Modules\Tournaments\Tests\Feature\PersonalData;

use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Support\Facades\DB;
use Modules\Tournaments\Domain\Enums\TournamentStatus;
use Modules\Tournaments\Infrastructure\PersonalData\OrganizersPersonalDataSource;
use Modules\Tournaments\Tests\Support\BuildsPersonalData;
use Tests\Support\PersonalData\PersonalDataPerson;
use Tests\Support\PersonalData\PersonalDataSourceTestCase;

final class OrganizersPersonalDataSourceTest extends PersonalDataSourceTestCase
{
    use BuildsPersonalData;

    protected ?string $moduleName = 'tournaments';

    protected function personalDataSource(): PersonalDataSourceInterface
    {
        return $this->app->make(OrganizersPersonalDataSource::class);
    }

    protected function seedPersonalData(PersonalDataSubject $subject, PersonalDataPerson $person): void
    {
        $tournament = $this->tournament(TournamentStatus::RegistrationOpen, ['notification_email' => $person->email]);

        if ($subject->isAccount()) {
            $this->organize($tournament, UserModel::query()->findOrFail($subject->userId()));
        }
    }

    protected function personalDataTables(): array
    {
        return ['tournaments_organizers', 'tournaments_tournaments'];
    }

    protected function storesDataOfEmailsWithoutAccount(): bool
    {
        return true;
    }

    public function test_the_export_names_the_tournaments_and_the_address_of_their_notices(): void
    {
        $user = UserModel::factory()->create(['email' => 'ana@example.com']);
        $organized = $this->tournament(TournamentStatus::Finished, ['name' => 'Copa de otoño', 'notification_email' => 'otra@example.com']);
        $this->organize($organized, $user);
        $this->organize($organized, UserModel::factory()->create(['name' => 'Otra persona']));
        $this->tournament(TournamentStatus::Draft, ['name' => 'Copa de invierno', 'notification_email' => 'Ana@example.com']);

        $export = $this->personalDataSource()->exportFor(PersonalDataSubject::forAccount((string) $user->id, 'ana@example.com'));

        $this->assertSame(['Copa de otoño'], array_column($export->data['organized'], 'name'));
        $this->assertSame(['Copa de invierno'], array_column($export->data['notices'], 'name'));
        $this->assertCount(2, $export->records);
        $everything = json_encode([$export->data, $export->records], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('Otra persona', $everything);
        $this->assertStringNotContainsString('otra@example.com', $everything);
    }

    public function test_an_erasure_locks_every_tournament_it_will_write_at_once_and_by_id(): void
    {
        $user = UserModel::factory()->create(['email' => 'ana@example.com']);
        $this->tournament(TournamentStatus::Finished, ['notification_email' => 'ana@example.com']);
        $this->enroll($this->finishedTournament(), $user);
        $this->guest($this->finishedTournament());

        DB::enableQueryLog();
        DB::transaction(fn () => $this->personalDataSource()->eraseFor(PersonalDataSubject::forAccount((string) $user->id, 'ana@example.com')));
        $first = DB::getQueryLog()[0]['query'];

        $this->assertStringStartsWith('select "id" from "tournaments_tournaments"', $first);
        $this->assertStringContainsString('"user_id" = ?', $first);
        $this->assertStringContainsString('LOWER(TRIM(guest_email)) = ?', $first);
        $this->assertStringContainsString('LOWER(TRIM(notification_email)) = ?', $first);
        $this->assertStringContainsString('order by "id" asc', $first);
    }

    public function test_erasing_empties_the_address_and_keeps_who_organized_as_a_count(): void
    {
        $user = UserModel::factory()->create(['email' => 'ana@example.com']);
        $mine = $this->tournament(TournamentStatus::Finished, ['notification_email' => 'ana@example.com']);
        $other = $this->tournament(TournamentStatus::Finished, ['notification_email' => 'otra@example.com']);
        $this->organize($mine, $user);

        DB::transaction(fn () => $this->personalDataSource()->eraseFor(PersonalDataSubject::forAccount((string) $user->id, 'ana@example.com')));

        $this->assertSame('', $mine->refresh()->notification_email);
        $this->assertSame('otra@example.com', $other->refresh()->notification_email);
        $this->assertDatabaseHas('tournaments_organizers', ['tournament_id' => $mine->id, 'user_id' => $user->id]);
    }
}
