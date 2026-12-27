<?php

declare(strict_types=1);

namespace Modules\Tournaments\Tests\Feature\Legal;

use App\Application\Services\LegalPageServiceInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Infrastructure\Persistence\Eloquent\Models\EventModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Carbon\CarbonImmutable;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Support\Facades\Log;
use Inertia\Testing\AssertableInertia as Assert;
use Mockery;
use Modules\Tournaments\Domain\Enums\TournamentStatus;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\TournamentModel;
use Modules\Tournaments\Notifications\ParticipantRegisteredToParticipant;
use RuntimeException;
use Tests\Support\Modules\ModuleTestCase;

/**
 * No guest form sends anybody to a privacy policy the site has not published: it would be a 404
 * (tournaments#262).
 */
final class UnpublishedPrivacyPolicyTest extends ModuleTestCase
{
    protected ?string $moduleName = 'tournaments';

    protected bool $autoEnableModule = true;

    private EventModel $event;

    private TournamentModel $tournament;

    protected function setUp(): void
    {
        parent::setUp();

        $now = CarbonImmutable::parse('2026-11-02 10:00:00', 'Europe/Madrid');
        $this->travelTo($now);
        config()->set('modules.settings.tournaments', []);
        app()->setLocale('es');

        $this->event = EventModel::factory()->published()->create(['start_date' => $now->addDays(3)]);
        $this->tournament = TournamentModel::create([
            'event_id' => $this->event->id,
            'name' => 'Torneo de primavera',
            'slug' => 'torneo-de-primavera',
            'status' => TournamentStatus::RegistrationOpen->value,
            'result_reporting' => 'admin_only',
            'allow_guests' => true,
            'self_check_in_allowed' => true,
            'notification_email' => 'organizacion@example.com',
        ]);
    }

    public function test_the_three_guest_forms_get_the_address_only_while_the_policy_is_published(): void
    {
        $this->assertFormsLink(null);

        $this->publishPolicy();
        $this->assertFormsLink(route('legal.show', ['slug' => 'politica-de-privacidad']));

        $this->publishPolicy(false);
        $this->assertFormsLink(null);
    }

    public function test_an_event_without_a_guest_form_does_not_ask(): void
    {
        $this->publishPolicy();

        $this->get(route('events.show', EventModel::factory()->published()->create()->slug))
            ->assertInertia(fn (Assert $page) => $page->where('tournamentPrivacyPolicyUrl', null));
        $this->actingAs(UserModel::factory()->create())
            ->get(route('events.show', $this->event->slug))
            ->assertInertia(fn (Assert $page) => $page->where('tournamentPrivacyPolicyUrl', null));
    }

    public function test_an_unticked_box_is_told_with_the_words_of_the_form(): void
    {
        $this->assertConsentAskedAs('Debes aceptar el tratamiento de tus datos');

        $this->publishPolicy();
        $this->assertConsentAskedAs('Debes aceptar la política de privacidad');
    }

    /**
     * A fixed line, that the association cannot change
     */
    public function test_the_registration_mail_names_the_policy_only_while_it_can_be_read(): void
    {
        $lines = fn (): array => ParticipantRegisteredToParticipant::preview(null, guest: true, awaitingApproval: false)
            ->toMail(new AnonymousNotifiable)->outroLines;

        $this->assertContains('Usamos tus datos para gestionar tu participación en este torneo.', $lines());

        $this->publishPolicy();
        $this->assertContains('Tus datos serán tratados conforme a nuestra política de privacidad.', $lines());
    }

    public function test_without_knowing_whether_it_is_published_no_form_links_it(): void
    {
        $legalPages = Mockery::mock(LegalPageServiceInterface::class);
        $legalPages->allows('isValidSlug')->andReturnTrue();
        $legalPages->allows('getPublishedTitles')->andThrow(new RuntimeException('down'));
        $this->app->instance(LegalPageServiceInterface::class, $legalPages);
        $log = Log::spy();

        $this->assertFormsLink(null);

        $log->shouldHaveReceived('warning')
            ->withArgs(static fn (string $message, array $context = []): bool => str_starts_with($message, '[Tournaments]') && $context === ['exception' => RuntimeException::class])
            ->once();
    }

    private function publishPolicy(bool $published = true): void
    {
        $settings = app(SettingsServiceInterface::class);
        $settings->set('legal_privacy_content', '<p>Política</p>');
        $settings->set('legal_privacy_published', $published ? '1' : '0');
    }

    private function assertFormsLink(?string $url): void
    {
        $forms = [
            route('events.show', $this->event->slug),
            route('tournaments.show', $this->tournament->slug),
            route('tournaments.check-in.show', $this->tournament->slug),
        ];

        foreach ($forms as $form) {
            $this->get($form)
                ->assertOk()
                ->assertInertia(fn (Assert $page) => $page->where('tournamentPrivacyPolicyUrl', $url));
        }
    }

    private function assertConsentAskedAs(string $message): void
    {
        $forms = [
            "/torneos/{$this->tournament->id}/inscripcion" => ['guest_name' => 'Ana', 'guest_email' => 'ana@example.com'],
            "/torneos/{$this->tournament->slug}/check-in" => ['email' => 'ana@example.com'],
        ];

        foreach ($forms as $address => $data) {
            $this->postJson($address, [...$data, 'gdpr_consent' => false])
                ->assertUnprocessable()
                ->assertJsonPath('errors.gdpr_consent.0', $message);
        }
    }
}
