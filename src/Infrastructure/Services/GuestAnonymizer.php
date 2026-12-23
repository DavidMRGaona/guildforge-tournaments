<?php

declare(strict_types=1);

namespace Modules\Tournaments\Infrastructure\Services;

use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Application\Services\TimezoneServiceInterface;
use App\Domain\Privacy\Exceptions\RetentionPolicyUnavailableException;
use App\Domain\Privacy\ValueObjects\RetentionPeriod;
use Carbon\CarbonInterface;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Modules\Tournaments\Application\Services\RegistrationLockInterface;
use Modules\Tournaments\Domain\Services\Clock;
use Modules\Tournaments\Domain\Services\TournamentEndRule;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\MatchModel;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\ParticipantModel;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\RoundModel;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\TournamentModel;
use Modules\Tournaments\Infrastructure\PersonalData\ParticipantEraser;
use Throwable;

/**
 * Guests lose their data once the site's period has passed since their tournament ended or was
 * cancelled. The period is read on every run: switched off or unreadable, nothing is touched. Each
 * tournament goes in its own transaction, looked at again under its lock, and one that fails is
 * logged by its id without stopping the rest.
 */
final readonly class GuestAnonymizer
{
    private const int BATCH = 100;

    public function __construct(
        private RetentionPolicyInterface $retention,
        private TimezoneServiceInterface $timezone,
        private Clock $clock,
        private TournamentEndRule $end,
        private RegistrationLockInterface $lock,
        private ParticipantEraser $eraser,
    ) {}

    /**
     * @return int How many guests were anonymized
     */
    public function run(): int
    {
        try {
            $period = $this->retention->guestAnonymization();
        } catch (RetentionPolicyUnavailableException) {
            // The reader has already warned about it, once a day
            return 0;
        }

        if (! $period instanceof RetentionPeriod) {
            return 0;
        }

        // Days are the ones people see
        $cutoff = $period->before($this->timezone->toDisplay($this->clock->now()));
        $anonymized = 0;

        $this->withGuests()->select('id')->chunkById(self::BATCH, function ($tournaments) use ($cutoff, &$anonymized): void {
            foreach ($tournaments as $tournament) {
                try {
                    $anonymized += $this->lock->forTournament($tournament->id, fn (): int => $this->anonymize($tournament->id, $cutoff));
                } catch (Throwable $e) {
                    Log::warning('tournaments: guests could not be anonymized', [
                        'tournament_id' => $tournament->id,
                        'exception' => $e::class,
                    ]);
                }
            }
        });

        $anonymized += $this->claimedBefore();

        try {
            $this->eraser->textsAboutAnonymizedGuests();
        } catch (Throwable $e) {
            Log::warning('tournaments: texts about anonymized guests could not be emptied', ['exception' => $e::class]);
        }

        if ($anonymized > 0) {
            Log::info('tournaments: guests anonymized', ['anonymized' => $anonymized]);
        }

        return $anonymized;
    }

    /**
     * Guests whose registration an account took over before that emptied it: the person is in the
     * account's, so there is no period to wait for.
     */
    private function claimedBefore(): int
    {
        $anonymized = 0;

        try {
            $tournaments = ParticipantModel::query()->claimedByAnAccount()->distinct()->orderBy('tournament_id')->pluck('tournament_id');
        } catch (Throwable $e) {
            Log::warning('tournaments: claimed guest registrations could not be read', ['exception' => $e::class]);

            return 0;
        }

        foreach ($tournaments as $tournamentId) {
            try {
                $anonymized += $this->lock->forTournament($tournamentId, fn (): int => $this->eraser->guests(
                    static fn (Builder $guests): Builder => $guests->where('tournament_id', $tournamentId)->claimedByAnAccount(),
                ));
            } catch (Throwable $e) {
                Log::warning('tournaments: claimed guest registrations could not be emptied', [
                    'tournament_id' => $tournamentId,
                    'exception' => $e::class,
                ]);
            }
        }

        return $anonymized;
    }

    private function anonymize(string $tournamentId, DateTimeImmutable $cutoff): int
    {
        $tournament = TournamentModel::query()->with('event')->find($tournamentId);
        $endedAt = $tournament instanceof TournamentModel ? $this->endedAt($tournament) : null;

        if (! $endedAt instanceof DateTimeImmutable || $endedAt > $cutoff) {
            return 0;
        }

        return $this->eraser->guests(static fn (Builder $guests): Builder => $guests->where('tournament_id', $tournamentId));
    }

    private function endedAt(TournamentModel $tournament): ?DateTimeImmutable
    {
        return $this->end->endedAt(
            $tournament->status,
            completedAt: $tournament->completed_at?->toDateTimeImmutable(),
            cancelledAt: $tournament->cancelled_at?->toDateTimeImmutable(),
            updatedAt: $tournament->updated_at?->toDateTimeImmutable(),
            // An event with no end counts from its start
            eventEndsAt: ($tournament->event?->getAttribute('end_date') ?? $tournament->event?->start_date)?->toDateTimeImmutable(),
            lastPlayedAt: $this->lastPlayedAt($tournament->id),
        );
    }

    /**
     * The last round started or closed, or the last result reported or confirmed.
     */
    private function lastPlayedAt(string $tournamentId): ?DateTimeImmutable
    {
        $rounds = RoundModel::query()->where('tournament_id', $tournamentId);
        $matches = MatchModel::query()->whereIn('round_id', (clone $rounds)->select('id'));

        $moments = array_filter([
            (clone $rounds)->whereNotNull('started_at')->latest('started_at')->first()?->started_at,
            (clone $rounds)->whereNotNull('completed_at')->latest('completed_at')->first()?->completed_at,
            (clone $matches)->whereNotNull('reported_at')->latest('reported_at')->first()?->reported_at,
            (clone $matches)->whereNotNull('confirmed_at')->latest('confirmed_at')->first()?->confirmed_at,
        ]);

        return $moments === []
            ? null
            : max(array_map(static fn (CarbonInterface $moment): DateTimeImmutable => $moment->toDateTimeImmutable(), $moments));
    }

    /**
     * @return Builder<TournamentModel>
     */
    private function withGuests(): Builder
    {
        return TournamentModel::query()->whereHas(
            'participants',
            static fn (Builder $participant): Builder => $participant->guestsToErase(),
        );
    }
}
