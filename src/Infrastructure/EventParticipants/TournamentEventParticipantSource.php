<?php

declare(strict_types=1);

namespace Modules\Tournaments\Infrastructure\EventParticipants;

use App\Application\EventParticipants\Contracts\EventParticipantSourceInterface;
use App\Application\EventParticipants\DTOs\EventGuestDTO;
use App\Application\EventParticipants\DTOs\EventParticipantsDTO;
use Modules\Tournaments\Domain\Entities\Participant;
use Modules\Tournaments\Domain\Repositories\ParticipantRepositoryInterface;

/**
 * Who takes part in an event through its tournament (core contract, core#1004): whoever holds a
 * confirmed or checked-in place, with an account or as a guest whose email is confirmed (the rule
 * of a tournament's own survey). A draft or cancelled tournament never took place, and organizers
 * count only when they play. Accounts go whatever their state: the core reader, which joins every
 * source, sorts out the ones nobody can reach. Guests with a place and no address to write to, erased
 * or never given, go as a number (core#1173), but for the erased ones who still count in the event
 * through another registration (core#1281).
 *
 * ParticipantEraser asks it who is in `guests` before erasing them, so that rule is only here.
 */
final readonly class TournamentEventParticipantSource implements EventParticipantSourceInterface
{
    public function __construct(
        private ParticipantRepositoryInterface $participants,
    ) {}

    public function participantsOf(string $eventId): EventParticipantsDTO
    {
        $players = $this->participants->findPlayableByEvent($eventId);

        $userIds = [];
        foreach ($players as $player) {
            if ($player->userId() !== null) {
                $userIds[] = $player->userId();
            }
        }

        return new EventParticipantsDTO(
            userIds: $userIds,
            guests: array_values(array_map(
                static fn (Participant $guest): EventGuestDTO => new EventGuestDTO(
                    reference: $guest->id()->value,
                    displayName: $guest->guestNameOrEmail(),
                    email: (string) $guest->guestEmail(),
                ),
                array_filter($players, static fn (Participant $player): bool => $player->isReachableGuest()),
            )),
            unidentified: count(array_filter(
                $players,
                static fn (Participant $player): bool => $player->isUnreachableGuest() && ! $player->countedElsewhere(),
            )),
        );
    }
}
