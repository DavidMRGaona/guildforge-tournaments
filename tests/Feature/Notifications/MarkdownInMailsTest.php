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
use ReflectionClass;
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
            'an image' => ['![i](https://example.com/i.png)'],
            'asterisks' => ['*uno*'],
            'underscores' => ['_dos_'],
            'a tag' => ['<script>alert(1)</script>'],
            'an autolink' => ['<https://example.com>'],
            'backticks' => ['`código`'],
            'backslashes' => ['C:\\juegos\\*'],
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
        $this->assertLiteral($this->mail($mail, $value), $value);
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

    #[DataProvider('greetingValues')]
    public function test_the_name_of_the_greeting_stays_text_in_both_parts(string $mail, string $value): void
    {
        $this->assertLiteral($this->greeted($mail, $value), $value);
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

    public function test_a_greeting_with_punctuation_without_formatting_comes_out_as_before(): void
    {
        $mail = (new GuestRegistrationExpiredNotification('Copa 40K - Edición 2027.', self::SLUG, 'Ana-María (invitada)'))->toMail($this->recipient());

        $before = (new MailMessage)
            ->subject(__('tournaments::messages.emails.guest_registration_expired.subject', ['tournament' => 'Copa 40K - Edición 2027.']))
            ->greeting(__('tournaments::messages.emails.guest_registration_expired.greeting', ['name' => 'Ana-María (invitada)']))
            ->line(__('tournaments::messages.emails.guest_registration_expired.body'))
            ->line(__('tournaments::messages.emails.guest_registration_expired.rejoin'))
            ->action(__('tournaments::messages.emails.guest_registration_expired.action'), route('tournaments.show', self::SLUG));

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
        $message = (new MatchResultReportedNotification('Luis_B', '_Ana_', self::TOURNAMENT, self::SLUG, 'Gana _Ana_ (2-1)', MatchResultReportedNotification::TRUSTED))
            ->toMail($this->recipient());

        $this->assertResultMail($message, 'Luis_B', '_Ana_ ha informado', 'Gana _Ana_ (2-1)');
    }

    /**
     * Mails queued before tournaments#214 carry names, result and reason escaped by the listener,
     * with plain copies of some: once sent they must not be escaped twice.
     */
    public function test_a_result_mail_queued_with_escaped_values_reads_them_as_written(): void
    {
        $reported = $this->queuedBefore214(MatchResultReportedNotification::class, new MatchResultReportedNotification('x', 'x', self::TOURNAMENT, self::SLUG, 'x', MatchResultReportedNotification::TRUSTED), [
            'recipientName' => EscapesMarkdown::escape('Luis_B'),
            'reporterName' => EscapesMarkdown::escape('_Ana_'),
            'result' => 'Gana '.EscapesMarkdown::escape('_Ana_').' (2-1)',
            'plainReporterName' => '_Ana_',
            'plainResult' => 'Gana _Ana_ (2-1)',
        ]);

        $this->assertResultMail($reported->toMail($this->recipient()), 'Luis_B', '_Ana_ ha informado', 'Gana _Ana_ (2-1)');

        $disputed = $this->queuedBefore214(MatchResultDisputedNotification::class, new MatchResultDisputedNotification('x', 'x', self::TOURNAMENT, self::SLUG, 'x', 'x', false), [
            'recipientName' => EscapesMarkdown::escape('Luis_B'),
            'disputerName' => EscapesMarkdown::escape('_Ana_'),
            'result' => 'Gana '.EscapesMarkdown::escape('Luis_B').' (2-1)',
            'reason' => EscapesMarkdown::escape('Fue *empate* C:\\x'),
            'plainDisputerName' => '_Ana_',
            'plainResult' => 'Gana Luis_B (2-1)',
        ]);

        $message = $disputed->toMail($this->recipient());
        $this->assertResultMail($message, 'Luis_B', '_Ana_ no está de acuerdo', 'Gana Luis_B (2-1)');
        $this->assertStringContainsString('Fue *empate* C:\\x', (string) $message->render());
        $this->assertStringContainsString('Fue *empate* C:\\x', $this->text($message));
    }

    /**
     * Queued before even the plain copies existed: every value is the escaped one, undone.
     */
    public function test_a_result_mail_queued_without_plain_copies_reads_the_values_as_written(): void
    {
        $reported = $this->queuedBefore214(MatchResultReportedNotification::class, new MatchResultReportedNotification('x', 'x', self::TOURNAMENT, self::SLUG, 'x', MatchResultReportedNotification::TRUSTED), [
            'recipientName' => EscapesMarkdown::escape('Luis_B'),
            'reporterName' => EscapesMarkdown::escape('_Ana_'),
            'result' => 'Gana '.EscapesMarkdown::escape('_Ana_').' (2-1)',
        ]);

        $this->assertResultMail($reported->toMail($this->recipient()), 'Luis_B', '_Ana_ ha informado', 'Gana _Ana_ (2-1)');
    }

    private function assertResultMail(MailMessage $message, string $greeted, string $intro, string $result): void
    {
        $html = (string) $message->render();
        $text = $this->text($message);

        foreach ([$greeted, $intro, $result] as $value) {
            $this->assertStringContainsString($value, $html);
            $this->assertStringContainsString($value, $text);
        }

        // Never escaped twice in the HTML part, never escaped at all in the plain text
        $this->assertStringNotContainsString('<em>', $html);
        $this->assertStringNotContainsString('\\_', $html);
        $this->assertStringNotContainsString('\\_', $text);
        $this->assertStringNotContainsString('\\(', $text);
    }

    /**
     * The notification as a worker reads it back when it was queued before tournaments#214: the
     * values escaped and without the mark the constructor now sets.
     *
     * @template T of object
     *
     * @param  class-string<T>  $class
     * @param  T  $current
     * @param  array<string, string>  $values
     * @return T
     */
    private function queuedBefore214(string $class, object $current, array $values): object
    {
        $this->assertTrue(method_exists($current, '__serialize'));
        $data = $current->__serialize();
        $prefix = "\0{$class}\0";
        $this->assertArrayHasKey($prefix.'valuesAsWritten', $data);
        unset($data[$prefix.'valuesAsWritten']);

        foreach ($values as $name => $value) {
            $data[$prefix.$name] = $value;
        }

        $old = (new ReflectionClass($class))->newInstanceWithoutConstructor();
        $this->assertTrue(method_exists($old, '__unserialize'));
        $old->__unserialize($data);

        $restored = unserialize(serialize($old));
        $this->assertInstanceOf($class, $restored);

        return $restored;
    }

    /**
     * The value is text in both parts: no link, image, emphasis, code or tag in the HTML, never
     * escaped twice, and as written, without backslashes added, in the plain text.
     */
    private function assertLiteral(MailMessage $message, string $value): void
    {
        $html = (string) $message->render();
        $text = $this->text($message);

        $this->assertStringContainsString(e($value), $html);
        foreach (['href="https://example.com', 'src="https://example.com', '<em>', '<strong>uno', '<code>', '<script>', '&amp;lt;', '&amp;gt;'] as $formatted) {
            $this->assertStringNotContainsString($formatted, $html);
        }

        $this->assertStringContainsString($value, $text);

        $escaped = EscapesMarkdown::escape($value);
        if ($escaped !== $value) {
            $this->assertStringNotContainsString(e($escaped), $html);
            $this->assertStringNotContainsString($escaped, $text);
        }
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
                reason: $reason,
                toOrganization: false,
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
