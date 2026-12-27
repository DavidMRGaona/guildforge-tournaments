<?php

declare(strict_types=1);

namespace Modules\Tournaments\Listeners;

use App\Application\Services\TimezoneServiceInterface;
use App\Infrastructure\Authorization\Services\PermissionHolderFinder;
use App\Infrastructure\Persistence\Eloquent\Models\EventModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Modules\Tournaments\Application\Services\UserDataProviderInterface;
use Modules\Tournaments\Domain\Entities\Participant;
use Modules\Tournaments\Domain\Entities\Tournament;
use Modules\Tournaments\Domain\Events\ParticipantWithdrawn;
use Modules\Tournaments\Domain\Repositories\ParticipantRepositoryInterface;
use Modules\Tournaments\Domain\Repositories\TournamentRepositoryInterface;
use Modules\Tournaments\Domain\ValueObjects\ParticipantId;
use Modules\Tournaments\Domain\ValueObjects\TournamentId;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\TournamentModel;
use Modules\Tournaments\Listeners\Concerns\MailsParticipants;
use Modules\Tournaments\Listeners\Concerns\NamesParticipantsToTheAddress;
use Modules\Tournaments\Listeners\Concerns\NoticesTournamentManagers;
use Modules\Tournaments\Notifications\AnonymousNotifiable;
use Modules\Tournaments\Notifications\ParticipantWithdrawnToOrganizer;
use Modules\Tournaments\Notifications\ParticipantWithdrawnToParticipant;
use Modules\Tournaments\Notifications\TournamentManagementNotification;

final readonly class SendParticipantWithdrawnEmail
{
    use MailsParticipants;
    use NamesParticipantsToTheAddress;
    use NoticesTournamentManagers;

    public function __construct(
        private TournamentRepositoryInterface $tournamentRepository,
        private ParticipantRepositoryInterface $participantRepository,
        private UserDataProviderInterface $userDataProvider,
        private PermissionHolderFinder $managers,
    ) {}

    public function handle(ParticipantWithdrawn $event): void
    {
        $tournament = $this->tournamentRepository->find(TournamentId::fromString($event->tournamentId));
        if (! $tournament instanceof Tournament) {
            return;
        }

        $participant = $this->participantRepository->find(ParticipantId::fromString($event->participantId));
        if (! $participant instanceof Participant) {
            return;
        }

        // Get participant info (prefer from event, fallback to entity)
        $participantName = $event->participantName ?? $this->getParticipantName($event, $participant);
        $participantEmail = $event->participantEmail ?? $this->getParticipantEmail($event, $participant);

        // Get event date for the email
        $eventDate = $this->getEventDate($event->tournamentId);

        // Send confirmation to participant if we have their email
        if ($participantEmail !== '') {
            $participantNotifiable = $this->accountOrAddress($event->userId, $participantEmail, $participantName);
            $participantNotifiable->notify(new ParticipantWithdrawnToParticipant(
                participantName: $participantName,
                tournamentName: $tournament->name(),
                eventDate: $eventDate,
                tournamentSlug: $tournament->slug(),
                tournamentId: $event->tournamentId,
            ));
        }

        // Send to organizer
        $remainingCount = $this->participantRepository->countActiveByTournament($event->tournamentId);
        $organizerEmail = $tournament->notificationEmail();
        if ($organizerEmail !== '') {
            $organizerNotifiable = new AnonymousNotifiable($organizerEmail);
            $organizerNotifiable->notify(new ParticipantWithdrawnToOrganizer(
                tournamentName: $tournament->name(),
                participantName: $this->nameForTheAddress($event->userId, $participantName),
                participantEmail: $participantEmail,
                remainingParticipants: $remainingCount,
            ));
        }

        $this->noticeManagers(new TournamentManagementNotification(
            kind: TournamentManagementNotification::WITHDRAWN,
            tournamentId: $event->tournamentId,
            tournamentName: $tournament->name(),
            actorName: $participantName,
            actorId: $event->userId,
            body: __('tournaments::messages.emails.withdrawal.remaining', ['count' => $remainingCount]),
            participantId: $event->participantId,
        ));
    }

    private function getParticipantName(
        ParticipantWithdrawn $event,
        Participant $participant
    ): string {
        if ($event->userId !== null) {
            $userInfo = $this->userDataProvider->getUserInfo($event->userId);

            return $userInfo['name'] ?? __('tournaments::messages.participants.unknown');
        }

        return $participant->guestName() ?? __('tournaments::messages.participants.unknown');
    }

    private function getParticipantEmail(
        ParticipantWithdrawn $event,
        Participant $participant
    ): string {
        if ($participant->guestEmail() !== null) {
            return $participant->guestEmail();
        }

        if ($event->userId !== null) {
            $user = UserModel::find($event->userId);

            return $user->email ?? '';
        }

        return '';
    }

    private function getEventDate(string $tournamentId): ?string
    {
        $tournamentModel = TournamentModel::query()
            ->where('id', $tournamentId)
            ->first(['event_id']);

        if ($tournamentModel === null) {
            return null;
        }

        $event = EventModel::query()
            ->where('id', $tournamentModel->event_id)
            ->first(['start_date']);

        if ($event === null) {
            return null;
        }

        return app(TimezoneServiceInterface::class)->format($event->start_date);
    }
}
