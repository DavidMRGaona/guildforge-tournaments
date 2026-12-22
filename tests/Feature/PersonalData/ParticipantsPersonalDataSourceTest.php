<?php

declare(strict_types=1);

namespace Modules\Tournaments\Tests\Feature\PersonalData;

use App\Application\PersonalData\Contracts\PersonalDataSourceInterface;
use App\Application\PersonalData\DTOs\PersonalDataExportDTO;
use App\Application\Services\UserServiceInterface;
use App\Domain\PersonalData\PersonalDataErasureOutcome;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Notification;
use Modules\Tournaments\Application\Services\ParticipantManagementServiceInterface;
use Modules\Tournaments\Application\Services\RegistrationLockInterface;
use Modules\Tournaments\Application\Services\TournamentQueryServiceInterface;
use Modules\Tournaments\Domain\Enums\GuestConfirmationMode;
use Modules\Tournaments\Domain\Enums\ParticipantStatus;
use Modules\Tournaments\Domain\Enums\TournamentStatus;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\MatchModel;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\ParticipantModel;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\StandingModel;
use Modules\Tournaments\Infrastructure\PersonalData\ParticipantsPersonalDataSource;
use Modules\Tournaments\Infrastructure\Services\GuestRegistrationExpirer;
use Modules\Tournaments\Tests\Support\BuildsPersonalData;
use Tests\Support\PersonalData\PersonalDataPerson;
use Tests\Support\PersonalData\PersonalDataSourceTestCase;

final class ParticipantsPersonalDataSourceTest extends PersonalDataSourceTestCase
{
    use BuildsPersonalData;

    protected ?string $moduleName = 'tournaments';

    protected function personalDataSource(): PersonalDataSourceInterface
    {
        return $this->app->make(ParticipantsPersonalDataSource::class);
    }

    protected function seedPersonalData(PersonalDataSubject $subject, PersonalDataPerson $person): void
    {
        $tournament = $this->finishedTournament();
        $registration = $this->registrationOf($subject, $tournament, $person->name(), $person->email);
        $opponent = $this->player($tournament, 1, 3.0);
        $this->playMatch($tournament, $registration, $opponent);
        $match = $this->matchOf($registration);
        $this->historyEntry($match, (string) $opponent->user_id, "Lo apuntó mal {$person->firstName}");
        $this->disputedReport($match, (string) $opponent->user_id, (string) $opponent->user_id, "{$person->name()} no vino");

        if ($subject->isAccount()) {
            // A registration from before the account, under its address
            $this->guest($this->finishedTournament(), $person->name(), $person->email);
        }
    }

    protected function personalDataTables(): array
    {
        return ['tournaments_participants', 'tournaments_match_history', 'tournaments_match_reports'];
    }

    protected function storesDataOfEmailsWithoutAccount(): bool
    {
        return true;
    }

    public function test_erasing_a_guest_leaves_the_registration_without_a_person_and_its_links_dead(): void
    {
        $guest = $this->guest($this->tournament(TournamentStatus::RegistrationOpen, ['allow_guests' => true]));
        $cancellation = (string) $guest->cancellation_token;
        $confirmation = (string) $guest->confirmation_token;

        $erasure = $this->erase(PersonalDataSubject::forEmail('ana@example.com'));

        $this->assertSame(PersonalDataErasureOutcome::Anonymized, $erasure);
        $guest->refresh();
        $this->assertSame('Invitado/a', $guest->guest_name);
        $this->assertNull($guest->guest_email);
        $this->assertNull($guest->cancellation_token);
        $this->assertNull($guest->confirmation_token);
        $this->assertNull($guest->fingerprint);
        $this->assertNotNull($guest->anonymized_at);
        $this->assertSame(ParticipantStatus::Confirmed, $guest->status);

        $this->assertNull($this->app->make(ParticipantManagementServiceInterface::class)->findByToken($cancellation));
        $this->get('/torneos/cancelar/'.$cancellation)->assertRedirect(route('tournaments.index'));
        $this->assertNull($this->app->make(ParticipantManagementServiceInterface::class)->findGuestConfirmation($confirmation));
    }

