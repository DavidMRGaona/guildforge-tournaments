<?php

declare(strict_types=1);

namespace Modules\Tournaments\Domain\Exceptions;

use DomainException;

final class UserNotAllowedToRegisterException extends DomainException
{
    private function __construct(string $message)
    {
        parent::__construct($message);
    }

    /**
     * Deactivated or anonymized, maybe while it was signing up.
     */
    public static function accountUnavailable(string $tournamentId, string $userId): self
    {
        return new self("User {$userId} is no longer active and cannot register for tournament {$tournamentId}.");
    }

    /**
     * @param  array<string>  $allowedRoles
     */
    public static function missingRequiredRole(string $tournamentId, string $userId, array $allowedRoles): self
    {
        $rolesString = implode(', ', $allowedRoles);

        return new self("User {$userId} does not have any of the required roles ({$rolesString}) to register for tournament {$tournamentId}.");
    }
}
