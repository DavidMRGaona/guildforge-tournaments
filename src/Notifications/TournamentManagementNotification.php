<?php

declare(strict_types=1);

namespace Modules\Tournaments\Notifications;

use App\Application\Authorization\Services\AuthorizationServiceInterface;
use App\Application\Mail\Contracts\HasMailCategory;
use App\Application\Mail\Contracts\HasMailSubject;
use App\Application\Mail\DTOs\MailSubjectDTO;
use App\Application\SiteNotifications\Contracts\HasSiteNotification;
use App\Application\SiteNotifications\DTOs\SiteNotificationDTO;
use App\Application\SiteNotifications\DTOs\SiteNotificationGroupDTO;
use App\Domain\PersonalData\ValueObjects\PersonReference;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Bus\Queueable;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Notifications\Notification;
use Modules\Tournaments\Application\DTOs\Response\TournamentResponseDTO;
use Modules\Tournaments\Application\Services\TournamentQueryServiceInterface;
use Modules\Tournaments\Filament\Resources\TournamentResource;
use Modules\Tournaments\Infrastructure\PersonalData\NamedParticipants;
use Modules\Tournaments\TournamentsServiceProvider;

/**
 * What the accounts that manage a tournament see in the bell, on top of the mail to the
 * tournament's address: a registration or a withdrawal (to whoever manages participants) and a
 * disputed result (to whoever records results). Bell only: the address already gets the mail.
 *
 * Whether the account still holds the permission, and where the notice leads, is decided when it
 * is delivered: the tab of the panel when the account can open the tournament there, its public
 * page otherwise, and nothing for a draft it cannot open.
 *
 * So is whom it names, since their data may have been erased while it waited. A registration or a
 * withdrawal is about that person alone and is not kept without them. A dispute still has to be
 * decided, so it arrives without their name.
 */
final class TournamentManagementNotification extends Notification implements HasMailCategory, HasMailSubject, HasSiteNotification, ShouldQueue
{
    use Queueable;

    public const string REGISTERED = 'registered';

    public const string WITHDRAWN = 'withdrawn';

    public const string DISPUTED = 'disputed';

    public const string SUBJECT_TYPE = 'tournaments.tournament';

    private const string PANEL_PERMISSION = 'admin.access';

    private const string EDIT_PERMISSION = 'tournaments:tournaments.update';

    /** Position of each tab in TournamentResource::getRelations(), as the panel reads it from `?relation=`. */
    private const string PARTICIPANTS_TAB = '0';

    private const string MATCHES_TAB = '2';

    /**
     * @param  self::REGISTERED|self::WITHDRAWN|self::DISPUTED  $kind
     * @param  string|null  $body  A short line already written (the places taken, the disputed result).
     * @param  string|null  $participantId  The registration of the actor. Null in a notice queued before it was kept.
     * @param  string|null  $winnerParticipantId  The registration of whoever the disputed result says won, named in the body. Null in a draw.
     * @param  string|null  $winnerId  The account of the winner, if they have one.
     */
    public function __construct(
        private readonly string $kind,
        private readonly string $tournamentId,
        private readonly string $tournamentName,
        private readonly string $actorName,
        private readonly ?string $actorId,
        private readonly ?string $body = null,
        private readonly ?string $participantId = null,
        private readonly ?string $winnerParticipantId = null,
        private readonly ?string $winnerId = null,
    ) {}

    /**
     * The permission that makes someone a recipient of this kind of notice.
     */
    public static function permissionFor(string $kind): string
    {
        return $kind === self::DISPUTED
            ? 'tournaments:tournaments.report_results'
            : 'tournaments:tournaments.manage_participants';
    }

    public function permission(): string
    {
        return self::permissionFor($this->kind);
    }

    public function mailCategory(): string
    {
        return TournamentsServiceProvider::MAIL_MANAGEMENT;
    }

    public function mailSubject(): MailSubjectDTO
    {
        return new MailSubjectDTO(self::SUBJECT_TYPE, $this->tournamentId, $this->tournamentName, 'tournaments::mail.subjects.tournament');
    }

    /**
     * @return array<int, string>
     */
    public function via(object $notifiable): array
    {
        return [HasSiteNotification::CHANNEL];
    }

    public function toSiteNotification(object $notifiable): ?SiteNotificationDTO
    {
        if (! $notifiable instanceof UserModel) {
            return null;
        }

        $authorization = app(AuthorizationServiceInterface::class);

        if (! $authorization->can($notifiable, $this->permission())) {
            return null;
        }

        $tournament = app(TournamentQueryServiceInterface::class)->find($this->tournamentId);

        if (! $tournament instanceof TournamentResponseDTO) {
            return null;
        }

        $url = $this->pathFor($notifiable, $tournament, $authorization);

        if ($url === null) {
            return null;
        }

        $participants = $this->kind !== self::DISPUTED;
        $named = app(NamedParticipants::class);
        // ?? like isset(): a notification queued before these properties existed comes back without them
        $participantId = $this->participantId ?? null;
        $winnerParticipantId = $this->winnerParticipantId ?? null;
        // Without the registration only an account can be told, and the core looks at the account
        $actorIsSomebody = $participantId === null ? $this->actorId !== null : $named->isSomebody($participantId);

        if ($participants && ! $actorIsSomebody) {
            return null;
        }

        $winnerIsSomebody = $winnerParticipantId !== null && $named->isSomebody($winnerParticipantId);
        // A dispute that does not know who disputes it cannot know whether its result names anybody
        $keepsBody = $participants || $winnerIsSomebody || ($winnerParticipantId === null && $participantId !== null);

        return new SiteNotificationDTO(
            title: __('tournaments::messages.site.management.'.$this->kind, [
                'name' => $actorIsSomebody ? $this->actorName : __('tournaments::messages.participants.unknown'),
                'tournament' => $this->tournamentName,
            ]),
            url: $url,
            body: $keepsBody ? $this->body : null,
            icon: $participants ? 'users' : 'swords',
            // Apart from the notices the same person gets as a player of the tournament
            groupKey: self::SUBJECT_TYPE.':'.$tournament->id.':'.($participants ? 'participants' : 'results'),
            // A text that no longer names them has no actor either, or the core would drop the notice
            actorId: $actorIsSomebody ? $this->actorId : null,
            groupedTitle: fn (SiteNotificationGroupDTO $group): string => trans_choice(
                $participants ? 'tournaments::messages.site.management.participants_grouped' : 'tournaments::messages.site.management.disputes_grouped',
                $group->count,
                ['count' => $group->count, 'tournament' => $this->tournamentName],
            ),
            namedPeople: [
                ...($actorIsSomebody && $participantId !== null ? [NamedParticipants::reference($participantId)] : []),
                ...($winnerIsSomebody ? [NamedParticipants::reference($winnerParticipantId), PersonReference::account($this->winnerId ?? null)] : []),
            ],
        );
    }

    /**
     * Relative, so the bell never carries an address. Null when the account could open neither
     * the tournament in the panel nor its public page (a draft).
     */
    private function pathFor(UserModel $user, TournamentResponseDTO $tournament, AuthorizationServiceInterface $authorization): ?string
    {
        if ($authorization->can($user, self::PANEL_PERMISSION) && $authorization->can($user, self::EDIT_PERMISSION)) {
            return TournamentResource::getUrl('edit', [
                'record' => $tournament->id,
                'relation' => $this->kind === self::DISPUTED ? self::MATCHES_TAB : self::PARTICIPANTS_TAB,
            ], isAbsolute: false);
        }

        return $tournament->isDraft() ? null : route('tournaments.show', $tournament->slug, absolute: false);
    }
}
