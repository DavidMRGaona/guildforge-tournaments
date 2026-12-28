<?php

declare(strict_types=1);

namespace Modules\Tournaments\Tests\Feature\Notifications;

use App\Application\Mail\Content\Contracts\EditableMailInterface;
use App\Application\Mail\Content\DTOs\EditableMailRegistrationDTO;
use App\Application\Mail\Content\Services\EditableMailRegistryInterface;
use App\Application\Mail\Content\Services\MailContentStoreInterface;
use App\Application\Services\SettingsServiceInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\Mail\Content\MailButton;
use App\Domain\Mail\Content\MailContentDocument;
use Carbon\CarbonImmutable;
use Illuminate\Mail\Markdown;
use Illuminate\Notifications\Messages\MailMessage;
use InvalidArgumentException;
use Modules\Tournaments\Notifications\AnonymousNotifiable;
use Modules\Tournaments\Notifications\CheckInReminderLine;
use Modules\Tournaments\Notifications\EditableMails\RegistrationApprovedEditableMail;
use Modules\Tournaments\Notifications\EditableMails\RegistrationConfirmedEditableMail;
use Modules\Tournaments\Notifications\EditableMails\RegistrationReceivedEditableMail;
use Modules\Tournaments\Notifications\EditableMails\TournamentCancelledEditableMail;
use Modules\Tournaments\Notifications\EditableMails\TournamentReminderEditableMail;
use Modules\Tournaments\Notifications\ParticipantConfirmedNotification;
use Modules\Tournaments\Notifications\ParticipantRegisteredToParticipant;
use Modules\Tournaments\Notifications\TournamentCancelledNotification;
use Modules\Tournaments\Notifications\TournamentReminderNotification;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Modules\ModuleTestCase;

/**
 * The mails a participant receives, editable from the panel (tournaments#212): the lines with the
 * tournament's data and the buttons stay the module's, and a mail nobody customized says exactly
 * what it said before.
 */
final class TournamentEditableMailsTest extends ModuleTestCase
{
    protected ?string $moduleName = 'tournaments';

    protected bool $autoEnableModule = true;

    private const string TOURNAMENT = 'Torneo de Magic';

    private const string NAME = 'John';

    private const string DATE = '02/11/2026 20:00';

    private const string SLUG = 'torneo-de-magic';

    private const string TOKEN = 'token-de-prueba';

    protected function setUp(): void
    {
        parent::setUp();

        app()->setLocale('es');
        app('router')->getRoutes()->refreshNameLookups();
        app(SettingsServiceInterface::class)->set('legal_privacy_content', '<p>Política</p>');
        app(SettingsServiceInterface::class)->set('legal_privacy_published', '1');
    }

    /**
     * @return array<string, array{class-string<EditableMailInterface>, string, bool}>
     */
    public static function mails(): array
    {
        return [
            'received' => [RegistrationReceivedEditableMail::class, 'tournaments.registration_received', true],
            'confirmed' => [RegistrationConfirmedEditableMail::class, 'tournaments.registration_confirmed', true],
            'approved' => [RegistrationApprovedEditableMail::class, 'tournaments.registration_approved', true],
            'reminder' => [TournamentReminderEditableMail::class, 'tournaments.reminder', true],
            'cancelled' => [TournamentCancelledEditableMail::class, 'tournaments.tournament_cancelled', false],
        ];
    }

    /**
     * @param  class-string<EditableMailInterface>  $class
     */
    #[DataProvider('mails')]
    public function test_registered_with_the_module_and_its_slots(string $class, string $key, bool $extraButtons): void
    {
        $registration = $this->app->make(EditableMailRegistryInterface::class)->find($key);

        $this->assertSame($class, $registration?->class);
        $this->assertSame('tournaments', $registration->module);

        $slots = $this->app->make($class)->slots();
        $this->assertTrue($slots->subject);
        $this->assertTrue($slots->body);
        $this->assertTrue($slots->signOff);
        // The main button is what the mail is for (the tournament, or a guest's signed cancellation link)
        $this->assertFalse($slots->mainButton);
        $this->assertSame($extraButtons, $slots->extraButtons);
    }

