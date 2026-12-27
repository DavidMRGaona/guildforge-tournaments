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
use Modules\Tournaments\Domain\Enums\ParticipantStatus;
use Modules\Tournaments\Domain\Events\ParticipantRegistered;
use Modules\Tournaments\Domain\Repositories\ParticipantRepositoryInterface;
use Modules\Tournaments\Domain\Repositories\TournamentRepositoryInterface;
use Modules\Tournaments\Domain\ValueObjects\ParticipantId;
use Modules\Tournaments\Domain\ValueObjects\TournamentId;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\TournamentModel;
use Modules\Tournaments\Listeners\Concerns\MailsParticipants;
use Modules\Tournaments\Listeners\Concerns\NamesParticipantsToTheAddress;
use Modules\Tournaments\Listeners\Concerns\NoticesTournamentManagers;
use Modules\Tournaments\Notifications\AnonymousNotifiable;
use Modules\Tournaments\Notifications\ParticipantRegisteredToOrganizer;
use Modules\Tournaments\Notifications\ParticipantRegisteredToParticipant;
use Modules\Tournaments\Notifications\TournamentManagementNotification;

final readonly class SendParticipantRegisteredEmails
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

    public function handle(ParticipantRegistered $event): void
    {
        $tournament = $this->tournamentRepository->find(TournamentId::fromString($event->tournamentId));
        if (! $tournament instanceof Tournament) {
            return;
        }

        $participant = $this->participantRepository->find(ParticipantId::fromString($event->participantId));
        if (! $participant instanceof Participant) {
            return;
        }

        // Get participant info
        $participantName = $this->getParticipantName($event);
        $participantEmail = $this->getParticipantEmail($event);

        if ($participantEmail === null) {
            return;
        }

        // Get event date for the email
        $eventDate = $this->getEventDate($event->tournamentId);

        // Send to participant (include cancellation token for guests)
        $participantNotifiable = $this->accountOrAddress($event->userId, $participantEmail, $participantName);
        $participantNotifiable->notify(new ParticipantRegisteredToParticipant(
            tournamentName: $tournament->name(),
            participantName: $participantName,
            eventDate: $eventDate,
            requiresCheckIn: $tournament->requiresCheckIn(),
            checkInStartsBefore: $tournament->checkInStartsBefore(),
            cancellationToken: $event->isGuest ? $event->cancellationToken : null,
            tournamentSlug: $tournament->slug(),
            notes: $event->notes,
            awaitingApproval: $tournament->requiresManualConfirmation() && $participant->status() === ParticipantStatus::Registered,
            selfCheckInAllowed: $tournament->selfCheckInAllowed(),
            tournamentId: $event->tournamentId,
        ));

        // Tell the organization, unless the registration is not news to them (added from the panel)
        if (! $event->notifyOrganizer) {
            return;
        }

        $currentCount = $this->participantRepository->countActiveByTournament($event->tournamentId);

        $organizerEmail = $tournament->notificationEmail();
        if ($organizerEmail !== '') {
            $organizerNotifiable = new AnonymousNotifiable($organizerEmail);
            $organizerNotifiable->notify(new ParticipantRegisteredToOrganizer(
                tournamentName: $tournament->name(),
                participantName: $this->nameForTheAddress($event->userId, $participantName),
                participantEmail: $participantEmail,
                isGuest: $event->isGuest,
                currentParticipantCount: $currentCount,
                maxParticipants: $tournament->maxParticipants(),
            ));
        }

        $this->noticeManagers(new TournamentManagementNotification(
            kind: TournamentManagementNotification::REGISTERED,
            tournamentId: $event->tournamentId,
            tournamentName: $tournament->name(),
            actorName: $participantName,
            actorId: $event->userId,
            body: $tournament->maxParticipants() !== null
                ? __('tournaments::messages.emails.new_registration.capacity', ['current' => $currentCount, 'max' => $tournament->maxParticipants()])
                : __('tournaments::messages.emails.new_registration.participants', ['count' => $currentCount]),
            participantId: $event->participantId,
        ));
    }

    private function getParticipantName(ParticipantRegistered $event): string
    {
        if ($event->userId !== null) {
            $userInfo = $this->userDataProvider->getUserInfo($event->userId);

            return $userInfo['name'] ?? __('tournaments::messages.participants.unknown');
        }

        $participant = $this->participantRepository->find(ParticipantId::fromString($event->participantId));

        return $participant?->guestName() ?? __('tournaments::messages.participants.unknown');
    }

    private function getParticipantEmail(ParticipantRegistered $event): ?string
    {
        if ($event->guestEmail !== null) {
            return $event->guestEmail;
        }

        if ($event->userId !== null) {
            $user = UserModel::find($event->userId);

            return $user?->email;
        }

        return null;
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
