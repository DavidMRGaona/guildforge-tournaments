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
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\TournamentModel;
use Modules\Tournaments\Notifications\Concerns\BuildsEditableTournamentMail;
use Modules\Tournaments\Notifications\Concerns\NoticesTournamentOnTheSite;
use Modules\Tournaments\Notifications\EditableMails\TournamentCancelledEditableMail;
use Modules\Tournaments\Notifications\EditableMails\TournamentMailSample;
use Modules\Tournaments\TournamentsServiceProvider;

final class TournamentCancelledNotification extends Notification implements HasMailCategory, HasMailSubject, HasSiteNotification, ShouldQueue
{
    use BuildsEditableTournamentMail;
    use NoticesTournamentOnTheSite;
    use Queueable;

    public function __construct(
        private readonly string $participantName,
        private readonly string $tournamentName,
        private readonly ?string $eventDate,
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
        // The tournament's link is offered with the others, although this mail has no buttons
        $content = $this->editableContent(TournamentCancelledEditableMail::KEY, $this->tournamentValues($this->eventDate, $this->tournamentSlug()));

        $message = EditableMailMessage::subject(new MailMessage, $content, __('tournaments::messages.emails.tournament_cancelled.subject', [
            'tournament' => $this->tournamentName,
        ]))
            ->greeting(__('tournaments::messages.emails.tournament_cancelled.greeting', [
                'name' => EscapesMarkdown::escape($this->participantName),
            ]))
            ->line(LiteralLine::of(fn (Closure $value): string => __('tournaments::messages.emails.tournament_cancelled.intro', [
                'tournament' => $value($this->tournamentName),
            ])));

        if ($this->eventDate !== null) {
            $message->line('**'.__('tournaments::messages.emails.tournament_cancelled.event_date').':** '.$this->eventDate);
        }

        // Only text: the association's text in place of the closing line it replaces, and a sign-off
        EditableMailMessage::body($message, $content, static fn (MailMessage $mail): MailMessage => $mail
            ->line(__('tournaments::messages.emails.tournament_cancelled.outro')));

        return EditableMailMessage::signOff($message, $content, static fn (MailMessage $mail): MailMessage => $mail);
    }

    /**
     * The mail as the panel's preview shows it: a sample tournament and this unsaved content.
     */
    public static function preview(?MailContentDocument $document): self
    {
        $sample = TournamentMailSample::make();

        return (new self($sample->name, $sample->tournament, $sample->date))->previewing($document);
    }

    /**
     * The tournament's address for its placeholder, read now: a cancelled tournament keeps its page.
     * Null (the list of tournaments) for a notification queued before it knew the tournament.
     */
    private function tournamentSlug(): ?string
    {
        if ($this->previewing) {
            return TournamentMailSample::SLUG;
        }

        // ?? like isset(): a notification queued before this property existed comes back without it
        $tournamentId = $this->tournamentId ?? null;

        $slug = $tournamentId === null ? null : TournamentModel::query()->whereKey($tournamentId)->value('slug');

        return is_string($slug) ? $slug : null;
    }

    public function toSiteNotification(object $notifiable): ?SiteNotificationDTO
    {
        $tournament = $this->visibleTournamentFor($notifiable);

        if (! $tournament instanceof TournamentResponseDTO) {
            return null;
        }

        return new SiteNotificationDTO(
            title: __('tournaments::messages.site.cancelled', ['tournament' => $this->tournamentName]),
            url: $this->tournamentPath($tournament),
            icon: 'trophy',
        );
    }
}
