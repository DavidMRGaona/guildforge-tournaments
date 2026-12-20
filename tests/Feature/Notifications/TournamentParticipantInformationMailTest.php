<?php

declare(strict_types=1);

namespace Modules\Tournaments\Tests\Feature\Notifications;

use App\Infrastructure\Persistence\Eloquent\Models\EventModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Mail\Markdown;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Modules\Tournaments\Domain\Enums\TournamentStatus;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\TournamentModel;
use Modules\Tournaments\Notifications\AnonymousNotifiable;
use Modules\Tournaments\Notifications\ParticipantConfirmedNotification;
use Modules\Tournaments\Notifications\ParticipantRegisteredToParticipant;
use Modules\Tournaments\Notifications\TournamentCancelledNotification;
use Modules\Tournaments\Notifications\TournamentReminderNotification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Modules\ModuleTestCase;

/**
 * «Información para los inscritos» in the mails to participants (tournaments#212): read when the
 * mail is built in the worker, so a reminder sent days later carries the text in force then; guests
 * get it too, and the cancellation never.
 */
final class TournamentParticipantInformationMailTest extends ModuleTestCase
{
    protected ?string $moduleName = 'tournaments';

    protected bool $autoEnableModule = true;

    private const string SLUG = 'torneo-de-ejemplo';

    protected function setUp(): void
    {
        parent::setUp();

        app()->setLocale('es');
        app('router')->getRoutes()->refreshNameLookups();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function participantMails(): array
    {
        return [
            'registration' => ['registered'],
            'registration of a guest' => ['registered-guest'],
            'registration awaiting approval' => ['registered-pending'],
            'approval' => ['approved'],
            'reminder' => ['reminder'],
            'reminder of a guest' => ['reminder-guest'],
        ];
    }

    #[DataProvider('participantMails')]
    public function test_the_mail_carries_the_text_read_when_it_is_built(string $mail): void
    {
        $tournament = $this->tournament('Texto al encolar');
        $notification = $this->notification($mail, $tournament->id);

        // Queued now, sent later: the text changed meanwhile
        $notification = unserialize(serialize($notification));
        $tournament->update(['participant_information' => "Trae tu lista impresa.\n\nBases en https://example.com/bases"]);

        $message = $notification->toMail($this->recipient($mail));
        $html = (string) $message->render();

        $this->assertStringContainsString(__('participant_information.title'), $html);
        $this->assertStringContainsString('Trae tu lista impresa.', $html);
        $this->assertStringContainsString('<a href="https://example.com/bases" rel="nofollow noopener"', $html);
        $this->assertStringNotContainsString('Texto al encolar', $html);
        $this->assertStringContainsString('Bases en https://example.com/bases', $this->text($message));
    }

    #[DataProvider('participantMails')]
    public function test_without_text_the_mail_has_no_block(string $mail): void
    {
        $tournament = $this->tournament(null);

        $html = (string) $this->notification($mail, $tournament->id)->toMail($this->recipient($mail))->render();

        $this->assertStringNotContainsString(__('participant_information.title'), $html);
    }

    public function test_the_text_comes_before_the_button(): void
    {
        $tournament = $this->tournament('Llega a las 9:30.');

        $html = (string) $this->notification('approved', $tournament->id)->toMail($this->recipient('approved'))->render();

        $this->assertLessThan(strpos($html, route('tournaments.show', self::SLUG)), strpos($html, 'Llega a las 9:30.'));
    }

    public function test_the_text_is_never_html_or_markdown(): void
    {
        $tournament = $this->tournament('<b>negrita</b> **no** [enlace](javascript:alert(1))');

        $html = (string) $this->notification('approved', $tournament->id)->toMail($this->recipient('approved'))->render();

        $this->assertStringContainsString('&lt;b&gt;negrita&lt;/b&gt; **no** [enlace](javascript:alert(1))', $html);
        $this->assertStringNotContainsString('href="javascript', $html);
    }

    public function test_the_cancellation_never_carries_it(): void
    {
        $tournament = $this->tournament('Trae tu lista impresa.');

        $html = (string) (new TournamentCancelledNotification('John', 'Torneo de ejemplo', null, $tournament->id))
            ->toMail(new AnonymousNotifiable('john@example.com', 'John'))->render();

        $this->assertStringNotContainsString('Trae tu lista impresa.', $html);
    }

    public function test_a_mail_queued_before_it_knew_the_tournament_or_whose_tournament_is_gone_goes_out_without_it(): void
    {
        $html = (string) $this->notification('approved', (string) Str::uuid())->toMail($this->recipient('approved'))->render();
        $withoutId = (string) (new ParticipantConfirmedNotification('John', 'Torneo de ejemplo', null, false, null, self::SLUG))
            ->toMail($this->recipient('approved'))->render();

        $this->assertStringNotContainsString(__('participant_information.title'), $html);
        $this->assertStringNotContainsString(__('participant_information.title'), $withoutId);
    }

    private function notification(string $mail, string $tournamentId): ParticipantRegisteredToParticipant|ParticipantConfirmedNotification|TournamentReminderNotification
    {
        return match ($mail) {
            'registered' => new ParticipantRegisteredToParticipant('Torneo de ejemplo', 'John', null, false, null, null, self::SLUG, tournamentId: $tournamentId),
            'registered-guest' => new ParticipantRegisteredToParticipant('Torneo de ejemplo', 'John', null, false, null, 'token', self::SLUG, tournamentId: $tournamentId),
            'registered-pending' => new ParticipantRegisteredToParticipant('Torneo de ejemplo', 'John', null, false, null, null, self::SLUG, awaitingApproval: true, tournamentId: $tournamentId),
            'approved' => new ParticipantConfirmedNotification('John', 'Torneo de ejemplo', null, false, null, self::SLUG, tournamentId: $tournamentId),
            'reminder' => new TournamentReminderNotification('John', 'Torneo de ejemplo', self::SLUG, '02/11/2026 20:00', false, null, tournamentId: $tournamentId),
            'reminder-guest' => new TournamentReminderNotification('John', 'Torneo de ejemplo', self::SLUG, '02/11/2026 20:00', false, null, 'token', tournamentId: $tournamentId),
            default => throw new InvalidArgumentException("Unknown mail {$mail}"),
        };
    }

    private function recipient(string $mail): object
    {
        return str_ends_with($mail, 'guest')
            ? new AnonymousNotifiable('guest@example.com', 'John')
            : UserModel::factory()->create();
    }

    private function tournament(?string $text): TournamentModel
    {
        return TournamentModel::create([
            'id' => (string) Str::uuid(),
            'event_id' => EventModel::factory()->published()->create(['start_date' => now()->addWeek()])->id,
            'name' => 'Torneo de ejemplo',
            'slug' => self::SLUG,
            'status' => TournamentStatus::RegistrationOpen->value,
            'result_reporting' => 'admin_only',
            'notification_email' => 'organizacion@example.com',
            'participant_information' => $text,
        ]);
    }

    private function text(MailMessage $mail): string
    {
        return (string) $this->app->make(Markdown::class)->renderText((string) $mail->markdown, $mail->data());
    }
}
