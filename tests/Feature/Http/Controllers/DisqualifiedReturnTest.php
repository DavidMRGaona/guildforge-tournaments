<?php

declare(strict_types=1);

namespace Modules\Tournaments\Tests\Feature\Http\Controllers;

use App\Infrastructure\Persistence\Eloquent\Models\EventModel;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Carbon\CarbonImmutable;
use Illuminate\Support\Facades\Event;
use Illuminate\Support\Str;
use Illuminate\Testing\TestResponse;
use Modules\Tournaments\Domain\Enums\ParticipantStatus;
use Modules\Tournaments\Domain\Enums\TournamentStatus;
use Modules\Tournaments\Domain\Events\GuestConfirmationRequested;
use Modules\Tournaments\Domain\Events\ParticipantRegistered;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\ParticipantModel;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\TournamentModel;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Response;
use Tests\Support\Modules\ModuleTestCase;

/**
 * Whoever was disqualified does not come back with the same email, with or without the account
 * (tournaments#242), and the answer is the one of an email already signed up: it says nothing else.
 */
final class DisqualifiedReturnTest extends ModuleTestCase
{
    protected ?string $moduleName = 'tournaments';

    protected bool $autoEnableModule = true;

    private const string EMAIL = 'ana@example.com';

    private CarbonImmutable $now;

    private TournamentModel $tournament;

    protected function setUp(): void
    {
        parent::setUp();

        $this->now = CarbonImmutable::parse('2026-11-02 10:00:00', 'Europe/Madrid');
        $this->travelTo($this->now);
        config()->set('modules.settings.tournaments', ['guest_accounts' => ['mode' => 'allow_guest']]);
        Event::fake([GuestConfirmationRequested::class, ParticipantRegistered::class]);
        $this->tournament = $this->newTournament();
    }

    public function test_a_disqualified_account_does_not_come_back_as_a_guest(): void
    {
        $this->participant(UserModel::factory()->create(['email' => self::EMAIL]), ParticipantStatus::Disqualified);

        $this->assertRefusedAsAnEmailAlreadySignedUp();
    }

    public function test_neither_do_capitals_nor_spaces_let_it_through(): void
    {
        $this->participant(UserModel::factory()->create(['email' => 'Ana@Example.com']), ParticipantStatus::Disqualified);

        $this->assertRefusedAsAnEmailAlreadySignedUp('  ANA@example.COM ');
    }

    public function test_a_disqualified_account_that_never_verified_its_email_does_not_come_back_either(): void
    {
        $this->participant(UserModel::factory()->unverified()->create(['email' => self::EMAIL]), ParticipantStatus::Disqualified);

        $this->assertRefusedAsAnEmailAlreadySignedUp();
    }

    public function test_nor_one_that_was_deactivated_afterwards(): void
    {
        $account = UserModel::factory()->create(['email' => self::EMAIL]);
        $this->participant($account, ParticipantStatus::Disqualified);
        $account->delete();

        $this->assertRefusedAsAnEmailAlreadySignedUp();
    }

    public function test_nor_one_that_lost_the_role_the_tournament_asks_for(): void
    {
        RoleModel::query()->create(['name' => 'jugones', 'display_name' => 'Jugones']);
        $this->tournament->update(['allowed_roles' => ['jugones']]);
        $this->participant(UserModel::factory()->create(['email' => self::EMAIL]), ParticipantStatus::Disqualified);

        $this->assertRefusedAsAnEmailAlreadySignedUp();
    }

    /** Where accounts must sign in, the answer is the one any account gets */
    public function test_where_accounts_must_sign_in_it_is_told_so_like_any_other(): void
    {
        config()->set('modules.settings.tournaments', ['guest_accounts' => ['mode' => 'require_login']]);
        UserModel::factory()->create(['email' => 'otra@example.com']);
        $this->participant(UserModel::factory()->create(['email' => self::EMAIL]), ParticipantStatus::Disqualified);

        $this->assertSameAnswer($this->signUpAsGuest('otra@example.com'), $this->signUpAsGuest(self::EMAIL));
    }

    /**
     * @return iterable<string, array{string}>
     */
    public static function writtenEmails(): iterable
    {
        yield 'as it was' => [self::EMAIL];
        yield 'with capitals and spaces' => [' ANA@Example.com '];
    }

    #[DataProvider('writtenEmails')]
    public function test_a_disqualified_guest_does_not_come_back_as_a_guest(string $email): void
    {
        $this->participant(null, ParticipantStatus::Disqualified);

        $this->assertRefusedAsAnEmailAlreadySignedUp($email);
    }

    /** The newest registration of the email is not the one that counts */
    public function test_a_later_registration_that_ended_does_not_hide_the_disqualification(): void
    {
        $this->participant(null, ParticipantStatus::Disqualified);
        $this->travelTo($this->now->addMinute());
        $this->participant(null, ParticipantStatus::Withdrawn);

        $this->assertRefusedAsAnEmailAlreadySignedUp();
    }