    public function test_only_these_mails_of_the_module_are_editable(): void
    {
        $keys = array_values(array_map(
            static fn (EditableMailRegistrationDTO $registration): string => $registration->key,
            array_filter(
                $this->app->make(EditableMailRegistryInterface::class)->all(),
                static fn (EditableMailRegistrationDTO $registration): bool => $registration->module === 'tournaments',
            ),
        ));
        sort($keys);

        $this->assertSame([
            'tournaments.registration_approved',
            'tournaments.registration_confirmed',
            'tournaments.registration_received',
            'tournaments.reminder',
            'tournaments.tournament_cancelled',
        ], $keys);
    }

    /**
     * @return array<string, array{string}>
     */
    public static function unchangedMails(): array
    {
        return [
            'registration of an account' => ['registered-account'],
            'registration of a guest' => ['registered-guest'],
            'registration with notes, date and check-in' => ['registered-full'],
            'registration awaiting approval' => ['registered-pending'],
            'registration queued before the tournament link existed' => ['registered-no-slug'],
            'approval' => ['approved'],
            'approval with notes, date and check-in' => ['approved-full'],
            'reminder of an account' => ['reminder-account'],
            'reminder of a guest with check-in' => ['reminder-guest'],
            'cancellation with a date' => ['cancelled'],
            'cancellation without a date' => ['cancelled-no-date'],
        ];
    }

    #[DataProvider('unchangedMails')]
    public function test_not_customized_mail_is_unchanged(string $mail): void
    {
        [$notification, $before] = $this->sentAndBefore($mail);

        $sent = $notification->toMail($this->guest());

        $this->assertSame($before->subject, $sent->subject);
        $this->assertSame($before->data(), $sent->data());
        $this->assertSame((string) $before->render(), (string) $sent->render());
        $this->assertSame($this->text($before), $this->text($sent));
    }

    public function test_customized_subject_body_buttons_and_sign_off_keep_the_data_lines_and_the_button(): void
    {
        $this->save(RegistrationConfirmedEditableMail::class, new MailContentDocument(
            subject: '{{name}}, ya tienes plaza en {{tournament}}',
            body: '<p>La inscripción se paga en <a href="https://example.test/pago">la tienda</a> antes del <span data-type="mergeTag" data-id="date"></span>.</p>',
            signOff: 'Nos vemos en la mesa',
            mainButton: null,
            extraButtons: [new MailButton('Bases del torneo', 'https://example.test/bases'), new MailButton('Ver el torneo', '{{tournament_url}}')],
            fingerprint: '',
        ));

        $mail = $this->registered(eventDate: self::DATE, notes: 'Mesa 4')->toMail($this->guest());
        $html = (string) $mail->render();
        $text = $this->text($mail);

        $this->assertSame('John, ya tienes plaza en Torneo de Magic', $mail->subject);
        $this->assertSame('¡Hola, John!', $mail->greeting);
        $this->assertSame([
            __('tournaments::messages.emails.registration_confirmed.body', ['tournament' => self::TOURNAMENT]),
            '**'.__('tournaments::messages.emails.organisation_notes').':** Mesa 4',
            __('tournaments::messages.emails.registration_confirmed.event_date', ['date' => self::DATE]),
        ], array_slice($mail->introLines, 0, 3));
        // Then the association's text, before the button
        $this->assertCount(4, $mail->introLines);
        $this->assertStringContainsString('antes del 02/11/2026 20:00.', $html);
        // The privacy notice is a legal line, never a slot: it stays after the button
        $this->assertContains(__('tournaments::messages.emails.registration_confirmed.gdpr_notice'), $mail->outroLines);
        $this->assertLessThan(strpos($html, 'href="'.route('tournaments.show', self::SLUG).'"'), strpos($html, 'antes del 02/11/2026 20:00.'));
        $this->assertStringNotContainsString(__('tournaments::messages.emails.registration_confirmed.closing'), $html);
        $this->assertSame(route('tournaments.show', self::SLUG), $mail->actionUrl);
        $this->assertStringContainsString('href="https://example.test/bases"', $html);
        $this->assertStringContainsString('Nos vemos en la mesa', $html);
        $this->assertStringContainsString('la tienda (https://example.test/pago)', $text);
        $this->assertStringContainsString('Ver el torneo: '.route('tournaments.show', self::SLUG), $text);
    }

