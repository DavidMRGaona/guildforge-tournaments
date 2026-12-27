<?php

declare(strict_types=1);

namespace Modules\Tournaments\Listeners\Concerns;

/**
 * How the address for the notices of a tournament reads a participant. It is written by hand and may be
 * anybody's, so an account goes by its public name, never by its account name (tournaments#259), and
 * whoever signed up without one by the name they gave. Needs a UserDataProviderInterface in
 * $this->userDataProvider.
 */
trait NamesParticipantsToTheAddress
{
    private function nameForTheAddress(?string $userId, string $guestName): string
    {
        return $userId === null
            ? $guestName
            : $this->userDataProvider->getPublicName($userId) ?? (string) __('tournaments::messages.participants.unknown');
    }
}
