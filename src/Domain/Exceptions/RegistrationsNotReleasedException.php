<?php

declare(strict_types=1);

namespace Modules\Tournaments\Domain\Exceptions;

use RuntimeException;

/**
 * Some registration of an account that is gone could not be withdrawn, so its job runs again. It says
 * whose and how many, never why: what failed may carry somebody's data, and each cause is logged by its
 * class.
 */
final class RegistrationsNotReleasedException extends RuntimeException
{
    public static function of(string $userId, int $failed): self
    {
        return new self(sprintf('%d registrations of the account %s could not be withdrawn.', $failed, $userId));
    }

    public static function notTold(string $participantId): self
    {
        return new self(sprintf('The withdrawal of the registration %s could not be told.', $participantId));
    }
}