    public function test_a_guest_keeps_the_signed_cancellation_button(): void
    {
        $this->save(RegistrationConfirmedEditableMail::class, new MailContentDocument(
            subject: null,
            body: '<p>Texto de la asociación.</p>',
            signOff: null,
            mainButton: null,
            extraButtons: [],
            fingerprint: '',
        ));

        $mail = $this->registered(cancellationToken: self::TOKEN)->toMail($this->guest());

        $this->assertSame(route('tournaments.cancel-confirmation', self::TOKEN), $mail->actionUrl);
        $this->assertStringContainsString('Texto de la asociación.', (string) $mail->render());
        $this->assertContains(__('tournaments::messages.emails.registration_confirmed.gdpr_notice'), $mail->outroLines);
    }

    public function test_a_registration_awaiting_approval_uses_its_own_content(): void
    {
        $this->save(RegistrationConfirmedEditableMail::class, new MailContentDocument('Confirmada: {{tournament}}', null, null, null, [], ''));
        $this->save(RegistrationReceivedEditableMail::class, new MailContentDocument('Pendiente: {{tournament}}', null, 'Un saludo', null, [], ''));

        $pending = $this->registered(awaitingApproval: true)->toMail($this->guest());
        $confirmed = $this->registered()->toMail($this->guest());

        $this->assertSame('Pendiente: Torneo de Magic', $pending->subject);
        $this->assertStringContainsString('Un saludo', (string) $pending->render());
        $this->assertSame('Confirmada: Torneo de Magic', $confirmed->subject);
    }

    public function test_values_are_never_html_or_markdown(): void
    {
        $this->save(RegistrationApprovedEditableMail::class, new MailContentDocument(
            subject: null,
            body: '<p>Torneo: <span data-type="mergeTag" data-id="tournament"></span></p>',
            signOff: null,
            mainButton: null,
            extraButtons: [],
            fingerprint: '',
        ));

        $mail = (new ParticipantConfirmedNotification(self::NAME, '<b>Liga</b> *uno*', null, false, null, self::SLUG))
            ->toMail($this->guest());

        $this->assertStringContainsString('Torneo: &lt;b&gt;Liga&lt;/b&gt; *uno*', (string) $mail->render());
        $this->assertStringContainsString('Torneo: <b>Liga</b> *uno*', $this->text($mail));
    }

    public function test_the_reminder_adds_the_text_before_the_button_and_keeps_the_guest_s_cancellation_line(): void
    {
        $this->save(TournamentReminderEditableMail::class, new MailContentDocument(
            subject: 'Mañana juegas, {{name}}',
            body: '<p>Llega 15 minutos antes.</p>',
            signOff: null,
            mainButton: null,
            extraButtons: [new MailButton('Cómo llegar', 'https://example.test/mapa')],
            fingerprint: '',
        ));

        $mail = $this->reminder(cancellationToken: self::TOKEN)->toMail($this->guest());
        $html = (string) $mail->render();

        $this->assertSame('Mañana juegas, John', $mail->subject);
        $this->assertLessThan(strpos($html, route('tournaments.show', self::SLUG)), strpos($html, 'Llega 15 minutos antes.'));
        $this->assertSame(route('tournaments.show', self::SLUG), $mail->actionUrl);
        $this->assertContains(__('tournaments::messages.emails.tournament_reminder.cancel', [
            'url' => route('tournaments.cancel-confirmation', self::TOKEN),
        ]), $mail->outroLines);
        $this->assertStringContainsString('href="https://example.test/mapa"', $html);
        $this->assertStringContainsString(__('tournaments::messages.emails.tournament_reminder.closing'), $html);
    }

    public function test_the_cancellation_is_only_text(): void
    {
        $this->save(TournamentCancelledEditableMail::class, new MailContentDocument(
            subject: 'Sin torneo el {{date}}',
            body: '<p>Te devolvemos la inscripción en una semana.</p>',
            signOff: 'Perdona las molestias',
            mainButton: null,
            extraButtons: [new MailButton('No sale', 'https://example.test/no')],
            fingerprint: '',
        ));

        $mail = (new TournamentCancelledNotification(self::NAME, self::TOURNAMENT, self::DATE))->toMail($this->guest());
        $html = (string) $mail->render();

        $this->assertSame('Sin torneo el 02/11/2026 20:00', $mail->subject);
        $this->assertContains('**'.__('tournaments::messages.emails.tournament_cancelled.event_date').':** '.self::DATE, $mail->introLines);
        $this->assertStringContainsString('Te devolvemos la inscripción en una semana.', $html);
        $this->assertStringNotContainsString(__('tournaments::messages.emails.tournament_cancelled.outro'), $html);
        $this->assertStringContainsString('Perdona las molestias', $html);
        $this->assertStringNotContainsString('https://example.test/no', $html);
        $this->assertNull($mail->toArray()['actionUrl']);
    }

