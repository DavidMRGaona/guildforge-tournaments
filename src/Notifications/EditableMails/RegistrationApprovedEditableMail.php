<?php

declare(strict_types=1);

namespace Modules\Tournaments\Notifications\EditableMails;

use App\Domain\Mail\Content\MailContentDocument;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Modules\Tournaments\Notifications\ParticipantConfirmedNotification;

/**
 * The mail when the organizers approve a registration: «Inscripción aprobada». It has no general
 * line of its own, so the association's text only adds, before the button.
 */
final readonly class RegistrationApprovedEditableMail extends TournamentEditableMail
{
    public const string KEY = 'tournaments.registration_approved';

    public function key(): string
    {
        return self::KEY;
    }

    public function defaultSubject(): string
    {
        return __('tournaments::messages.emails.participant_confirmed.subject', ['tournament' => '{{tournament}}']);
    }

    public function defaultBody(): string
    {
        return '';
    }

    public function defaultSignOff(): string
    {
        return __('tournaments::messages.emails.registration_confirmed.closing');
    }

    public function preview(?MailContentDocument $document, ?string $variant): MailMessage
    {
        return ParticipantConfirmedNotification::preview($document)->toMail(new AnonymousNotifiable);
    }
}