    #[DataProvider('accounts')]
    public function test_a_disqualified_guest_does_not_come_back_with_their_account(string $email, bool $verified): void
    {
        $this->participant(null, ParticipantStatus::Disqualified);
        $account = UserModel::factory()->create(['email' => $email, 'email_verified_at' => $verified ? now() : null]);

        $answer = $this->actingAs($account)->json('POST', $this->url($this->tournament));

        // What an account is told when its email has a guest registration it cannot take over
        $answer->assertStatus(400)->assertExactJson(['message' => 'Ya hay una inscripción con tu email.']);
        $this->assertSame(0, ParticipantModel::query()->where('user_id', $account->id)->count());
        Event::assertNotDispatched(ParticipantRegistered::class);
    }

    /**
     * @return iterable<string, array{string, bool}>
     */
    public static function accounts(): iterable
    {
        yield 'verified' => [self::EMAIL, true];
        yield 'not verified' => [self::EMAIL, false];
        yield 'written with capitals' => ['Ana@Example.com', true];
    }

    public function test_whoever_withdrew_can_come_back_as_a_guest(): void
    {
        $this->participant(UserModel::factory()->create(['email' => self::EMAIL]), ParticipantStatus::Withdrawn);

        $this->signUpAsGuest(self::EMAIL)->assertCreated();
    }

    public function test_a_guest_who_withdrew_can_come_back_with_their_account(): void
    {
        $this->participant(null, ParticipantStatus::Withdrawn);

        $this->actingAs(UserModel::factory()->create(['email' => self::EMAIL]))
            ->json('POST', $this->url($this->tournament))
            ->assertCreated();
    }

    public function test_a_disqualification_counts_only_in_its_tournament(): void
    {
        $this->participant(UserModel::factory()->create(['email' => self::EMAIL]), ParticipantStatus::Disqualified);

        $this->signUpAsGuest(self::EMAIL, $this->newTournament())->assertCreated();
    }

    private function assertRefusedAsAnEmailAlreadySignedUp(string $email = self::EMAIL): void
    {
        // Somebody playing in a tournament open to all: the answer to compare with
        $playing = $this->newTournament();
        $this->participant(UserModel::factory()->create(['email' => 'otra@example.com']), ParticipantStatus::Registered, $playing);
        $rows = ParticipantModel::query()->count();

        $this->signUpAsGuest($email)->assertStatus(400)->assertExactJson(['message' => 'Ya hay una inscripción con este email.']);
        $this->assertSameAnswer($this->signUpAsGuest('otra@example.com', $playing), $this->signUpAsGuest($email));
        $this->assertSame($rows, ParticipantModel::query()->count());

        $page = '/torneos/'.$this->tournament->slug;
        $this->from($page)->post($this->url($this->tournament), $this->form($email))
            ->assertRedirect($page)
            ->assertSessionHas('error', 'Ya hay una inscripción con este email.')
            ->assertSessionHasNoErrors();
        Event::assertNotDispatched(GuestConfirmationRequested::class);
    }

    /**
     * @param  TestResponse<Response>  $expected
     * @param  TestResponse<Response>  $actual
     */
    private function assertSameAnswer(TestResponse $expected, TestResponse $actual): void
    {
        $this->assertSame([$expected->getStatusCode(), $expected->json()], [$actual->getStatusCode(), $actual->json()]);
    }

    /**
     * @return TestResponse<Response>
     */
    private function signUpAsGuest(string $email, ?TournamentModel $tournament = null): TestResponse
    {
        return $this->json('POST', $this->url($tournament ?? $this->tournament), $this->form($email));
    }

    /**
     * @return array<string, mixed>
     */
    private function form(string $email): array
    {
        return ['guest_name' => 'Ana', 'guest_email' => $email, 'gdpr_consent' => true];
    }

    private function url(TournamentModel $tournament): string
    {
        return "/torneos/{$tournament->id}/inscripcion";
    }

    private function newTournament(): TournamentModel
    {
        return TournamentModel::create([
            'event_id' => EventModel::factory()->published()->create(['start_date' => $this->now->addDays(3)])->id,
            'name' => 'Torneo de primavera',
            'slug' => 'torneo-'.Str::lower(Str::random(10)),
            'status' => TournamentStatus::RegistrationOpen->value,
            'result_reporting' => 'admin_only',
            'allow_guests' => true,
        ]);
    }

    private function participant(?UserModel $account, ParticipantStatus $status, ?TournamentModel $tournament = null): ParticipantModel
    {
        return ParticipantModel::create([
            'id' => (string) Str::uuid(),
            'tournament_id' => ($tournament ?? $this->tournament)->id,
            'user_id' => $account?->id,
            'guest_name' => $account instanceof UserModel ? null : 'Ana',
            'guest_email' => $account instanceof UserModel ? null : self::EMAIL,
            'email_confirmed_at' => $this->now->subDay(),
            'status' => $status->value,
            'registered_at' => $this->now->subDay(),
        ]);
    }
}
