<?php

declare(strict_types=1);

namespace Modules\Tournaments\Tests\Feature\Notifications;

use App\Notifications\Support\EscapesMarkdown;
use Carbon\CarbonImmutable;
use Illuminate\Mail\Markdown;
use Illuminate\Notifications\Messages\MailMessage;
use InvalidArgumentException;
use Modules\Tournaments\Notifications\AnonymousNotifiable;
use Modules\Tournaments\Notifications\GuestConfirmationRequestNotification;
use Modules\Tournaments\Notifications\GuestRegistrationExpiredNotification;
use Modules\Tournaments\Notifications\MatchResultDisputedNotification;
use Modules\Tournaments\Notifications\MatchResultReportedNotification;
use Modules\Tournaments\Notifications\ParticipantConfirmedNotification;
use Modules\Tournaments\Notifications\ParticipantDisqualifiedNotification;
use Modules\Tournaments\Notifications\ParticipantRegisteredToOrganizer;
use Modules\Tournaments\Notifications\ParticipantRegisteredToParticipant;
use Modules\Tournaments\Notifications\ParticipantWithdrawnToOrganizer;
use Modules\Tournaments\Notifications\ParticipantWithdrawnToParticipant;
use Modules\Tournaments\Notifications\TournamentCancelledNotification;
use Modules\Tournaments\Notifications\TournamentReminderNotification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Modules\ModuleTestCase;

/**
 * What a person wrote (the organisation's notes, a reason, a tournament's name, a guest's name or
 * address) stays text in the mails (tournaments#214): never a link or emphasis in the HTML part,
 * and as it was written in the plain text part.
 */
final class MarkdownInMailsTest extends ModuleTestCase
{
    protected ?string $moduleName = 'tournaments';

    protected bool $autoEnableModule = true;

    private const string TOURNAMENT = 'Torneo de Magic';

    private const string NAME = 'John';

    private const string EMAIL = 'john@example.com';

    private const string SLUG = 'torneo-de-magic';

    protected function setUp(): void
    {
        parent::setUp();

        app()->setLocale('es');
        app('router')->getRoutes()->refreshNameLookups();
    }

    /**
     * @return array<string, array{string}>
     */
    public static function values(): array
    {
        return [
            'a link' => ['[x](https://example.com)'],
            'asterisks' => ['*uno*'],
            'underscores' => ['_dos_'],
        ];
    }

    /**
     * Every line value of every mail, with every value.
     *
     * @return array<string, array{string, string}>
     */
    public static function lineValues(): array
    {
        $mails = [
            'registration notes',
            'registration of a guest notes',
            'pending registration notes',
            'registration tournament',
            'approval notes',
            'approval tournament',
            'withdrawal tournament',
            'reminder tournament',
            'cancellation tournament',
            'disqualification tournament',
            'disqualification reason',
            'guest confirmation tournament',
            'new registration tournament',
            'new registration name',
            'new registration email',
            'withdrawal to the organisation name',
            'withdrawal to the organisation tournament',
            'withdrawal to the organisation email',
            'reported result tournament',
            'disputed result tournament',
            'disputed result reason',
        ];

        $cases = [];
        foreach ($mails as $mail) {
            foreach (self::values() as $label => [$value]) {
                $cases["{$mail}, {$label}"] = [$mail, $value];
            }
        }

        return $cases;
    }

    #[DataProvider('lineValues')]
    public function test_a_value_a_person_wrote_stays_text_in_both_parts(string $mail, string $value): void
    {
        $message = $this->mail($mail, $value);
        $html = (string) $message->render();
        $text = $this->text($message);

        $this->assertStringContainsString($value, $html);
        $this->assertStringNotContainsString('href="https://example.com"', $html);
        $this->assertStringNotContainsString('<em>', $html);
        $this->assertStringNotContainsString('<strong>uno</strong>', $html);

        $this->assertStringContainsString($value, $text);
        $this->assertStringNotContainsString('\\', $text);
    }

    /**
     * @return array<string, array{string, string}>
     */
    public static function greetingValues(): array
    {
        $mails = ['registration', 'registration of a guest', 'approval', 'withdrawal', 'reminder', 'cancellation', 'disqualification', 'guest confirmation', 'guest expiry'];

        $cases = [];
        foreach ($mails as $mail) {
            foreach (self::values() as $label => [$value]) {
                $cases["{$mail}, {$label}"] = [$mail, $value];
            }
        }

        return $cases;
    }

