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
 * them. The change of result and its date stay. The notices of other people that name them go as well.
 */
final readonly class ParticipantEraser
{
    public function __construct(
        private Clock $clock,
        private NamedParticipants $named,
    ) {}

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
                $query->guestsToErase()->where($which);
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
     * What was written about the matches of guests after they were anonymized: a result may be
     * cleared, with a reason, at any time.
     */
    public function textsAboutAnonymizedGuests(): void
    {
        $this->emptyTextsAbout(ParticipantModel::query()->select('id')->whereNull('user_id')->whereNotNull('anonymized_at'));
    }

    /**
     * @param  list<string>|Builder<ParticipantModel>  $participants
     */
    private function emptyTextsAbout(array|Builder $participants): void
    {
        $matches = MatchModel::query()->select('id')->where(static function (Builder $match) use ($participants): void {
            $match->whereIn('player_1_id', $participants)->orWhereIn('player_2_id', $participants);
        });

        MatchHistoryModel::query()->whereNotNull('reason')->whereIn('match_id', $matches)->update(['reason' => null]);
        MatchReportModel::query()->whereNotNull('dispute_reason')->whereIn('match_id', $matches)->update(['dispute_reason' => null]);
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
            /** @var list<string> $ids */
            $ids = ParticipantModel::query()->where($which)->pluck('id')->all();

            if ($ids === []) {
                return 0;
            }

            $this->emptyTextsAbout($ids);

            $erased = ParticipantModel::query()->whereKey($ids)->update([
                'guest_email' => null,
                'cancellation_token' => null,
                'confirmation_token' => null,
                'fingerprint' => null,
                ...$values,
            ]);

            // What other people were told about them, with their name in it
            $this->named->forget($ids);

            return $erased;
        });
    }
}
