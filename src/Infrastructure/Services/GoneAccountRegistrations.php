<?php

declare(strict_types=1);

namespace Modules\Tournaments\Infrastructure\Services;

use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Log;
use Modules\Tournaments\Application\Services\AccountPresenceInterface;
use Modules\Tournaments\Application\Services\ParticipantManagementServiceInterface;
use Modules\Tournaments\Domain\Enums\ParticipantStatus;
use Modules\Tournaments\Domain\Enums\TournamentStatus;
use Modules\Tournaments\Domain\Exceptions\RegistrationsNotReleasedException;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\ParticipantModel;
use Throwable;

/**
 * What an account that is deactivated or anonymized leaves (tournaments#252): its registrations in the
 * tournaments that have not started are withdrawn, as if the person had cancelled them. The organization
 * hears of it, the person does not, and whoever recovers the account signs up again. Organizing a
 * tournament is not a registration: that role stays.
 *
 * Each registration is withdrawn on its own, with what has to be told about it in the same transaction:
 * one that fails holds up no other, and running it again finds only what is left.
 */
final readonly class GoneAccountRegistrations
{
    public function __construct(
        private AccountPresenceInterface $accounts,
        private ParticipantManagementServiceInterface $participants,
        private GuestRegistrationsOfAccount $guests,
    ) {}

    /**
     * @throws RegistrationsNotReleasedException when something is left to try again
     */
    public function release(string $userId): void
    {
        $failed = 0;

        foreach ($this->registrationsOf($userId) as $participantId) {
            try {
                // Asked again for each one: the account may have been recovered meanwhile
                $this->accounts->holding($userId, fn (bool $here): bool => ! $here && $this->participants->withdrawGoneAccount($participantId, $this->nameOf($userId)));
            } catch (Throwable $exception) {
                // By its class only: the message of a query carries the names and addresses it was writing
                Log::warning('A registration of an account that is gone could not be withdrawn', [
                    'user_id' => $userId,
                    'participant_id' => $participantId,
                    'exception' => $exception::class,
                ]);
                $failed++;
            }
        }

        if ($failed > 0) {
            throw RegistrationsNotReleasedException::of($userId, $failed);
        }
    }

    /**
     * Read while the account is held: its data may have been erased since the registrations were chosen,
     * and the organization must not be told a name that is no longer kept.
     */
    private function nameOf(string $userId): ?string
    {
        return UserModel::query()->withTrashed()->whereNull('anonymized_at')->find($userId, ['id', 'name'])?->name;
    }

    /**
     * The active registrations in tournaments nobody has started: the account's own, and those it made as
     * a guest. Whether the event has started is read when each one is withdrawn.
     *
     * @return list<string>
     */
    private function registrationsOf(string $userId): array
    {
        /** @var list<string> $own */
        $own = ParticipantModel::query()
            ->where('user_id', $userId)
            ->whereIn('status', [ParticipantStatus::Registered->value, ParticipantStatus::Confirmed->value, ParticipantStatus::CheckedIn->value])
            ->whereHas('tournament', static fn (Builder $tournament): Builder => $tournament
                ->whereIn('status', [TournamentStatus::Draft->value, TournamentStatus::RegistrationOpen->value, TournamentStatus::RegistrationClosed->value]))
            ->orderBy('tournament_id')
            ->orderBy('id')
            ->pluck('id')
            ->all();
        // None once it is anonymized: its erasure withdrew them, while it still knew the address
        $account = UserModel::query()->withTrashed()->whereNull('anonymized_at')->whereNotNull('email_verified_at')->find($userId, ['id', 'email']);

        return [...$own, ...$this->guests->of($userId, $account?->email)];
    }
}