    /**
     * A greeting is a heading Laravel takes only as text, so the plain text part keeps the
     * backslashes there; the HTML part reads the name as written.
     */
    #[DataProvider('greetingValues')]
    public function test_the_name_of_the_greeting_stays_text(string $mail, string $value): void
    {
        $message = $this->greeted($mail, $value);
        $html = (string) $message->render();

        $this->assertStringContainsString($value, $html);
        $this->assertStringNotContainsString('href="https://example.com"', $html);
        $this->assertStringNotContainsString('<em>', $html);
        $this->assertStringNotContainsString('<strong>uno</strong>', $html);
        $this->assertStringContainsString(EscapesMarkdown::escape($value), $this->text($message));
    }

    public function test_values_without_markdown_leave_the_lines_as_they_were(): void
    {
        $message = (new ParticipantConfirmedNotification(self::NAME, self::TOURNAMENT, null, false, null, self::SLUG, notes: 'Traed vuestro mazo'))
            ->toMail($this->recipient());

        $this->assertSame('¡Hola, John!', $message->greeting);
        $this->assertContains(__('tournaments::messages.emails.participant_confirmed.intro', ['tournament' => self::TOURNAMENT]), $message->introLines);
        $this->assertContains('**'.__('tournaments::messages.emails.organisation_notes').':** Traed vuestro mazo', $message->introLines);
    }

    /**
     * Punctuation that never formatted anything (a hyphen, a dot, brackets, an address) is
     * escaped too, yet both parts come out exactly as before.
     */
    public function test_punctuation_without_formatting_leaves_both_parts_as_they_were(): void
    {
        $tournament = 'Copa 40K - Edición 2027 (abierta)!';
        $email = 'john.doe+torneo@example.com';

        $mail = (new ParticipantRegisteredToOrganizer($tournament, 'Ana-María', $email, true, 3, 10))->toMail($this->recipient());

        $before = (new MailMessage)
            ->subject(__('tournaments::messages.emails.new_registration.subject', ['tournament' => $tournament]))
            ->greeting(__('tournaments::messages.emails.new_registration.greeting'))
            ->line(__('tournaments::messages.emails.new_registration.body', ['tournament' => $tournament]))
            ->line(__('tournaments::messages.emails.new_registration.participant_info', [
                'name' => 'Ana-María',
                'email' => $email,
                'type' => __('tournaments::messages.emails.new_registration.guest'),
            ]))
            ->line(__('tournaments::messages.emails.new_registration.capacity', ['current' => 3, 'max' => 10]));

        $this->assertSame((string) $before->render(), (string) $mail->render());
        $this->assertSame($this->text($before), $this->text($mail));
    }

    public function test_notes_on_several_lines_stay_on_one_line_as_before(): void
    {
        $message = (new ParticipantConfirmedNotification(self::NAME, self::TOURNAMENT, null, false, null, self::SLUG, notes: "Traed\n*vuestro* mazo"))
            ->toMail($this->recipient());

        $this->assertStringContainsString(__('tournaments::messages.emails.organisation_notes').':** Traed *vuestro* mazo', $this->text($message));
        $this->assertStringContainsString('Traed *vuestro* mazo', (string) $message->render());
    }

    public function test_the_names_in_a_result_read_as_written_in_the_plain_text(): void
    {
        $message = (new MatchResultReportedNotification(
            recipientName: EscapesMarkdown::escape(self::NAME),
            reporterName: EscapesMarkdown::escape('_Ana_'),
            tournamentName: self::TOURNAMENT,
            tournamentSlug: self::SLUG,
            result: 'Gana '.EscapesMarkdown::escape('_Ana_').' (2-1)',
            mode: MatchResultReportedNotification::TRUSTED,
            plainReporterName: '_Ana_',
            plainResult: 'Gana _Ana_ (2-1)',
        ))->toMail($this->recipient());

        $text = $this->text($message);

        $this->assertStringContainsString('_Ana_ ha informado', $text);
        $this->assertStringContainsString('Gana _Ana_ (2-1)', $text);
        $this->assertStringNotContainsString('<em>', (string) $message->render());
    }

