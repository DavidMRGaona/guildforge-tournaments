<?php

declare(strict_types=1);

namespace Modules\Tournaments\Domain\Entities;

use DateTimeImmutable;
use Modules\Tournaments\Domain\Enums\GuestConfirmationMode;
use Modules\Tournaments\Domain\Enums\ParticipantStatus;
use Modules\Tournaments\Domain\Exceptions\InvalidStateTransitionException;
use Modules\Tournaments\Domain\ValueObjects\ParticipantId;

final class Participant
{
    public function __construct(
        private readonly ParticipantId $id,
        private readonly string $tournamentId,
        private ParticipantStatus $status,
        private ?string $userId = null,
        private ?string $guestName = null,
        private ?string $guestEmail = null,
        private ?string $cancellationToken = null,
        private ?int $seed = null,
        private bool $hasReceivedBye = false,
        private readonly ?DateTimeImmutable $registeredAt = null,
        private ?DateTimeImmutable $checkedInAt = null,
        private readonly ?DateTimeImmutable $createdAt = null,
        private readonly ?DateTimeImmutable $updatedAt = null,
        private ?DateTimeImmutable $emailConfirmedAt = null,
        private ?DateTimeImmutable $confirmationExpiresAt = null,
        private ?string $confirmationToken = null,
        private ?DateTimeImmutable $confirmationSentAt = null,
        private ?GuestConfirmationMode $confirmationMode = null,
        private ?string $fingerprint = null,
        private readonly bool $countedElsewhere = false,
    ) {}

    public function id(): ParticipantId
    {
        return $this->id;
    }

    public function tournamentId(): string
    {
        return $this->tournamentId;
    }

    public function userId(): ?string
    {
        return $this->userId;
    }

    public function guestName(): ?string
    {
        return $this->guestName;
    }

    public function guestEmail(): ?string
    {
        return $this->guestEmail;
    }

    public function cancellationToken(): ?string
    {
        return $this->cancellationToken;
    }

    /**
     * Set the cancellation token for guest participants.
     */
    public function setCancellationToken(string $token): void
    {
        $this->cancellationToken = $token;
    }

    public function status(): ParticipantStatus
    {
        return $this->status;
    }

    public function seed(): ?int
    {
        return $this->seed;
    }

    public function hasReceivedBye(): bool
    {
        return $this->hasReceivedBye;
    }

    public function registeredAt(): ?DateTimeImmutable
    {
        return $this->registeredAt;
    }

    public function checkedInAt(): ?DateTimeImmutable
    {
        return $this->checkedInAt;
    }

    public function createdAt(): ?DateTimeImmutable
    {
        return $this->createdAt;
    }

    public function updatedAt(): ?DateTimeImmutable
    {
        return $this->updatedAt;
    }

    public function emailConfirmedAt(): ?DateTimeImmutable
    {
        return $this->emailConfirmedAt;
    }

    public function confirmationExpiresAt(): ?DateTimeImmutable
    {
        return $this->confirmationExpiresAt;
    }

    public function confirmationToken(): ?string
    {
        return $this->confirmationToken;
    }

    public function confirmationSentAt(): ?DateTimeImmutable
    {
        return $this->confirmationSentAt;
    }

    public function confirmationMode(): ?GuestConfirmationMode
    {
        return $this->confirmationMode;
    }

    public function fingerprint(): ?string
    {
        return $this->fingerprint;
    }

    /**
     * Whether an erased guest still counts in the attendance of the event through another registration.
     * The tournament's own figures count them all the same.
     */
    public function countedElsewhere(): bool
    {
        return $this->countedElsewhere;
    }

    /**
     * Check if this is a guest participant (no user account).
     */
    public function isGuest(): bool
    {
        return $this->userId === null;
    }

    /**
     * Get the display name for the participant.
     * For guests, returns the guest name. For users, returns null (name comes from User model).
     */
    public function displayName(): ?string
    {
        return $this->isGuest() ? $this->guestName : null;
    }

    /**
     * Check if the participant is in an active state.
     */
    public function isActive(): bool
    {
        return $this->status->isActive();
    }

