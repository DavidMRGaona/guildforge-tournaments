<?php

declare(strict_types=1);

namespace Modules\Tournaments\Console\Commands;

use Illuminate\Console\Command;
use Modules\Tournaments\Infrastructure\Services\GuestAnonymizer;

final class AnonymizeGuestsCommand extends Command
{
    protected $signature = 'tournaments:anonymize-guests';

    protected $description = 'Anonymize the guests of tournaments that ended longer ago than the retention period';

    public function handle(GuestAnonymizer $anonymizer): int
    {
        $this->info((string) __('tournaments::messages.console.anonymize_guests', ['anonymized' => $anonymizer->run()]));

        return self::SUCCESS;
    }
}
