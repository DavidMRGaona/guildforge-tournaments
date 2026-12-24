<?php

declare(strict_types=1);

namespace Modules\Tournaments\Application\Services;

use Closure;

/**
 * Whether an account is still there: neither deactivated nor anonymized. The callback runs in a
 * transaction that holds it, so it neither goes nor comes back until it ends.
 *
 * Whoever gives an account a place holds it here first, and so does whoever takes its places away:
 * either the release finds the new place, or the sign-up finds the account gone. Always taken before
 * the tournament, as an erasure takes it, so two changes never wait for each other.
 */
interface AccountPresenceInterface
{
    /**
     * @template T
     *
     * @param  Closure(bool): T  $callback  told whether the account is there
     * @return T
     */
    public function holding(string $userId, Closure $callback): mixed;
}
