<?php

declare(strict_types=1);

namespace Modules\Tournaments\Infrastructure\PersonalData;

use App\Application\SiteNotifications\Services\NoticesNamingPeopleInterface;
use App\Domain\PersonalData\ValueObjects\PersonReference;
use Illuminate\Database\Eloquent\Builder;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\ParticipantModel;

/**
 * The participants other people's notices name. The registration tells whom, for an account too: a
 * guest's may be taken to an account later and keeps its id. The one place that knows how they are
 * referred to, for the notice that names them and for whoever erases or deletes them.
 */
final readonly class NamedParticipants
{
    private const string TYPE = 'tournaments.participant';

    public function __construct(private NoticesNamingPeopleInterface $notices) {}

    public static function reference(string $participantId): PersonReference
    {
        return PersonReference::of(self::TYPE, $participantId);
    }

    /**
     * Delete what names them, in the transaction that erases or deletes them, once their rows are
     * written: every caller takes tournament, participants and notices in that order.
     *
     * @param  list<string>  $participantIds
     */
    public function forget(array $participantIds): void
    {
        $this->notices->forget(array_map(self::reference(...), $participantIds));
    }

    /**
     * Whether the registration is still there and somebody's: neither the guest nor the account that
     * holds it now is anonymized. A deactivated account is still somebody.
     */
    public function isSomebody(string $participantId): bool
    {
        return ParticipantModel::query()
            ->whereKey($participantId)
            ->where(static fn (Builder $participant): Builder => $participant
                ->where(static fn (Builder $guest): Builder => $guest->whereNull('user_id')->whereNull('anonymized_at'))
                ->orWhereHas('user', static fn (Builder $user): Builder => $user->withTrashed()->whereNull('anonymized_at')))
            ->exists();
    }
}
