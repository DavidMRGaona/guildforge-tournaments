<?php

declare(strict_types=1);

namespace Modules\Tournaments\Tests\Integration\Database;

use Illuminate\Database\Migrations\Migration;
use Illuminate\Support\Facades\Schema;
use Modules\Tournaments\Domain\Enums\TournamentStatus;
use Modules\Tournaments\Tests\Support\BuildsPersonalData;
use Tests\Support\Modules\ModuleTestCase;

final class CountedElsewhereMigrationTest extends ModuleTestCase
{
    use BuildsPersonalData;

    protected ?string $moduleName = 'tournaments';

    protected bool $autoEnableModule = true;

    /** What the guests erased before were cannot be known any more, so they keep counting */
    public function test_existing_registrations_are_not_marked_and_it_can_be_undone(): void
    {
        $migration = require dirname(__DIR__, 3).'/database/migrations/2026_12_24_000001_add_counted_elsewhere_to_tournaments_participants.php';
        $this->assertInstanceOf(Migration::class, $migration);
        if (! method_exists($migration, 'up') || ! method_exists($migration, 'down')) {
            $this->fail('The migration must be reversible.');
        }

        $guest = $this->guest($this->tournament(TournamentStatus::Finished), 'Invitado/a', null, ['anonymized_at' => now()]);
        $migration->down();
        $this->assertFalse(Schema::hasColumn('tournaments_participants', 'counted_elsewhere'));

        $migration->up();

        $this->assertFalse($guest->refresh()->counted_elsewhere);
    }
}
