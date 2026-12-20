<?php

declare(strict_types=1);

namespace Modules\Tournaments\Notifications;

use App\Application\Mail\Contracts\HasMailCategory;
use App\Application\Mail\Contracts\HasMailSubject;
use App\Application\SiteNotifications\Contracts\HasSiteNotification;
use App\Application\SiteNotifications\DTOs\SiteNotificationDTO;
use App\Notifications\Support\EscapesMarkdown;
use Closure;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Messages\MailMessage;
use Illuminate\Notifications\Notification;
use Modules\Tournaments\Application\DTOs\Response\TournamentResponseDTO;
use Modules\Tournaments\Notifications\Concerns\NoticesTournamentOnTheSite;
use Modules\Tournaments\TournamentsServiceProvider;

final class ParticipantWithdrawnToParticipant extends Notification implements HasMailCategory, HasMailSubject, HasSiteNotification, ShouldQueue
{
    use NoticesTournamentOnTheSite;
    use Queueable;

    public function __construct(
        private readonly string $participantName,
        private readonly string $tournamentName,
        private readonly ?string $eventDate,
        private readonly ?string $tournamentSlug = null,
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
        $message = (new MailMessage)
            ->subject(__('tournaments::messages.emails.withdrawal_confirmed.subject', [
                'tournament' => $this->tournamentName,
            ]))
            ->greeting(__('tournaments::messages.emails.withdrawal_confirmed.greeting', [
                'name' => EscapesMarkdown::escape($this->participantName),
            ]))
            ->line(__('tournaments::messages.emails.withdrawal_confirmed.intro'))
            ->line(__('tournaments::messages.emails.withdrawal_confirmed.details'));

        $message->line(LiteralLine::of(fn (Closure $value): string => '**'.__('tournaments::messages.emails.withdrawal_confirmed.tournament_name').':** '.$value($this->tournamentName)));

        if ($this->eventDate !== null) {
            $message->line('**'.__('tournaments::messages.emails.withdrawal_confirmed.event_date').':** '.$this->eventDate);
        }

        // ?? like isset(): a notification queued before this property existed comes back without
        // it, and reading an uninitialized property directly throws
        $tournamentSlug = $this->tournamentSlug ?? null;

        if ($tournamentSlug !== null) {
            $message->action(__('tournaments::messages.emails.view_tournament'), route('tournaments.show', $tournamentSlug));
        }

        return $message;
    }

    public function toSiteNotification(object $notifiable): ?SiteNotificationDTO
    {
        $tournament = $this->visibleTournamentFor($notifiable);

        if (! $tournament instanceof TournamentResponseDTO) {
            return null;
        }

        return new SiteNotificationDTO(
            title: __('tournaments::messages.site.withdrawn', ['tournament' => $this->tournamentName]),
            url: $this->tournamentPath($tournament),
            icon: 'trophy',
        );
    }
}
