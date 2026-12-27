<?php

declare(strict_types=1);

namespace Modules\Tournaments\Listeners\Concerns;

use Modules\Tournaments\Domain\Entities\Participant;
use Modules\Tournaments\Domain\Enums\MatchResult;

/**
 * Names and results for the match mails and notices, as people wrote them: the mails keep them text
 * (LiteralMailLine). Needs a UserDataProviderInterface in $this->users.
 */
trait DescribesMatches
{
    /**
     * As the other players and the address for the notices read it. Only the person and whoever manages
     * tournaments, in the bell, read the account name ($accountName).
     */
    private function nameOf(?Participant $participant, bool $accountName = false): string
    {
        $name = $participant?->userId() !== null
            ? $this->users->getUserInfo($participant->userId())[$accountName ? 'name' : 'public_name'] ?? null
            : $participant?->guestName();

        return $name ?? (string) __('tournaments::messages.participants.unknown');
    }

    /**
     * "Gana Ana (20-15)" or "Empate (15-15)", with the names it is given.
     */
    private function resultSummary(MatchResult $result, ?int $player1Score, ?int $player2Score, string $player1Name, string $player2Name): string
    {
        $summary = match ($result) {
            MatchResult::PlayerOneWin => __('tournaments::messages.emails.match_result.win', ['name' => $player1Name]),
            MatchResult::PlayerTwoWin => __('tournaments::messages.emails.match_result.win', ['name' => $player2Name]),
            default => $result->label(),
        };

        return $player1Score !== null && $player2Score !== null
            ? "{$summary} ({$player1Score}-{$player2Score})"
            : $summary;
    }
}
