<?php

declare(strict_types=1);

namespace Modules\Tournaments\Application\DTOs\Response;

use App\Application\Services\TimezoneServiceInterface;
use DateTimeImmutable;
use Modules\Tournaments\Domain\Entities\Participant;
use Modules\Tournaments\Domain\Enums\ParticipantStatus;

final readonly class ParticipantResponseDTO
{
    public function __construct(
        public string $id,
        public string $tournamentId,
        public ?string $userId,
        public ?string $userName,
        public ?string $userEmail,
        public ?string $guestName,
        public ?string $guestEmail,
        public ParticipantStatus $status,
        public ?int $seed,
        public bool $hasReceivedBye,
        public DateTimeImmutable $registeredAt,
        public ?DateTimeImmutable $checkedInAt,
        public bool $claimedGuestRegistration = false,
    ) {}

    public static function fromEntity(
        Participant $participant,
        ?string $userName = null,
        ?string $userEmail = null,
        bool $claimedGuestRegistration = false,
    ): self {
        return new self(
            id: $participant->id()->value,
            tournamentId: $participant->tournamentId(),
            userId: $participant->userId(),
            userName: $userName,
            userEmail: $userEmail,
            guestName: $participant->guestName(),
            guestEmail: $participant->guestEmail(),
            status: $participant->status(),
            seed: $participant->seed(),
            hasReceivedBye: $participant->hasReceivedBye(),
            registeredAt: $participant->registeredAt() ?? new DateTimeImmutable,
            checkedInAt: $participant->checkedInAt(),
            claimedGuestRegistration: $claimedGuestRegistration,
        );
    }

    public function isGuest(): bool
    {
        return $this->userId === null;
    }

    public function displayName(): string
    {
        // An account that was deleted has no name any more
        return $this->userName ?? $this->guestName ?? __('tournaments::messages.participants.unknown');
    }

    public function isCheckedIn(): bool
    {
        return $this->checkedInAt instanceof DateTimeImmutable;
    }

    /**
     * @return array<string, mixed>
     */
    public function toArray(): array
    {
        $timezone = app(TimezoneServiceInterface::class);

        return [
            'id' => $this->id,
            'tournament_id' => $this->tournamentId,
            'user_id' => $this->userId,
            'user_name' => $this->userName,
            'user_email' => $this->userEmail,
            'guest_name' => $this->guestName,
            'guest_email' => $this->guestEmail,
            'status' => $this->status->value,
            'status_label' => $this->status->label(),
            'seed' => $this->seed,
            'has_received_bye' => $this->hasReceivedBye,
            'registered_at' => (string) $timezone->iso($this->registeredAt),
            'checked_in_at' => $timezone->iso($this->checkedInAt),
            'display_name' => $this->displayName(),
            'is_guest' => $this->isGuest(),
            'is_checked_in' => $this->isCheckedIn(),
            'claimed_guest_registration' => $this->claimedGuestRegistration,
        ];
    }

    /**
     * What a public page may show of any participant: neither the emails nor whose account it is.
     *
     * @return array<string, mixed>
     */
    public function toPublicArray(): array
    {
        $data = $this->toArray();
        unset($data['user_id'], $data['user_name'], $data['user_email'], $data['guest_email']);

        return $data;
    }
}