    private function mail(string $mail, string $value): MailMessage
    {
        $tournament = str_ends_with($mail, 'tournament') ? $value : self::TOURNAMENT;
        $notes = str_ends_with($mail, 'notes') ? $value : null;
        $reason = str_ends_with($mail, 'reason') ? $value : 'Sin motivo';
        $name = str_ends_with($mail, 'name') ? $value : self::NAME;
        $email = str_ends_with($mail, 'email') ? $value : self::EMAIL;
        $date = '02/11/2026 20:00';

        $notification = match (true) {
            str_starts_with($mail, 'registration of a guest') => new ParticipantRegisteredToParticipant($tournament, self::NAME, $date, false, null, 'token-de-prueba', self::SLUG, $notes),
            str_starts_with($mail, 'registration') => new ParticipantRegisteredToParticipant($tournament, self::NAME, $date, false, null, null, self::SLUG, $notes),
            str_starts_with($mail, 'pending registration') => new ParticipantRegisteredToParticipant($tournament, self::NAME, $date, false, null, null, self::SLUG, $notes, awaitingApproval: true),
            str_starts_with($mail, 'approval') => new ParticipantConfirmedNotification(self::NAME, $tournament, $date, false, null, self::SLUG, $notes),
            str_starts_with($mail, 'withdrawal to the organisation') => new ParticipantWithdrawnToOrganizer($tournament, $name, $email, 3),
            str_starts_with($mail, 'withdrawal') => new ParticipantWithdrawnToParticipant(self::NAME, $tournament, $date, self::SLUG),
            str_starts_with($mail, 'reminder') => new TournamentReminderNotification(self::NAME, $tournament, self::SLUG, $date, false, null),
            str_starts_with($mail, 'cancellation') => new TournamentCancelledNotification(self::NAME, $tournament, $date),
            str_starts_with($mail, 'disqualification') => new ParticipantDisqualifiedNotification(self::NAME, $tournament, $reason),
            str_starts_with($mail, 'guest confirmation') => new GuestConfirmationRequestNotification($tournament, self::NAME, 'token-de-prueba', null, false),
            str_starts_with($mail, 'new registration') => new ParticipantRegisteredToOrganizer($tournament, $name, $email, true, 3, 10),
            str_starts_with($mail, 'reported result') => new MatchResultReportedNotification(self::NAME, 'Ana', $tournament, self::SLUG, 'Gana Ana', MatchResultReportedNotification::TRUSTED),
            str_starts_with($mail, 'disputed result') => new MatchResultDisputedNotification(
                recipientName: self::NAME,
                disputerName: 'Ana',
                tournamentName: $tournament,
                tournamentSlug: self::SLUG,
                result: 'Gana Ana',
                // Escaped by the listener, as the mail reads it; plain for the text part
                reason: EscapesMarkdown::escape($reason),
                toOrganization: false,
                plainReason: $reason,
            ),
            default => throw new InvalidArgumentException("Unknown mail: {$mail}"),
        };

        return $notification->toMail($this->recipient());
    }

    private function greeted(string $mail, string $name): MailMessage
    {
        $date = '02/11/2026 20:00';

        $notification = match ($mail) {
            'registration' => new ParticipantRegisteredToParticipant(self::TOURNAMENT, $name, $date, false, null, null, self::SLUG),
            'registration of a guest' => new ParticipantRegisteredToParticipant(self::TOURNAMENT, $name, $date, false, null, 'token-de-prueba', self::SLUG),
            'approval' => new ParticipantConfirmedNotification($name, self::TOURNAMENT, $date, false, null, self::SLUG),
            'withdrawal' => new ParticipantWithdrawnToParticipant($name, self::TOURNAMENT, $date, self::SLUG),
            'reminder' => new TournamentReminderNotification($name, self::TOURNAMENT, self::SLUG, $date, false, null),
            'cancellation' => new TournamentCancelledNotification($name, self::TOURNAMENT, $date),
            'disqualification' => new ParticipantDisqualifiedNotification($name, self::TOURNAMENT),
            'guest confirmation' => new GuestConfirmationRequestNotification(self::TOURNAMENT, $name, 'token-de-prueba', CarbonImmutable::now()->addDay()->toDateTimeImmutable(), true),
            'guest expiry' => new GuestRegistrationExpiredNotification(self::TOURNAMENT, self::SLUG, $name),
            default => throw new InvalidArgumentException("Unknown mail: {$mail}"),
        };

        return $notification->toMail($this->recipient());
    }

    private function recipient(): AnonymousNotifiable
    {
        return new AnonymousNotifiable(self::EMAIL, self::NAME);
    }

    private function text(MailMessage $mail): string
    {
        return (string) $this->app->make(Markdown::class)->renderText((string) $mail->markdown, $mail->data());
    }
}