    public function test_a_cancellation_without_a_date_fills_its_marker_with_nothing(): void
    {
        $this->save(TournamentCancelledEditableMail::class, new MailContentDocument(
            subject: null,
            body: '<p>Fecha:[<span data-type="mergeTag" data-id="date"></span>]</p>',
            signOff: null,
            mainButton: null,
            extraButtons: [],
            fingerprint: '',
        ));

        $html = (string) (new TournamentCancelledNotification(self::NAME, self::TOURNAMENT, null))->toMail($this->guest())->render();

        $this->assertStringContainsString('Fecha:[]', $html);
    }

    /**
     * @return array<string, array{class-string<EditableMailInterface>, string|null}>
     */
    public static function previews(): array
    {
        return [
            'received, account' => [RegistrationReceivedEditableMail::class, 'account'],
            'received, guest' => [RegistrationReceivedEditableMail::class, 'guest'],
            'confirmed, account' => [RegistrationConfirmedEditableMail::class, 'account'],
            'confirmed, guest' => [RegistrationConfirmedEditableMail::class, 'guest'],
            'approved' => [RegistrationApprovedEditableMail::class, null],
            'reminder, account' => [TournamentReminderEditableMail::class, 'account'],
            'reminder, guest' => [TournamentReminderEditableMail::class, 'guest'],
            'cancelled' => [TournamentCancelledEditableMail::class, null],
        ];
    }

    /**
     * @param  class-string<EditableMailInterface>  $class
     */
    #[DataProvider('previews')]
    public function test_preview_uses_sample_data_and_unsaved_content(string $class, ?string $variant): void
    {
        $mail = $this->app->make($class);

        $original = $mail->preview(null, $variant);
        $changed = $mail->preview(new MailContentDocument('Asunto sin guardar de {{name}}', null, null, null, [], ''), $variant);
        $html = (string) $original->render();

        $this->assertStringContainsString(__('tournaments::messages.emails.editable.sample.name'), $html);
        $this->assertStringContainsString(__('tournaments::messages.emails.editable.sample.tournament'), $html);
        $this->assertSame('Asunto sin guardar de '.__('tournaments::messages.emails.editable.sample.name'), $changed->subject);
        $this->assertNull($this->app->make(MailContentStoreInterface::class)->find($mail->key()));

        // The record's own information goes where it would, except in the cancellation
        $information = __('tournaments::messages.emails.editable.sample.participant_information');
        $class === TournamentCancelledEditableMail::class
            ? $this->assertStringNotContainsString($information, $html)
            : $this->assertStringContainsString($information, $html);
    }

    public function test_the_guest_preview_shows_the_cancellation_button(): void
    {
        $account = $this->app->make(RegistrationConfirmedEditableMail::class)->preview(null, 'account');
        $guest = $this->app->make(RegistrationConfirmedEditableMail::class)->preview(null, 'guest');

        $this->assertSame(__('tournaments::messages.emails.view_tournament'), $account->actionText);
        $this->assertSame(__('tournaments::messages.emails.registration_confirmed.cancel_link'), $guest->actionText);
    }

    public function test_the_sample_date_is_a_week_from_today_in_the_display_time_zone(): void
    {
        config()->set('app.display_timezone', 'Pacific/Kiritimati');
        $this->app->forgetInstance(TimezoneServiceInterface::class);
        // Already 2 March in the display zone (UTC+14), still 1 March in UTC
        $this->travelTo(CarbonImmutable::create(2026, 3, 1, 12, 0, 0, 'UTC'));

        $mail = $this->app->make(RegistrationApprovedEditableMail::class)->preview(null, null);

        $this->assertContains(__('tournaments::messages.emails.registration_confirmed.event_date', ['date' => '09/03/2026 18:00']), $mail->introLines);
    }

