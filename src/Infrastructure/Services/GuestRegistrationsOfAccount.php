<?php

declare(strict_types=1);

namespace Modules\Tournaments\Infrastructure\Services;

use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Carbon\CarbonInterface;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Modules\Tournaments\Application\Services\ParticipantManagementServiceInterface;
use Modules\Tournaments\Domain\Enums\ParticipantStatus;
use Modules\Tournaments\Domain\Enums\TournamentStatus;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\ParticipantModel;

/**
 * The registrations somebody with an account made without signing in (tournaments#252). The verified
 * address is not enough, since a family may share one: the registration must carry the account's own
 * name, or its public one, and the account must not have one of its own in that tournament. Any other
 * stays, and so does one made after the account was deactivated: whoever left wanted that one.
 */
final readonly class GuestRegistrationsOfAccount
{
    public function __construct(private ParticipantManagementServiceInterface $participants) {}

    /**
     * The active ones in tournaments nobody has started. None once the account is anonymized: neither
     * its name nor its address is there to tell.
     *
     * @return list<string>
     */
    public function of(string $userId, #[\SensitiveParameter] ?string $verifiedAddress): array
    {
        $account = $verifiedAddress === null
            ? null
            : UserModel::query()->withTrashed()->whereNull('anonymized_at')->find($userId, ['id', 'name', 'display_name', 'deleted_at']);

        if (! $account instanceof UserModel) {
            return [];
        }

        $names = array_filter([$this->plain($account->name), $this->plain($account->display_name)]);

        return array_values(ParticipantModel::query()
            ->guestsWithAddress(mb_strtolower(trim((string) $verifiedAddress)))
            ->whereIn('status', [ParticipantStatus::Registered->value, ParticipantStatus::Confirmed->value, ParticipantStatus::CheckedIn->value])
            ->whereHas('tournament', static fn (Builder $tournament): Builder => $tournament
                ->whereIn('status', [TournamentStatus::Draft->value, TournamentStatus::RegistrationOpen->value, TournamentStatus::RegistrationClosed->value]))
            ->whereNotIn('tournament_id', ParticipantModel::query()->select('tournament_id')->where('user_id', $userId))
            ->orderBy('tournament_id')
            ->orderBy('id')
            ->get(['id', 'guest_name', 'registered_at', 'created_at', 'confirmation_sent_at', 'email_confirmed_at'])
            ->filter(fn (ParticipantModel $guest): bool => $account->deleted_at === null || $this->isFromBefore($account->deleted_at, $guest))
            ->filter(fn (ParticipantModel $guest): bool => in_array($this->plain($guest->guest_name), $names, true))
            ->map(static fn (ParticipantModel $guest): string => $guest->id)
            ->all());
    }

    /**
     * Within the erasure of the account, while its name and address are still there: the organization
     * hears of it after the commit and without a name, so a preview tells nobody.
     */
    public function withdrawBeforeErasing(string $userId, #[\SensitiveParameter] string $verifiedAddress): void
    {
        foreach ($this->of($userId, $verifiedAddress) as $participantId) {
            $this->participants->withdrawGoneAccount($participantId, null, tellAfterCommit: true);
        }
    }

    /**
     * A row taken up again keeps the day it was first made, so its email's dates count too: signing up
     * writes one of them anew. The same second is no proof.
     */
    private function isFromBefore(CarbonInterface $left, ParticipantModel $guest): bool
    {
        $made = $guest->registered_at ?? $guest->created_at;
        $signs = array_filter([$made, $guest->confirmation_sent_at, $guest->email_confirmed_at]);

        return $made !== null
            && array_all($signs, static fn (CarbonInterface $sign): bool => $sign->lessThan($left));
    }

    /**
     * Without capitals, accents or stray spaces, which people write differently each time.
     */
    private function plain(?string $name): string
    {
        return Str::lower(Str::ascii(Str::squish($name ?? '')));
    }
}
