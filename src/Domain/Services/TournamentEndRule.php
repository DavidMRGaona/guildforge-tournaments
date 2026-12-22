<?php

declare(strict_types=1);

namespace Modules\Tournaments\Domain\Services;

use DateTimeImmutable;
use Modules\Tournaments\Domain\Enums\TournamentStatus;

/**
 * When a tournament ended, for the periods that count from the end of an activity or its
 * cancellation:
 *
 * - finished: the moment it was closed;
 * - cancelled: the moment it was cancelled. One cancelled before that date was kept counts from
 *   its last change, which is never earlier than the cancellation;
 * - never closed (nothing closes a tournament on its own): the end of its event, or the last round
 *   or result when it went on being played after it, whichever comes later.
 *
 * Null when nothing tells: a tournament that has not ended is never past a period.
 */
final class TournamentEndRule
{
    public function endedAt(
        TournamentStatus $status,
        ?DateTimeImmutable $completedAt,
        ?DateTimeImmutable $cancelledAt,
        ?DateTimeImmutable $updatedAt,
        ?DateTimeImmutable $eventEndsAt,
        ?DateTimeImmutable $lastPlayedAt,
    ): ?DateTimeImmutable {
        if ($status === TournamentStatus::Cancelled) {
            return $cancelledAt ?? $updatedAt;
        }

        if ($status === TournamentStatus::Finished && $completedAt instanceof DateTimeImmutable) {
            return $completedAt;
        }

        // Without its event nothing says it is over, however long ago it was last played
        return $eventEndsAt instanceof DateTimeImmutable ? max($eventEndsAt, $lastPlayedAt ?? $eventEndsAt) : null;
    }
}