    /**
     * @param  class-string<EditableMailInterface>  $class
     */
    #[DataProvider('mails')]
    public function test_defaults_are_the_mail_s_own_text(string $class, string $key, bool $extraButtons): void
    {
        $mail = $this->app->make($class);
        $emails = 'tournaments::messages.emails';

        [$subject, $body, $signOff] = match ($key) {
            'tournaments.registration_received' => [
                __("{$emails}.registration_pending.subject", ['tournament' => '{{tournament}}']),
                '',
                '',
            ],
            'tournaments.registration_confirmed' => [
                __("{$emails}.registration_confirmed.subject", ['tournament' => '{{tournament}}']),
                '',
                __("{$emails}.registration_confirmed.closing"),
            ],
            'tournaments.registration_approved' => [
                __("{$emails}.participant_confirmed.subject", ['tournament' => '{{tournament}}']),
                '',
                __("{$emails}.registration_confirmed.closing"),
            ],
            'tournaments.reminder' => [
                __("{$emails}.tournament_reminder.subject", ['tournament' => '{{tournament}}', 'date' => '{{date}}']),
                '',
                __("{$emails}.tournament_reminder.closing"),
            ],
            'tournaments.tournament_cancelled' => [
                __("{$emails}.tournament_cancelled.subject", ['tournament' => '{{tournament}}']),
                '<p>'.e(__("{$emails}.tournament_cancelled.outro")).'</p>',
                '',
            ],
            default => throw new InvalidArgumentException("Unknown mail {$key}"),
        };

        $this->assertSame($subject, $mail->defaultSubject());
        $this->assertSame($body, $mail->defaultBody());
        $this->assertSame($signOff, $mail->defaultSignOff());
        $this->assertNull($mail->defaultMainButton());
    }

    /**
     * @param  class-string<EditableMailInterface>  $class
     */
    #[DataProvider('mails')]
    public function test_placeholders_name_what_the_mail_knows(string $class, string $key, bool $extraButtons): void
    {
        $placeholders = [];
        foreach ($this->app->make($class)->placeholders() as $placeholder) {
            $placeholders[$placeholder->name] = $placeholder;
        }

        $this->assertSame(['name', 'tournament', 'date', 'tournament_url'], array_keys($placeholders));
        $this->assertTrue($placeholders['tournament_url']->isLink);
        $this->assertFalse($placeholders['tournament_url']->mayBeEmpty);
        // Only the reminder always knows the date: the others may lack the event
        $this->assertSame($key !== 'tournaments.reminder', $placeholders['date']->mayBeEmpty);
        $this->assertFalse($placeholders['name']->mayBeEmpty);
        $this->assertFalse($placeholders['tournament']->mayBeEmpty);
    }

    /**
     * @param  class-string<EditableMailInterface>  $class
     */
    #[DataProvider('mails')]
    public function test_variants_only_where_a_guest_s_mail_differs(string $class, string $key, bool $extraButtons): void
    {
        $variants = array_keys($this->app->make($class)->variants());

        $this->assertSame(
            in_array($key, ['tournaments.registration_received', 'tournaments.registration_confirmed', 'tournaments.reminder'], true) ? ['account', 'guest'] : [],
            $variants,
        );
    }

    public function test_the_tournament_link_falls_back_to_the_list_for_a_mail_queued_before_it_existed(): void
    {
        $this->save(RegistrationConfirmedEditableMail::class, new MailContentDocument(null, null, null, null, [new MailButton('Torneos', '{{tournament_url}}')], ''));

        $mail = $this->registered(slug: null)->toMail($this->guest());

        $this->assertStringContainsString('href="'.route('tournaments.index').'"', (string) $mail->render());
    }

