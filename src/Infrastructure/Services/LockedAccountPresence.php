<?php

declare(strict_types=1);

namespace Modules\Tournaments\Infrastructure\Services;

use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Closure;
use Illuminate\Support\Facades\DB;
use Modules\Tournaments\Application\Services\AccountPresenceInterface;

/**
 * `FOR NO KEY UPDATE`, as the core holds an account it erases: it keeps out a deactivation, an
 * anonymization or a restoration, and not the foreign keys that point to it. SQLite has no row locks.
 */
final readonly class LockedAccountPresence implements AccountPresenceInterface
{
    public function holding(string $userId, Closure $callback): mixed
    {
        return DB::transaction(static function () use ($userId, $callback): mixed {
            $account = UserModel::query()
                ->withTrashed()
                ->whereKey($userId)
                ->lock('for no key update')
                ->first(['id', 'anonymized_at', 'deleted_at']);

            return $callback($account instanceof UserModel && $account->deleted_at === null && $account->anonymized_at === null);
        });
    }
}
