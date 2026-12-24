<?php

declare(strict_types=1);

namespace Modules\Tournaments\Jobs;

use Illuminate\Contracts\Bus\Dispatcher;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;
use Modules\Tournaments\Domain\Events\ParticipantWithdrawn;
use Modules\Tournaments\Domain\Exceptions\RegistrationsNotReleasedException;
use Throwable;

/**
 * Tells the organization of a registration withdrawn while its account was being erased
 * (tournaments#252), once that is final. The event names nobody.
 */
final class TellOfWithdrawnRegistration implements ShouldQueue
{
    use Queueable;

    public int $tries = 3;

    /** @var list<int> */
    public array $backoff = [30, 120];

    public function __construct(private readonly ParticipantWithdrawn $event) {}

    /**
     * Nothing if the transaction is undone. One that cannot be queued is logged and goes no further:
     * the erasure is done, and must not look as if it had failed.
     */
    public static function afterCommit(ParticipantWithdrawn $event): void
    {
        DB::afterCommit(static function () use ($event): void {
            try {
                app(Dispatcher::class)->dispatch(new self($event));
            } catch (Throwable $exception) {
                Log::error('A withdrawn registration could not be told of', ['participant_id' => $event->participantId, 'exception' => $exception::class]);
            }
        });
    }

    public function handle(): void
    {
        try {
            // Everybody or nobody, so trying again tells nobody twice
            DB::transaction(fn () => event($this->event));
        } catch (Throwable $exception) {
            // By its class only, as anything that fails here may carry an address
            Log::warning('A withdrawn registration could not be told of yet', ['participant_id' => $this->event->participantId, 'exception' => $exception::class]);

            throw RegistrationsNotReleasedException::notTold($this->event->participantId);
        }
    }
}
