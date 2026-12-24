<?php

declare(strict_types=1);

namespace Modules\Tournaments\Domain\Events;

use DateTimeImmutable;

final readonly class ParticipantWithdrawn
{
    public function __construct(
        public string $participantId,
        public string $tournamentId,
        public ?string $userId,
        public ?string $participantEmail,
        public ?string $participantName,
        public DateTimeImmutable $occurredAt,
    ) {}

    public static function create(
        string $participantId,
        string $tournamentId,
        ?string $userId,
        ?string $participantEmail = null,
        ?string $participantName = null,
    ): self {
        return new self(
            participantId: $participantId,
            tournamentId: $tournamentId,
            userId: $userId,
            participantEmail: $participantEmail,
            participantName: $participantName,
            occurredAt: new DateTimeImmutable,
        );
    }

    /**
     * Of an account that is gone (tournaments#252). With no address, so only the organization is told and
     * nobody writes to the person, nor reads their email.
     */
    public static function ofGoneAccount(string $participantId, string $tournamentId, ?string $userId, string $participantName): self
    {
        return new self(
            participantId: $participantId,
            tournamentId: $tournamentId,
            userId: $userId,
            participantEmail: '',
            participantName: $participantName,
            occurredAt: new DateTimeImmutable,
        );
    }
}
