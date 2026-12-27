<?php

declare(strict_types=1);

namespace Modules\Tournaments\Notifications;

use App\Application\Mail\Contracts\HasMailCategory;
use App\Application\Mail\Contracts\HasMailSubject;
use App\Application\SiteNotifications\Contracts\HasSiteNotification;
use App\Application\SiteNotifications\DTOs\SiteNotificationDTO;
use App\Domain\Mail\Content\MailContentDocument;
use App\Notifications\Support\EditableMailMessage;
use App\Notifications\Support\LiteralMailLine;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Modules\Tournaments\Application\DTOs\Response\TournamentResponseDTO;
use Modules\Tournaments\Infrastructure\Legal\PrivacyPolicyLink;
use Modules\Tournaments\Notifications\Concerns\BuildsEditableTournamentMail;
use Modules\Tournaments\Notifications\Concerns\NoticesTournamentOnTheSite;
use Modules\Tournaments\Notifications\EditableMails\RegistrationConfirmedEditableMail;
use Modules\Tournaments\Notifications\EditableMails\RegistrationReceivedEditableMail;
use Modules\Tournaments\Notifications\EditableMails\TournamentMailSample;
use Modules\Tournaments\TournamentsServiceProvider;

final class ParticipantRegisteredToParticipant extends Notification implements HasMailCategory, HasMailSubject, HasSiteNotification, ShouldQueue
{
    use BuildsEditableTournamentMail;
    use NoticesTournamentOnTheSite;
    use Queueable;

    public function __construct(
        private readonly string $tournamentName,
        private readonly string $participantName,
        private readonly ?string $eventDate,
        private readonly bool $requiresCheckIn,
        private readonly ?int $checkInStartsBefore,
        private readonly ?string $cancellationToken = null,
        private readonly ?string $tournamentSlug = null,
        private readonly ?string $notes = null,
        private readonly ?bool $awaitingApproval = null,
        private readonly ?bool $selfCheckInAllowed = null,
        private readonly ?string $tournamentId = null,
    ) {}

    public function mailCategory(): string
    {
        return TournamentsServiceProvider::MAIL_REGISTRATIONS;
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return ['mail', HasSiteNotification::CHANNEL];
    }

    public function toMail(object $notifiable): MailMessage
    {
        // ?? like isset(): a notification queued before these properties existed comes back
        // without them, and reading an uninitialized property directly throws
        $notes = $this->notes ?? null;
        $awaitingApproval = $this->awaitingApproval ?? false;
        $tournamentSlug = $this->tournamentSlug ?? null;

        // Until the organisation approves it, the registration is only received: a mail of its own in the panel
        $texts = $awaitingApproval ? 'registration_pending' : 'registration_confirmed';
        $content = $this->editableContent(
            $awaitingApproval ? RegistrationReceivedEditableMail::KEY : RegistrationConfirmedEditableMail::KEY,
            $this->tournamentValues($this->eventDate, $tournamentSlug),
        );

        $message = EditableMailMessage::subject(new MailMessage, $content, __("tournaments::messages.emails.{$texts}.subject", [
            'tournament' => $this->tournamentName,
        ]));

        LiteralMailLine::greeting($message, 'tournaments::messages.emails.registration_confirmed.greeting', ['name' => $this->participantName])
            ->line(LiteralMailLine::translated("tournaments::messages.emails.{$texts}.body", [
                'tournament' => $this->tournamentName,
            ]));

        if ($notes !== null && $notes !== '') {
            $message->line(LiteralMailLine::labelled(__('tournaments::messages.emails.organisation_notes'), $notes));
        }

        if ($this->eventDate !== null) {
            $message->line(__('tournaments::messages.emails.registration_confirmed.event_date', [
                'date' => $this->eventDate,
            ]));
        }

        // The approval email reminds them of the check-in
        if ($this->requiresCheckIn && ! $awaitingApproval) {
            $message->line(CheckInReminderLine::for($this->checkInStartsBefore, $this->selfCheckInAllowed ?? null, $tournamentSlug));
        }

        $this->addParticipantInformation($message);

        // No general line of its own: the association's text only adds, before the button
        EditableMailMessage::body($message, $content, static fn (MailMessage $mail): MailMessage => $mail);

        $tournamentUrl = $tournamentSlug !== null ? route('tournaments.show', $tournamentSlug) : null;

        // Guests get the cancellation button; accounts manage it from the tournament page
        if ($this->cancellationToken !== null) {
            $message->line(__('tournaments::messages.emails.registration_confirmed.cancel_intro'))
                ->action(
                    __('tournaments::messages.emails.registration_confirmed.cancel_link'),
                    route('tournaments.cancel-confirmation', $this->cancellationToken),
                );

            if ($tournamentUrl !== null) {
                $message->line(__('tournaments::messages.emails.view_tournament_line', ['url' => $tournamentUrl]));
            }
        } elseif ($tournamentUrl !== null) {
            $message->action(__('tournaments::messages.emails.view_tournament'), $tournamentUrl);
        }

        EditableMailMessage::extraButtons($message, $content);

        // A legal notice, never a slot: the association's text cannot take it away. It names the privacy policy
        // only while there is one to read when the mail goes out
        $message->line(app(PrivacyPolicyLink::class)->url() !== null
            ? __('tournaments::messages.emails.registration_confirmed.gdpr_notice')
            : __('tournaments::messages.emails.registration_confirmed.data_use'));

        return EditableMailMessage::signOff($message, $content, static fn (MailMessage $mail): MailMessage => $awaitingApproval
            ? $mail
            : $mail->line(__('tournaments::messages.emails.registration_confirmed.closing')));
    }

    /**
     * The mail as the panel's preview shows it: a sample tournament and this unsaved content.
     */
    public static function preview(?MailContentDocument $document, bool $guest, bool $awaitingApproval): self
    {
        $sample = TournamentMailSample::make();

        return (new self(
            tournamentName: $sample->tournament,
            participantName: $sample->name,
            eventDate: $sample->date,
            requiresCheckIn: true,
            checkInStartsBefore: TournamentMailSample::CHECK_IN_MINUTES,
            cancellationToken: $guest ? TournamentMailSample::CANCELLATION_TOKEN : null,
            tournamentSlug: TournamentMailSample::SLUG,
            awaitingApproval: $awaitingApproval,
            selfCheckInAllowed: true,
        ))->previewing($document);
    }

    public function toSiteNotification(object $notifiable): ?SiteNotificationDTO
    {
        $tournament = $this->visibleTournamentFor($notifiable);

        if (! $tournament instanceof TournamentResponseDTO) {
            return null;
        }

        return new SiteNotificationDTO(
            title: __('tournaments::messages.site.registered', ['tournament' => $this->tournamentName]),
            url: $this->tournamentPath($tournament),
            icon: 'user-plus',
        );
    }
}