    /**
     * A guest who can be reached by email: no account, and an email they confirmed that is a
     * valid address (an invalid one would make a whole list of recipients fail).
     */
    public function isReachableGuest(): bool
    {
        return $this->isGuest()
            && $this->emailConfirmedAt instanceof DateTimeImmutable
            && filter_var((string) $this->guestEmail, FILTER_VALIDATE_EMAIL) !== false;
    }

    /**
     * A guest whose registration is vouched for and who cannot be written to: the organisation added
     * them with only a name or a mistyped address, or their data was erased once their retention
     * period was over. They only count. One who never followed the link sent to them is not one.
     */
    public function isUnreachableGuest(): bool
    {
        return $this->isGuest()
            && $this->emailConfirmedAt instanceof DateTimeImmutable
            && ! $this->isReachableGuest();
    }

    /**
     * How to name a guest to others: the name they gave, else their email.
     */
    public function guestNameOrEmail(): string
    {
        $name = trim((string) $this->guestName);

        return $name !== '' ? $name : (string) $this->guestEmail;
    }

    /**
     * A guest whose registration is active but whose email is not confirmed yet.
     */
    public function isAwaitingEmailConfirmation(): bool
    {
        return $this->isGuest() && $this->isActive() && ! $this->emailConfirmedAt instanceof DateTimeImmutable;
    }

    /**
     * Whether the registration counts against the tournament's capacity.
     */
    public function holdsSeat(): bool
    {
        if (! $this->isActive()) {
            return false;
        }

        return ! $this->isAwaitingEmailConfirmation() || $this->confirmationMode !== GuestConfirmationMode::Wait;
    }

    /**
     * Begin (or restart) the email confirmation of a guest registration.
     */
    public function startEmailConfirmation(
        string $token,
        GuestConfirmationMode $mode,
        ?DateTimeImmutable $expiresAt,
        DateTimeImmutable $sentAt,
    ): void {
        $this->confirmationToken = $token;
        $this->confirmationMode = $mode;
        $this->confirmationExpiresAt = $expiresAt;
        $this->confirmationSentAt = $sentAt;
        $this->emailConfirmedAt = null;
    }

    public function markConfirmationSent(DateTimeImmutable $at): void
    {
        $this->confirmationSentAt = $at;
    }

    /**
     * Mark the guest's email as confirmed. The token is kept so a reused link can say it was already confirmed.
     *
     * @return bool false (and no change) when it was already confirmed
     */
    public function markEmailConfirmed(DateTimeImmutable $at): bool
    {
        if ($this->emailConfirmedAt instanceof DateTimeImmutable) {
            return false;
        }

        $this->emailConfirmedAt = $at;
        $this->confirmationExpiresAt = null;

        return true;
    }

    /**
     * Let the unconfirmed registration lapse.
     *
     * @throws InvalidStateTransitionException
     */
    public function expire(): void
    {
        $this->transitionTo(ParticipantStatus::Expired);
        $this->confirmationExpiresAt = null;
    }

    /**
     * Turn the guest registration into the one of a signed-in user.
     */
    public function claimForUser(string $userId, DateTimeImmutable $now): void
    {
        $this->userId = $userId;
        $this->guestName = null;
        $this->guestEmail = null;
        $this->cancellationToken = null;
        $this->confirmationToken = null;
        $this->confirmationExpiresAt = null;
        $this->emailConfirmedAt ??= $now;
    }

    /**
     * Carry an active guest registration of the account's email over to this ended (withdrawn)
     * registration of the account, since there is one row per user and tournament: its status,
     * check-in and confirmation state come along, its links do not.
     *
     * @throws InvalidStateTransitionException
     */
    public function takeOverGuestRegistration(Participant $guest, DateTimeImmutable $now): void
    {
        if (! $this->status->canTransitionTo(ParticipantStatus::Registered) || $this->isGuest() || ! $guest->isGuest() || ! $guest->isActive()) {
            throw InvalidStateTransitionException::participant(
                $this->id->value,
                $this->status->value,
                $guest->status->value
            );
        }

        $this->status = $guest->status;
        $this->checkedInAt = $guest->checkedInAt;
        $this->emailConfirmedAt = $guest->emailConfirmedAt ?? $now;
        $this->confirmationMode = $guest->confirmationMode;
        $this->confirmationSentAt = $guest->confirmationSentAt;
        $this->confirmationToken = null;
        $this->confirmationExpiresAt = null;
        $this->cancellationToken = null;
    }

