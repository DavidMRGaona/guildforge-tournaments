<?php

declare(strict_types=1);

namespace Modules\Tournaments\Notifications\EditableMails;

use App\Domain\Mail\Content\MailContentDocument;
use Illuminate\Notifications\AnonymousNotifiable;
use Illuminate\Notifications\Messages\MailMessage;
use Modules\Tournaments\Notifications\ParticipantRegisteredToParticipant;

/**
 * The registration mail while the organizers have to approve it: «Inscripción recibida». A mail of
 * its own, since it says something else than a registration already confirmed.
 * It has no general line of its own: the association's text only adds, before the button, and
 * the privacy notice after it is a legal line that always stays.
 */
final readonly class RegistrationReceivedEditableMail extends TournamentEditableMail
{
    public const string KEY = 'tournaments.registration_received';

    public function key(): string
    {
        return self::KEY;
    }

    public function defaultSubject(): string
    {
        return __('tournaments::messages.emails.registration_pending.subject', ['tournament' => '{{tournament}}']);
    }

    public function defaultBody(): string
    {
        return '';
    }

    public function defaultSignOff(): string
    {
        return '';
    }

    protected function guestMailDiffers(): bool
    {
        return true;
    }

    public function preview(?MailContentDocument $document, ?string $variant): MailMessage
    {
        return ParticipantRegisteredToParticipant::preview($document, guest: $variant === 'guest', awaitingApproval: true)
            ->toMail(new AnonymousNotifiable);
    }
}
