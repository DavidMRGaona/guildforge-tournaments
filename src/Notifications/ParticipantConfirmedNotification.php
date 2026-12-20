<?php

declare(strict_types=1);

namespace Modules\Tournaments\Notifications;

use App\Application\Mail\Contracts\HasMailCategory;
use App\Application\Mail\Contracts\HasMailSubject;
use App\Application\SiteNotifications\Contracts\HasSiteNotification;
use App\Application\SiteNotifications\DTOs\SiteNotificationDTO;
use App\Domain\Mail\Content\MailContentDocument;
use App\Notifications\Support\EditableMailMessage;
use App\Notifications\Support\EscapesMarkdown;
use Closure;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Modules\Tournaments\Application\DTOs\Response\TournamentResponseDTO;
use Modules\Tournaments\Notifications\Concerns\BuildsEditableTournamentMail;
use Modules\Tournaments\Notifications\Concerns\NoticesTournamentOnTheSite;
use Modules\Tournaments\Notifications\EditableMails\RegistrationApprovedEditableMail;
use Modules\Tournaments\Notifications\EditableMails\TournamentMailSample;
use Modules\Tournaments\TournamentsServiceProvider;

final class ParticipantConfirmedNotification extends Notification implements HasMailCategory, HasMailSubject, HasSiteNotification, ShouldQueue
{
    use BuildsEditableTournamentMail;
    use NoticesTournamentOnTheSite;
    use Queueable;

    public function __construct(
        private readonly string $participantName,
        private readonly string $tournamentName,
        private readonly ?string $eventDate,
        private readonly bool $requiresCheckIn,
        private readonly ?int $checkInStartsBefore,
        private readonly string $tournamentSlug,
        private readonly ?string $notes = null,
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
        $content = $this->editableContent(
            RegistrationApprovedEditableMail::KEY,
            $this->tournamentValues($this->eventDate, $this->tournamentSlug),
        );

        $message = EditableMailMessage::subject(new MailMessage, $content, __('tournaments::messages.emails.participant_confirmed.subject', [
            'tournament' => $this->tournamentName,
        ]))
            ->greeting(__('tournaments::messages.emails.participant_confirmed.greeting', [
                'name' => EscapesMarkdown::escape($this->participantName),
            ]))
            ->line(LiteralLine::of(fn (Closure $value): string => __('tournaments::messages.emails.participant_confirmed.intro', [
                'tournament' => $value($this->tournamentName),
            ])));

        $notes = $this->notes;
        if ($notes !== null && $notes !== '') {
            $message->line(LiteralLine::of(static fn (Closure $value): string => '**'.__('tournaments::messages.emails.organisation_notes').':** '.$value($notes)));
        }

        if ($this->eventDate !== null) {
            $message->line(__('tournaments::messages.emails.registration_confirmed.event_date', [
                'date' => $this->eventDate,
            ]));
        }

        if ($this->requiresCheckIn) {
            // ?? like isset(): a notification queued before the property existed comes back without it
            $message->line(CheckInReminderLine::for($this->checkInStartsBefore, $this->selfCheckInAllowed ?? null, $this->tournamentSlug));
        }

        $this->addParticipantInformation($message);

        // No general line of its own: the association's text only adds, before the button
        EditableMailMessage::body($message, $content, static fn (MailMessage $mail): MailMessage => $mail);
        $message->action(__('tournaments::messages.emails.view_tournament'), route('tournaments.show', $this->tournamentSlug));
        EditableMailMessage::extraButtons($message, $content);

        return EditableMailMessage::signOff($message, $content, static fn (MailMessage $mail): MailMessage => $mail
            ->line(__('tournaments::messages.emails.registration_confirmed.closing')));
    }

    /**
     * The mail as the panel's preview shows it: a sample tournament and this unsaved content.
     */
    public static function preview(?MailContentDocument $document): self
    {
        $sample = TournamentMailSample::make();

        return (new self(
            participantName: $sample->name,
            tournamentName: $sample->tournament,
            eventDate: $sample->date,
            requiresCheckIn: true,
            checkInStartsBefore: TournamentMailSample::CHECK_IN_MINUTES,
            tournamentSlug: TournamentMailSample::SLUG,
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
            title: __('tournaments::messages.site.confirmed', ['tournament' => $this->tournamentName]),
            url: $this->tournamentPath($tournament),
            icon: 'trophy',
        );
    }
}
