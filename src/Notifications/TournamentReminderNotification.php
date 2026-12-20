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
use Closure;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Modules\Tournaments\Application\DTOs\Response\TournamentResponseDTO;
use Modules\Tournaments\Http\CheckInWindow;
use Modules\Tournaments\Notifications\Concerns\BuildsEditableTournamentMail;
use Modules\Tournaments\Notifications\Concerns\NoticesTournamentOnTheSite;
use Modules\Tournaments\Notifications\EditableMails\TournamentMailSample;
use Modules\Tournaments\Notifications\EditableMails\TournamentReminderEditableMail;
use Modules\Tournaments\TournamentsServiceProvider;

final class TournamentReminderNotification extends Notification implements HasMailCategory, HasMailSubject, HasSiteNotification, ShouldQueue
{
    use BuildsEditableTournamentMail;
    use NoticesTournamentOnTheSite;
    use Queueable;

    public function __construct(
        private readonly string $participantName,
        private readonly string $tournamentName,
        private readonly string $tournamentSlug,
        private readonly string $eventDate,
        private readonly bool $requiresCheckIn,
        private readonly ?int $checkInStartsBefore,
        private readonly ?string $cancellationToken = null,
        private readonly ?bool $selfCheckInAllowed = null,
        private readonly ?string $tournamentId = null,
    ) {}

    public function mailCategory(): string
    {
        return TournamentsServiceProvider::MAIL_REMINDERS;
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
            TournamentReminderEditableMail::KEY,
            $this->tournamentValues($this->eventDate, $this->tournamentSlug),
        );

        $message = EditableMailMessage::subject(new MailMessage, $content, __('tournaments::messages.emails.tournament_reminder.subject', [
            'tournament' => $this->tournamentName,
            'date' => $this->eventDate,
        ]));

        LiteralMailLine::greeting($message, 'tournaments::messages.emails.tournament_reminder.greeting', ['name' => $this->participantName])
            ->line(LiteralMailLine::of(fn (Closure $literal): string => __('tournaments::messages.emails.tournament_reminder.intro', [
                'tournament' => $literal($this->tournamentName),
                'date' => $this->eventDate,
            ])));

        if ($this->requiresCheckIn) {
            // ?? like isset(): a notification queued before the property existed comes back without it
            $message->line(CheckInReminderLine::for($this->checkInStartsBefore, $this->selfCheckInAllowed ?? null, $this->tournamentSlug));
        }

        $this->addParticipantInformation($message);

        // No general line of its own: the association's text only adds, before the button
        EditableMailMessage::body($message, $content, static fn (MailMessage $mail): MailMessage => $mail);
        $message->action(
            __('tournaments::messages.emails.view_tournament'),
            route('tournaments.show', $this->tournamentSlug),
        );
        EditableMailMessage::extraButtons($message, $content);

        if ($this->cancellationToken !== null) {
            $message->line(__('tournaments::messages.emails.tournament_reminder.cancel', [
                'url' => route('tournaments.cancel-confirmation', $this->cancellationToken),
            ]));
        }

        return EditableMailMessage::signOff($message, $content, static fn (MailMessage $mail): MailMessage => $mail
            ->line(__('tournaments::messages.emails.tournament_reminder.closing')));
    }

    /**
     * The mail as the panel's preview shows it: a sample tournament and this unsaved content.
     */
    public static function preview(?MailContentDocument $document, bool $guest): self
    {
        $sample = TournamentMailSample::make();

        return (new self(
            participantName: $sample->name,
            tournamentName: $sample->tournament,
            tournamentSlug: TournamentMailSample::SLUG,
            eventDate: $sample->date,
            requiresCheckIn: true,
            checkInStartsBefore: TournamentMailSample::CHECK_IN_MINUTES,
            cancellationToken: $guest ? TournamentMailSample::CANCELLATION_TOKEN : null,
            selfCheckInAllowed: true,
        ))->previewing($document);
    }

    public function toSiteNotification(object $notifiable): ?SiteNotificationDTO
    {
        $tournament = $this->visibleTournamentFor($notifiable);

        if (! $tournament instanceof TournamentResponseDTO) {
            return null;
        }

        // Straight to the check-in when people can do it themselves and it is open right now
        $checkInIsOpen = $this->requiresCheckIn
            && app(CheckInWindow::class)->calculate($tournament, $tournament->eventStartsAt)['status'] === 'open';

        return new SiteNotificationDTO(
            title: __('tournaments::messages.site.reminder', ['tournament' => $this->tournamentName, 'date' => $this->eventDate]),
            url: $checkInIsOpen
                ? route('tournaments.check-in.show', $tournament->slug, absolute: false)
                : $this->tournamentPath($tournament),
            body: $checkInIsOpen ? (string) __('tournaments::messages.site.check_in_open') : null,
            icon: 'calendar-check',
        );
    }
}