    /**
     * End a guest registration taken over by the account of its email: withdrawn, with no links left.
     *
     * @throws InvalidStateTransitionException
     */
    public function handOverToAccount(): void
    {
        $this->transitionTo(ParticipantStatus::Withdrawn);
        $this->cancellationToken = null;
        $this->confirmationToken = null;
        $this->confirmationExpiresAt = null;
    }

    /**
     * A guest signing up again after their registration ended gives their name anew.
     */
    public function renameGuest(string $name): void
    {
        $this->guestName = $name;
    }

    public function recordFingerprint(?string $fingerprint): void
    {
        $this->fingerprint = $fingerprint;
    }

    /**
     * Check if the participant can play matches.
     */
    public function canPlay(): bool
    {
        return $this->status->canPlay();
    }

    /**
     * Confirm the participant's registration.
     *
     * @throws InvalidStateTransitionException
     */
    public function confirm(): void
    {
        $this->transitionTo(ParticipantStatus::Confirmed);
    }

    /**
     * Check in the participant.
     *
     * @throws InvalidStateTransitionException
     */
    public function checkIn(): void
    {
        $this->transitionTo(ParticipantStatus::CheckedIn);
        $this->checkedInAt = new DateTimeImmutable;
    }

    /**
     * Check in the participant from the panel: the organisation may skip confirming a registered one.
     *
     * @throws InvalidStateTransitionException
     */
    public function checkInByOrganization(DateTimeImmutable $at): void
    {
        if (! in_array($this->status, [ParticipantStatus::Registered, ParticipantStatus::Confirmed], true)) {
            throw InvalidStateTransitionException::participant(
                $this->id->value,
                $this->status->value,
                ParticipantStatus::CheckedIn->value
            );
        }

        $this->status = ParticipantStatus::CheckedIn;
        $this->checkedInAt = $at;
    }

    /**
     * Withdraw the participant.
     *
     * @throws InvalidStateTransitionException
     */
    public function withdraw(): void
    {
        $this->transitionTo(ParticipantStatus::Withdrawn);
    }

    /**
     * Disqualify the participant.
     *
     * @throws InvalidStateTransitionException
     */
    public function disqualify(): void
    {
        $this->transitionTo(ParticipantStatus::Disqualified);
    }

    /**
     * Disqualify the participant from the panel: the organisation may disqualify any active registration.
     *
     * @throws InvalidStateTransitionException
     */
    public function disqualifyByOrganization(): void
    {
        if (! $this->isActive()) {
            throw InvalidStateTransitionException::participant(
                $this->id->value,
                $this->status->value,
                ParticipantStatus::Disqualified->value
            );
        }

        $this->status = ParticipantStatus::Disqualified;
    }

    /**
     * Reactivate a withdrawn or expired participant.
     *
     * @throws InvalidStateTransitionException
     */
    public function reactivate(): void
    {
        $this->transitionTo(ParticipantStatus::Registered);
        $this->checkedInAt = null;
    }

    /**
     * Mark that the participant has received a bye.
     */
    public function markByeReceived(): void
    {
        $this->hasReceivedBye = true;
    }

    /**
     * Set the participant's seed.
     */
    public function setSeed(int $seed): void
    {
        $this->seed = $seed;
    }

    /**
     * Transition to a new status with validation.
     *
     * @throws InvalidStateTransitionException
     */
    private function transitionTo(ParticipantStatus $newStatus): void
    {
        if (! $this->status->canTransitionTo($newStatus)) {
            throw InvalidStateTransitionException::participant(
                $this->id->value,
                $this->status->value,
                $newStatus->value
            );
        }

        $this->status = $newStatus;
    }
}