    /**
     * The notification as sent now and the mail as the module wrote it before it became editable.
     *
     * @return array{ParticipantRegisteredToParticipant|ParticipantConfirmedNotification|TournamentReminderNotification|TournamentCancelledNotification, MailMessage}
     */
    private function sentAndBefore(string $mail): array
    {
        return match ($mail) {
            'registered-account' => [$this->registered(), $this->registeredBefore()],
            'registered-guest' => [$this->registered(cancellationToken: self::TOKEN), $this->registeredBefore(cancellationToken: self::TOKEN)],
            'registered-full' => [
                $this->registered(eventDate: self::DATE, notes: 'Mesa 4', requiresCheckIn: true),
                $this->registeredBefore(eventDate: self::DATE, notes: 'Mesa 4', requiresCheckIn: true),
            ],
            'registered-pending' => [
                $this->registered(eventDate: self::DATE, awaitingApproval: true, requiresCheckIn: true),
                $this->registeredBefore(eventDate: self::DATE, awaitingApproval: true, requiresCheckIn: true),
            ],
            'registered-no-slug' => [$this->registered(slug: null), $this->registeredBefore(slug: null)],
            'approved' => [
                new ParticipantConfirmedNotification(self::NAME, self::TOURNAMENT, null, false, null, self::SLUG),
                $this->approvedBefore(null, null, false),
            ],
            'approved-full' => [
                new ParticipantConfirmedNotification(self::NAME, self::TOURNAMENT, self::DATE, true, 20, self::SLUG, 'Mesa 4', true),
                $this->approvedBefore(self::DATE, 'Mesa 4', true),
            ],
            'reminder-account' => [$this->reminder(), $this->reminderBefore(null, false)],
            'reminder-guest' => [
                $this->reminder(cancellationToken: self::TOKEN, requiresCheckIn: true),
                $this->reminderBefore(self::TOKEN, true),
            ],
            'cancelled' => [new TournamentCancelledNotification(self::NAME, self::TOURNAMENT, self::DATE), $this->cancelledBefore(self::DATE)],
            'cancelled-no-date' => [new TournamentCancelledNotification(self::NAME, self::TOURNAMENT, null), $this->cancelledBefore(null)],
            default => throw new InvalidArgumentException("Unknown mail {$mail}"),
        };
    }

    private function registered(
        ?string $eventDate = null,
        ?string $cancellationToken = null,
        ?string $slug = self::SLUG,
        ?string $notes = null,
        bool $awaitingApproval = false,
        bool $requiresCheckIn = false,
    ): ParticipantRegisteredToParticipant {
        return new ParticipantRegisteredToParticipant(
            self::TOURNAMENT, self::NAME, $eventDate, $requiresCheckIn, 20, $cancellationToken, $slug, $notes, $awaitingApproval, true,
        );
    }

    private function reminder(?string $cancellationToken = null, bool $requiresCheckIn = false): TournamentReminderNotification
    {
        return new TournamentReminderNotification(self::NAME, self::TOURNAMENT, self::SLUG, self::DATE, $requiresCheckIn, 20, $cancellationToken, false);
    }

    /**
     * ParticipantRegisteredToParticipant::toMail() as it was before tournaments#212.
     */
    private function registeredBefore(
        ?string $eventDate = null,
        ?string $cancellationToken = null,
        ?string $slug = self::SLUG,
        ?string $notes = null,
        bool $awaitingApproval = false,
        bool $requiresCheckIn = false,
    ): MailMessage {
        $texts = $awaitingApproval ? 'registration_pending' : 'registration_confirmed';
        $message = (new MailMessage)
            ->subject(__("tournaments::messages.emails.{$texts}.subject", ['tournament' => self::TOURNAMENT]))
            ->greeting(__('tournaments::messages.emails.registration_confirmed.greeting', ['name' => self::NAME]))
            ->line(__("tournaments::messages.emails.{$texts}.body", ['tournament' => self::TOURNAMENT]));

        if ($notes !== null) {
            $message->line('**'.__('tournaments::messages.emails.organisation_notes').':** '.$notes);
        }

        if ($eventDate !== null) {
            $message->line(__('tournaments::messages.emails.registration_confirmed.event_date', ['date' => $eventDate]));
        }

        if ($requiresCheckIn && ! $awaitingApproval) {
            $message->line(CheckInReminderLine::for(20, true, $slug));
        }

        $tournamentUrl = $slug !== null ? route('tournaments.show', $slug) : null;

        if ($cancellationToken !== null) {
            $message->line(__('tournaments::messages.emails.registration_confirmed.cancel_intro'))
                ->action(__('tournaments::messages.emails.registration_confirmed.cancel_link'), route('tournaments.cancel-confirmation', $cancellationToken));

            if ($tournamentUrl !== null) {
                $message->line(__('tournaments::messages.emails.view_tournament_line', ['url' => $tournamentUrl]));
            }
        } elseif ($tournamentUrl !== null) {
            $message->action(__('tournaments::messages.emails.view_tournament'), $tournamentUrl);
        }

        $message->line(__('tournaments::messages.emails.registration_confirmed.gdpr_notice'));

        return $awaitingApproval ? $message : $message->line(__('tournaments::messages.emails.registration_confirmed.closing'));
    }