    public function test_erasing_changes_no_result_nor_position(): void
    {
        $tournament = $this->finishedTournament();
        $guest = $this->guest($tournament);
        $second = $this->guest($tournament, 'Luis Pérez', 'luis@example.com');
        $this->playMatch($tournament, $guest, $second);
        $this->recalculateStandings($tournament);
        $standings = StandingModel::query()->orderBy('rank')->get()->map->getAttributes()->all();
        $matches = MatchModel::query()->orderBy('id')->get()->map->getAttributes()->all();
        $this->assertCount(2, $standings);

        $this->erase(PersonalDataSubject::forEmail('ana@example.com'));

        $this->assertSame($standings, StandingModel::query()->orderBy('rank')->get()->map->getAttributes()->all());
        $this->assertSame($matches, MatchModel::query()->orderBy('id')->get()->map->getAttributes()->all());

        // The page still shows every row, now without a name
        $shown = $this->app->make(TournamentQueryServiceInterface::class)->getStandings($tournament->id);
        $this->assertSame(['Invitado/a', 'Luis Pérez'], collect($shown)->pluck('participantName')->sort()->values()->all());

        // Working the table out again gives the same places
        $this->recalculateStandings($tournament);
        $this->assertSame(
            array_column($standings, 'rank', 'participant_id'),
            StandingModel::query()->orderBy('rank')->pluck('rank', 'participant_id')->all(),
        );
    }

    public function test_a_withdrawal_that_read_the_guest_before_the_erasure_never_puts_the_name_back(): void
    {
        $guest = $this->guest($this->tournament(TournamentStatus::RegistrationOpen));
        $real = $this->app->make(RegistrationLockInterface::class);
        $lock = $this->createStub(RegistrationLockInterface::class);
        // The erasure commits while the withdrawal waits for the lock
        $lock->method('forParticipant')->willReturnCallback(function (string $id, \Closure $callback) use ($real): mixed {
            $this->erase(PersonalDataSubject::forEmail('ana@example.com'));

            /** @var \Closure(): mixed $callback */
            return $real->forParticipant($id, $callback);
        });
        $this->app->instance(RegistrationLockInterface::class, $lock);

        $this->app->make(ParticipantManagementServiceInterface::class)->withdraw($guest->id);

        $guest->refresh();
        $this->assertSame(ParticipantStatus::Withdrawn, $guest->status);
        $this->assertSame('Invitado/a', $guest->guest_name);
        $this->assertNull($guest->guest_email);
    }

    public function test_guests_erased_from_one_tournament_do_not_clash(): void
    {
        $tournament = $this->tournament(TournamentStatus::RegistrationOpen);
        $this->guest($tournament);
        $this->guest($tournament, 'Luis Pérez', 'luis@example.com');

        $this->erase(PersonalDataSubject::forEmail('ana@example.com'));
        $this->erase(PersonalDataSubject::forEmail('luis@example.com'));

        $this->assertSame(2, ParticipantModel::query()->whereNull('guest_email')->where('guest_name', 'Invitado/a')->count());
    }

    public function test_an_account_with_an_unverified_address_leaves_the_guest_of_that_address_alone(): void
    {
        $user = UserModel::factory()->create(['email' => 'ana@example.com', 'email_verified_at' => null]);
        $guest = $this->guest($this->finishedTournament());
        $subject = PersonalDataSubject::forAccount((string) $user->id);

        $this->assertTrue($this->personalDataSource()->exportFor($subject)->isEmpty());
        $this->erase($subject);

        $this->assertSame('ana@example.com', $guest->refresh()->guest_email);
    }

