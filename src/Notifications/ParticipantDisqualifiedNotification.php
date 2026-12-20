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

final class ParticipantDisqualifiedNotification extends Notification implements HasMailCategory, HasMailSubject, HasSiteNotification, ShouldQueue
{
    use NoticesTournamentOnTheSite;
    use Queueable;

    public function __construct(
        private readonly string $participantName,
        private readonly string $tournamentName,
        private readonly ?string $reason = null,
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
            ->subject(__('tournaments::messages.emails.participant_disqualified.subject', [
                'tournament' => $this->tournamentName,
            ]))
            ->greeting(__('tournaments::messages.emails.participant_disqualified.greeting', [
                'name' => EscapesMarkdown::escape($this->participantName),
            ]))
            ->line(LiteralLine::of(fn (Closure $value): string => __('tournaments::messages.emails.participant_disqualified.intro', [
                'tournament' => $value($this->tournamentName),
            ])));

        $reason = $this->reason;
        if ($reason !== null && $reason !== '') {
            $message->line(LiteralLine::of(static fn (Closure $value): string => '**'.__('tournaments::messages.emails.participant_disqualified.reason').':** '.$value($reason)));
        }

        return $message->line(__('tournaments::messages.emails.participant_disqualified.outro'));
    }

    public function toSiteNotification(object $notifiable): ?SiteNotificationDTO
    {
        $tournament = $this->visibleTournamentFor($notifiable);

        if (! $tournament instanceof TournamentResponseDTO) {
            return null;
        }

        return new SiteNotificationDTO(
            title: __('tournaments::messages.site.disqualified', ['tournament' => $this->tournamentName]),
            url: $this->tournamentPath($tournament),
            body: $this->reason === null || $this->reason === '' ? null : $this->reason,
            icon: 'trophy',
        );
    }
}
