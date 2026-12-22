<?php

declare(strict_types=1);

namespace Modules\Tournaments\Infrastructure\PersonalData;

use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Modules\Tournaments\Domain\Services\Clock;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\MatchHistoryModel;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\MatchModel;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\MatchReportModel;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\ParticipantModel;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\TournamentModel;

/**
 * Takes the person out of their registrations and leaves the tournament as it was: the row, its
 * status and its place stay, and so do every round, result and standing. Database only, without
 * model events, so a preview that is rolled back leaves no trace.
 *
 * The tournaments are locked first, always in the same order: a registration saved from what was
 * read before the erasure would otherwise write the name back.
 *
 * What was written about a match may name whoever played it, so those texts go too, whoever wrote
 * them. The change of result and its date stay.
 */
final readonly class ParticipantEraser
{
    public function __construct(private Clock $clock) {}

    /**
     * Guests become nobody: «Invitado/a», no address, no links and no trace of their browser.
     *
     * @param  Closure(Builder<ParticipantModel>): mixed  $which
     * @return int How many registrations were anonymized
     */
    public function guests(Closure $which): int
    {
        return $this->erase(
            static function (Builder $query) use ($which): void {
                $query->whereNull('user_id')->whereNull('anonymized_at')->where($which);
            },
            [
                'guest_name' => __('tournaments::personal_data.anonymous_guest'),
                'anonymized_at' => $this->clock->now(),
            ],
        );
    }

    /**
     * The registrations of an account keep its id, which names nobody once the core has
     * anonymized the account.
     */
    public function account(string $userId): int
    {
        return $this->erase(
            static function (Builder $query) use ($userId): void {
                $query->where('user_id', $userId);
            },
            ['guest_name' => null],
        );
    }

    /**
     * @param  Closure(Builder<ParticipantModel>): void  $which
     * @param  array<string, mixed>  $values
     */
    private function erase(Closure $which, array $values): int
    {
        return DB::transaction(function () use ($which, $values): int {
            TournamentModel::query()
                ->whereIn('id', ParticipantModel::query()->where($which)->select('tournament_id'))
                ->orderBy('id')
                ->lockForUpdate()
                ->pluck('id');

            // Read again under the locks: a guest may have taken the registration to an account
            $ids = ParticipantModel::query()->where($which)->pluck('id')->all();

            if ($ids === []) {
                return 0;
            }

            $matches = MatchModel::query()->select('id')->where(static function (Builder $match) use ($ids): void {
                $match->whereIn('player_1_id', $ids)->orWhereIn('player_2_id', $ids);
            });
            MatchHistoryModel::query()->whereIn('match_id', $matches)->whereNotNull('reason')->update(['reason' => null]);
            MatchReportModel::query()->whereIn('match_id', $matches)->whereNotNull('dispute_reason')->update(['dispute_reason' => null]);

            return ParticipantModel::query()->whereKey($ids)->update([
                'guest_email' => null,
                'cancellation_token' => null,
                'confirmation_token' => null,
                'fingerprint' => null,
                ...$values,
            ]);
        });
    }
}