    public function test_an_address_without_account_never_reaches_the_registrations_of_an_account(): void
    {
        $user = UserModel::factory()->create(['email' => 'ana@example.com']);
        $this->enroll($this->finishedTournament(), $user);

        $this->assertTrue($this->personalDataSource()->exportFor(PersonalDataSubject::forEmail('ana@example.com'))->isEmpty());
    }

    public function test_the_registration_of_an_account_stays_with_its_state(): void
    {
        $user = UserModel::factory()->create();
        $participant = $this->enroll($this->finishedTournament(), $user, ParticipantStatus::CheckedIn, 1, 3.0);
        $participant->update(['fingerprint' => 'huella', 'cancellation_token' => 'enlace']);

        $this->erase(PersonalDataSubject::forAccount((string) $user->id));

        $participant->refresh();
        $this->assertSame((string) $user->id, $participant->user_id);
        $this->assertSame(ParticipantStatus::CheckedIn, $participant->status);
        $this->assertNull($participant->fingerprint);
        $this->assertNull($participant->cancellation_token);
        $this->assertNull($participant->anonymized_at);
    }

    public function test_the_export_tells_the_person_how_it_went_and_never_names_the_opponent(): void
    {
        $tournament = $this->finishedTournament(['name' => 'Copa de otoño']);
        $guest = $this->guest($tournament);
        $opponent = $this->player($tournament, 1, 3.0, user: UserModel::factory()->create(['name' => 'Rival Secreto', 'email' => 'rival@example.com']));
        $this->playMatch($tournament, $opponent, $guest);
        $match = MatchModel::query()->where('player_2_id', $guest->id)->firstOrFail();
        $match->update(['player_1_score' => 20, 'player_2_score' => 5, 'table_number' => 4]);
        $this->historyEntry($match, (string) $opponent->user_id, 'Rival Secreto llegó tarde');
        $this->historyEntry($match, (string) UserModel::factory()->create()->id, 'Lo anula la organización por Rival Secreto');
        StandingModel::create(['tournament_id' => $tournament->id, 'participant_id' => $guest->id, 'rank' => 2, 'points' => 1.5]);

        $export = $this->export('Ana@Example.com ');

        $registration = $export->data['registrations'][0];
        $this->assertSame('Copa de otoño', $registration['tournament']['name']);
        $this->assertSame('confirmed', $registration['status']);
        $this->assertSame(['name' => 'Ana García', 'email' => 'ana@example.com'], $registration['guest']);
        $this->assertSame(2, $registration['standing']['position']);
        $this->assertSame(1.5, $registration['standing']['points']);
        $this->assertSame(1, $registration['matches'][0]['round']);
        $this->assertSame('loss', $registration['matches'][0]['outcome']);
        $this->assertSame(5, $registration['matches'][0]['own_score']);
        $this->assertSame(20, $registration['matches'][0]['opponent_score']);

        $authors = array_column($registration['matches'][0]['texts_by_others'], 'by');
        sort($authors);
        $this->assertSame(['opponent', 'organization'], $authors);

        $record = $export->records[0];
        $this->assertStringContainsString('Hay un motivo escrito por tu rival (', $record->fields['Ronda 1']);
        $this->assertStringContainsString('Hay un motivo escrito por la organización (', $record->fields['Ronda 1']);
        $this->assertStringNotContainsString('anula', json_encode($export->records, JSON_THROW_ON_ERROR));
        $this->assertSame('Inscripción en Copa de otoño', $record->title);
        $this->assertSame('Ana García', $record->fields['Nombre']);
        $this->assertStringStartsWith('Derrota. Tanteo: 5-20. Mesa 4.', $record->fields['Ronda 1']);

        $everything = json_encode([$export->data, $export->records], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        $this->assertStringNotContainsString('Rival', $everything);
        $this->assertStringNotContainsString('rival@example.com', $everything);
        $this->assertStringNotContainsString((string) $opponent->user_id, $everything);
        $this->assertStringNotContainsString((string) $guest->cancellation_token, $everything);
        $this->assertStringNotContainsString((string) $guest->confirmation_token, $everything);
    }

    public function test_the_registration_of_an_erased_guest_who_never_confirmed_lapses_without_mailing_anybody(): void
    {
        $guest = $this->guest($this->tournament(TournamentStatus::RegistrationOpen), attributes: [
            'status' => ParticipantStatus::Registered->value,
            'email_confirmed_at' => null,
            'confirmation_mode' => GuestConfirmationMode::Hold->value,
            'confirmation_expires_at' => now()->addHour(),
        ]);
        $this->erase(PersonalDataSubject::forEmail('ana@example.com'));
        Notification::fake();

        $this->app->make(GuestRegistrationExpirer::class)->run(CarbonImmutable::now()->addHours(2));

        $this->assertSame(ParticipantStatus::Expired, $guest->refresh()->status);
        $this->assertSame('Invitado/a', $guest->guest_name);
        Notification::assertNothingSent();
    }

    /**
     * As the panel does it: every source of the site in one transaction, the account last.
     */
    public function test_anonymizing_an_account_takes_it_out_of_every_corner_of_the_module(): void
    {
        $user = UserModel::factory()->create(['name' => 'Ana García', 'display_name' => 'Ana', 'email' => 'ana@example.com', 'email_verified_at' => now()]);
        $tournament = $this->finishedTournament(['notification_email' => 'ana@example.com']);
        $this->organize($tournament, $user);
        $mine = $this->enroll($tournament, $user, rank: 1, points: 3.0);
        $rival = $this->player($tournament, 2);
        $this->playMatch($tournament, $mine, $rival);
        $match = $this->matchOf($mine);
        $this->historyEntry($match, (string) $user->id, 'Lo escribe Ana');
        $this->historyEntry($match, (string) $rival->user_id, 'Ana García se equivocó');
        $old = $this->guest($this->finishedTournament());

        $this->app->make(UserServiceInterface::class)->anonymize((string) $user->id);

        $this->assertSame('Invitado/a', $old->refresh()->guest_name);
        foreach ($this->personalDataTables() + [9 => 'tournaments_tournaments'] as $table) {
            $rows = DB::table($table)->get()->toJson(JSON_UNESCAPED_UNICODE);
            $this->assertStringNotContainsString('Ana', $rows, $table);
            $this->assertStringNotContainsString('ana@example.com', $rows, $table);
        }

        $shown = $this->app->make(TournamentQueryServiceInterface::class)->getStandings($tournament->id);
        $this->assertCount(2, $shown);
        $this->assertSame($mine->id, $shown[0]->participantId);
        $this->assertStringNotContainsString('Ana', $shown[0]->participantName);
    }

    public function test_every_table_of_the_module_is_covered_or_holds_nobody(): void
    {
        $tables = collect(DB::connection()->getSchemaBuilder()->getTables())
            ->pluck('name')
            ->filter(static fn (string $table): bool => str_starts_with($table, 'tournaments_'))
            ->sort()
            ->values()
            ->all();

        // A new table has to say here whose data it keeps and which source covers it
        $this->assertSame([
            'tournaments_game_profiles', // rules of each game, nobody's
            'tournaments_match_history', // results source; the texts also here
            'tournaments_match_reports', // results source; the texts also here
            'tournaments_matches', // participants (own results) and results (who reported)
            'tournaments_organizers', // organizers source
            'tournaments_participants', // this source
            'tournaments_rounds', // numbers and dates, nobody's
            'tournaments_standings', // participants (own place)
            'tournaments_tournaments', // organizers source (address for the notices)
        ], $tables);
    }

    private function export(string $email): PersonalDataExportDTO
    {
        return $this->personalDataSource()->exportFor(PersonalDataSubject::forEmail($email));
    }

    private function erase(PersonalDataSubject $subject): PersonalDataErasureOutcome
    {
        return DB::transaction(fn (): PersonalDataErasureOutcome => $this->personalDataSource()->eraseFor($subject)->outcome);
    }
}