    /**
     * ParticipantConfirmedNotification::toMail() as it was before tournaments#212.
     */
    private function approvedBefore(?string $eventDate, ?string $notes, bool $requiresCheckIn): MailMessage
    {
        $message = (new MailMessage)
            ->subject(__('tournaments::messages.emails.participant_confirmed.subject', ['tournament' => self::TOURNAMENT]))
            ->greeting(__('tournaments::messages.emails.participant_confirmed.greeting', ['name' => self::NAME]))
            ->line(__('tournaments::messages.emails.participant_confirmed.intro', ['tournament' => self::TOURNAMENT]));

        if ($notes !== null) {
            $message->line('**'.__('tournaments::messages.emails.organisation_notes').':** '.$notes);
        }

        if ($eventDate !== null) {
            $message->line(__('tournaments::messages.emails.registration_confirmed.event_date', ['date' => $eventDate]));
        }

        if ($requiresCheckIn) {
            $message->line(CheckInReminderLine::for(20, true, self::SLUG));
        }

        return $message
            ->action(__('tournaments::messages.emails.view_tournament'), route('tournaments.show', self::SLUG))
            ->line(__('tournaments::messages.emails.registration_confirmed.closing'));
    }

    /**
     * TournamentReminderNotification::toMail() as it was before tournaments#212.
     */
    private function reminderBefore(?string $cancellationToken, bool $requiresCheckIn): MailMessage
    {
        $message = (new MailMessage)
            ->subject(__('tournaments::messages.emails.tournament_reminder.subject', ['tournament' => self::TOURNAMENT, 'date' => self::DATE]))
            ->greeting(__('tournaments::messages.emails.tournament_reminder.greeting', ['name' => self::NAME]))
            ->line(__('tournaments::messages.emails.tournament_reminder.intro', ['tournament' => self::TOURNAMENT, 'date' => self::DATE]));

        if ($requiresCheckIn) {
            $message->line(CheckInReminderLine::for(20, false, self::SLUG));
        }

        $message->action(__('tournaments::messages.emails.view_tournament'), route('tournaments.show', self::SLUG));

        if ($cancellationToken !== null) {
            $message->line(__('tournaments::messages.emails.tournament_reminder.cancel', [
                'url' => route('tournaments.cancel-confirmation', $cancellationToken),
            ]));
        }

        return $message->line(__('tournaments::messages.emails.tournament_reminder.closing'));
    }

    /**
     * TournamentCancelledNotification::toMail() as it was before tournaments#212.
     */
    private function cancelledBefore(?string $eventDate): MailMessage
    {
        $message = (new MailMessage)
            ->subject(__('tournaments::messages.emails.tournament_cancelled.subject', ['tournament' => self::TOURNAMENT]))
            ->greeting(__('tournaments::messages.emails.tournament_cancelled.greeting', ['name' => self::NAME]))
            ->line(__('tournaments::messages.emails.tournament_cancelled.intro', ['tournament' => self::TOURNAMENT]));

        if ($eventDate !== null) {
            $message->line('**'.__('tournaments::messages.emails.tournament_cancelled.event_date').':** '.$eventDate);
        }

        return $message->line(__('tournaments::messages.emails.tournament_cancelled.outro'));
    }

    private function guest(): AnonymousNotifiable
    {
        return new AnonymousNotifiable('john.doe@example.com', self::NAME);
    }

    /**
     * @param  class-string<EditableMailInterface>  $class
     */
    private function save(string $class, MailContentDocument $document): void
    {
        $this->app->make(MailContentStoreInterface::class)->save($this->app->make($class)->key(), $document);
    }

    private function text(MailMessage $mail): string
    {
        return (string) $this->app->make(Markdown::class)->renderText((string) $mail->markdown, $mail->data());
    }
}
