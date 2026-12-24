<?php

declare(strict_types=1);

namespace Modules\Tournaments\Infrastructure\PersonalData;

use App\Application\EventParticipants\DTOs\ErasedEventGuestDTO;
use App\Application\EventParticipants\Services\ErasedEventGuestsInterface;
use Closure;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\DB;
use Modules\Tournaments\Domain\Services\Clock;
use Modules\Tournaments\Infrastructure\EventParticipants\TournamentEventParticipantSource;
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
        private TournamentEventParticipantSource $attendance,
        private ErasedEventGuestsInterface $erasedGuests,
    ) {}

    /**
     * Guests become nobody: «Invitado/a», no address, no links and no trace of their browser. The ones
     * who still count in the event through another registration are marked, since nobody can tell it
     * afterwards (core#1281). A place the same erasure withdraws has to be given up before.
     *
     * @param  Closure(Builder<ParticipantModel>): mixed  $which
     * @return int How many registrations were anonymized
     */
    public function guests(Closure $which): int
    {
        return DB::transaction(function () use ($which): int {
            $ids = $this->hold(static function (Builder $query) use ($which): void {
                $query->guestsToErase()->where($which);
            });
            $attending = $this->attendingGuests($ids);

            $erased = $this->emptyRows($ids, [
                'guest_name' => __('tournaments::personal_data.anonymous_guest'),
                'anonymized_at' => $this->clock->now(),
            ]);

            // Once all of them are empty, or each would find itself
            $counted = $attending === [] ? [] : $this->erasedGuests->countedAlready($attending);
            if ($counted !== []) {
                ParticipantModel::query()->whereKey($counted)->update(['counted_elsewhere' => true]);
            }

            return $erased;
        });
    }

    /**
     * The registrations of an account keep its id, which names nobody once the core has
     * anonymized the account.
     */
    public function account(string $userId): int
    {
        return DB::transaction(fn (): int => $this->emptyRows(
            $this->hold(static function (Builder $query) use ($userId): void {
                $query->where('user_id', $userId);
            }),
            ['guest_name' => null],
        ));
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
     * The registrations to erase, read again under the locks of their tournaments: a guest may have
     * taken theirs to an account.
     *
     * @param  Closure(Builder<ParticipantModel>): void  $which
     * @return list<string>
     */
    private function hold(Closure $which): array
    {
        TournamentModel::query()
            ->whereIn('id', ParticipantModel::query()->where($which)->select('tournament_id'))
            ->orderBy('id')
            ->lockForUpdate()
            ->pluck('id');

        /** @var list<string> */
        return ParticipantModel::query()->where($which)->pluck('id')->all();
    }

    /**
     * The ones among them that the event's attendance tells apart by their address, as its source
     * lists them. A registration an account took over is withdrawn, so it is never one.
     *
     * @param  list<string>  $ids
     * @return list<ErasedEventGuestDTO>
     */
    private function attendingGuests(array $ids): array
    {
        if ($ids === []) {
            return [];
        }

        /** @var list<string> $events */
        $events = TournamentModel::query()
            ->whereIn('id', ParticipantModel::query()->whereKey($ids)->select('tournament_id'))
            ->orderBy('id')
            ->pluck('event_id')
            ->all();

        $attending = [];
        foreach ($events as $eventId) {
            foreach ($this->attendance->participantsOf($eventId)->guests as $guest) {
                if (in_array($guest->reference, $ids, true)) {
                    $attending[] = new ErasedEventGuestDTO($guest->reference, $eventId, $guest->email);
                }
            }
        }

        return $attending;
    }

    /**
     * @param  list<string>  $ids
     * @param  array<string, mixed>  $values
     */
    private function emptyRows(array $ids, array $values): int
    {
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
    }
}
