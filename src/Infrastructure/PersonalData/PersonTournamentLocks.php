<?php

declare(strict_types=1);

namespace Modules\Tournaments\Infrastructure\PersonalData;

use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use Illuminate\Database\Eloquent\Builder;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\ParticipantModel;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\TournamentModel;

/**
 * Locks every tournament an erasure is going to write, all at once and by id. The sources run one
 * after the other in the same transaction: were each to lock its own, two erasures sharing two
 * tournaments could wait for each other for ever.
 */
final readonly class PersonTournamentLocks
{
    /**
     * Held until the caller's transaction ends; harmless when already held.
     */
    public function hold(PersonalDataSubject $subject): void
    {
        $userId = $subject->userId();
        $email = $subject->email();

        TournamentModel::query()
            ->where(static function (Builder $tournament) use ($userId, $email): void {
                if ($userId !== null) {
                    $tournament->orWhereIn('id', ParticipantModel::query()->select('tournament_id')->where('user_id', $userId));
                }

                if ($email !== null) {
                    $tournament
                        ->orWhereIn('id', ParticipantModel::query()->select('tournament_id')->guestsWithAddress($email))
                        ->orWhereRaw('LOWER(TRIM(notification_email)) = ?', [$email]);
                }
            })
            ->orderBy('id')
            ->lockForUpdate()
            ->pluck('id');
    }
}
