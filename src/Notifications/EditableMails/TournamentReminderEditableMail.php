<?php

declare(strict_types=1);

namespace Modules\Tournaments\Notifications\EditableMails;

use App\Domain\Mail\Content\MailContentDocument;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Modules\Tournaments\Notifications\TournamentReminderNotification;

/**
 * The reminder before the tournament starts. It has no general line of its own, so the
 * association's text only adds, before the button; a guest keeps the cancellation line.
 */
final readonly class TournamentReminderEditableMail extends TournamentEditableMail
{
    public const string KEY = 'tournaments.reminder';

    public function key(): string
    {
        return self::KEY;
    }

    public function defaultSubject(): string
    {
        return __('tournaments::messages.emails.tournament_reminder.subject', ['tournament' => '{{tournament}}', 'date' => '{{date}}']);
    }

    public function defaultBody(): string
    {
        return '';
    }

    public function defaultSignOff(): string
    {
        return __('tournaments::messages.emails.tournament_reminder.closing');
    }

    protected function guestMailDiffers(): bool
    {
        return true;
    }

    protected function dateMayBeEmpty(): bool
    {
        return false;
    }

    public function preview(?MailContentDocument $document, ?string $variant): MailMessage
    {
        return TournamentReminderNotification::preview($document, guest: $variant === 'guest')->toMail(new AnonymousNotifiable);
    }
}
