<?php

declare(strict_types=1);

namespace Modules\Tournaments\Notifications\EditableMails;

use App\Domain\Mail\Content\MailContentDocument;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Modules\Tournaments\Notifications\TournamentCancelledNotification;

/**
 * The mail when the organizers cancel the tournament, only text: it has no buttons.
 */
final readonly class TournamentCancelledEditableMail extends TournamentEditableMail
{
    public const string KEY = 'tournaments.tournament_cancelled';

    public function key(): string
    {
        return self::KEY;
    }

    public function defaultSubject(): string
    {
        return __('tournaments::messages.emails.tournament_cancelled.subject', ['tournament' => '{{tournament}}']);
    }

    public function defaultBody(): string
    {
        return $this->paragraph('tournament_cancelled.outro');
    }

    public function defaultSignOff(): string
    {
        return '';
    }

    protected function offersButtons(): bool
    {
        return false;
    }

    public function preview(?MailContentDocument $document, ?string $variant): MailMessage
    {
        return TournamentCancelledNotification::preview($document)->toMail(new AnonymousNotifiable);
    }
}
