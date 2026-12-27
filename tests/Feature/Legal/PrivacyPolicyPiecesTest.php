<?php

declare(strict_types=1);

namespace Modules\Tournaments\Tests\Feature\Legal;

use App\Application\Legal\Services\PrivacyPolicyAssemblerInterface;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Notifications\AnonymousNotifiable;
use Modules\Tournaments\Domain\Enums\TournamentStatus;
use Modules\Tournaments\Infrastructure\PersonalData\OrganizersPersonalDataSource;
use Modules\Tournaments\Infrastructure\PersonalData\ParticipantsPersonalDataSource;
use Modules\Tournaments\Infrastructure\PersonalData\ResultsPersonalDataSource;
use Modules\Tournaments\Notifications\ParticipantRegisteredToOrganizer;
use Modules\Tournaments\Tests\Support\BuildsPersonalData;
use Tests\Support\Legal\PrivacyPolicyPiecesTestCase;

/**
 * What the privacy policy says of tournaments (tournaments#257), against what the module does.
 */
final class PrivacyPolicyPiecesTest extends PrivacyPolicyPiecesTestCase
{
    use BuildsPersonalData;

    protected ?string $moduleName = 'tournaments';

    public function test_the_policy_is_written_with_the_text_of_the_module(): void
    {
        $policy = $this->app->make(PrivacyPolicyAssemblerInterface::class)->assemble();

        $this->assertContains('tournaments', $policy->ownTextModules);
        $this->assertNotContains('tournaments', $policy->reserveModules);
        $this->assertNotContains('tournaments', array_map(static fn ($gap): string => $gap->module, $policy->gaps));

        foreach (['<h3>Torneos</h3>', '<h3>Organización de torneos</h3>', 'Quien recibe por correo los avisos de un torneo, que ve su nombre público', 'Quienes gestionan los torneos de la asociación ven el nombre de su cuenta.', 'Su rival en un torneo, que recibe su nombre público'] as $said) {
            $this->assertStringContainsString($said, $policy->html);
        }
    }

    /**
     * «sus partidas, sus resultados y su puesto se quedan sin su nombre… y se borran los motivos»
     */
    public function test_an_erased_account_leaves_what_the_policy_says(): void
    {
        $this->assertStringContainsString('Al borrar sus datos, sus partidas, sus resultados y su puesto se quedan sin su nombre, para no cambiar la clasificación de los demás, y se borran los motivos que escribió y los que otras personas escribieron sobre sus partidas.', $this->policyPieces()->uses[0]->retention);

        $user = UserModel::factory()->create(['email' => 'ana@example.org']);
        $rival = UserModel::factory()->create();
        $tournament = $this->finishedTournament(['notification_email' => 'ana@example.org']);
        $mine = $this->enroll($tournament, $user);
        $this->playMatch($tournament, $mine, $this->enroll($tournament, $rival));
        $match = $this->matchOf($mine);
        $result = $match->result;
        $byMe = $this->disputedReport($match, (string) $rival->id, (string) $user->id, 'No fue así');
        $byOthers = $this->historyEntry($match, (string) $rival->id, 'Ana llegó tarde');
        $this->organize($tournament, $user);

        $this->erase($user);

        $this->assertEquals($result, $match->refresh()->result);
        $this->assertModelExists($mine);
        $this->assertNull($byMe->refresh()->dispute_reason);
        $this->assertNull($byOthers->refresh()->reason);
        // «si es el suyo, se quita» and «sigue constando, sin su nombre»
        $this->assertStringContainsString('Al anonimizar la cuenta, sigue constando que alguien organizó el torneo, sin su nombre, y el correo de los avisos se quita si es el suyo.', $this->policyPieces()->uses[1]->retention);
        $this->assertSame('', $tournament->refresh()->notification_email);
        $this->assertDatabaseHas('tournaments_organizers', ['tournament_id' => $tournament->id, 'user_id' => $user->id]);
    }

    /**
     * «Quien recibe por correo los avisos de un torneo, que ve su nombre público… y su correo». Who reads which name: AccountNameNeverShownTest.
     */
    public function test_the_address_of_the_tournament_gets_what_the_policy_says(): void
    {
        $mail = (string) json_encode((new ParticipantRegisteredToOrganizer(
            tournamentName: 'Copa de otoño',
            participantName: 'Ana Roca',
            participantEmail: 'ana@example.org',
            isGuest: false,
            currentParticipantCount: 1,
            maxParticipants: 8,
        ))->toMail(new AnonymousNotifiable)->toArray(), JSON_UNESCAPED_UNICODE);
        // The points of an address come escaped in the plain lines
        $mail = str_replace('\\', '', $mail);

        foreach (['Ana Roca', 'ana@example.org'] as $seen) {
            $this->assertStringContainsString($seen, $mail);
        }
    }

    public function test_the_name_shown_without_a_public_one_is_the_one_the_policy_gives(): void
    {
        $this->assertStringContainsString('"'.__('tournaments::messages.participants.no_public_name').'"', $this->policyPieces()->recipients[0]->text);
    }

    /**
     * «si tienen el correo que verificó y su mismo nombre y el torneo no ha empezado»
     */
    public function test_the_registrations_made_without_the_account_go_with_it(): void
    {
        $user = UserModel::factory()->create(['name' => 'Ana García', 'email' => 'ana@example.com']);
        $open = $this->tournament(TournamentStatus::RegistrationOpen);
        $own = $this->guest($open);
        $another = $this->guest($open, 'Luis Pérez', 'luis@example.com');

        $this->erase($user);

        $this->assertSame('withdrawn', $own->refresh()->status->value);
        $this->assertSame('confirmed', $another->refresh()->status->value);
    }

    private function erase(UserModel $user): void
    {
        $subject = PersonalDataSubject::forAccount((string) $user->id, $user->email);

        foreach ([ParticipantsPersonalDataSource::class, ResultsPersonalDataSource::class, OrganizersPersonalDataSource::class] as $source) {
            $this->app->make($source)->eraseFor($subject);
        }
    }
}
