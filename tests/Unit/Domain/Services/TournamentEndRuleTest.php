<?php

declare(strict_types=1);

namespace Modules\Tournaments\Tests\Unit\Domain\Services;

use DateTimeImmutable;
use Modules\Tournaments\Domain\Enums\TournamentStatus;
use Modules\Tournaments\Domain\Services\TournamentEndRule;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class TournamentEndRuleTest extends TestCase
{
    /**
     * @param  array<string, string>  $dates
     */
    #[DataProvider('tournaments')]
    public function test_it_tells_when_a_tournament_ended(TournamentStatus $status, array $dates, ?string $expected): void
    {
        $at = static fn (string $key): ?DateTimeImmutable => isset($dates[$key]) ? new DateTimeImmutable($dates[$key]) : null;

        $endedAt = (new TournamentEndRule)->endedAt(
            $status,
            completedAt: $at('completed'),
            cancelledAt: $at('cancelled'),
            updatedAt: $at('updated'),
            eventEndsAt: $at('event'),
            lastPlayedAt: $at('played'),
        );

        $this->assertSame($expected, $endedAt?->format('Y-m-d'));
    }

    /**
     * @return iterable<string, array{TournamentStatus, array<string, string>, string|null}>
     */
    public static function tournaments(): iterable
    {
        yield 'finished: when it was closed' => [TournamentStatus::Finished, ['completed' => '2026-05-10', 'event' => '2026-05-12', 'updated' => '2026-06-01'], '2026-05-10'];
        yield 'finished without its date: as one nobody closed' => [TournamentStatus::Finished, ['event' => '2026-05-12', 'updated' => '2026-06-01'], '2026-05-12'];
        yield 'cancelled: when it was cancelled' => [TournamentStatus::Cancelled, ['cancelled' => '2026-04-01', 'event' => '2026-05-12', 'updated' => '2026-06-01'], '2026-04-01'];
        yield 'cancelled before the date was kept: its last change' => [TournamentStatus::Cancelled, ['event' => '2026-05-12', 'updated' => '2026-06-01'], '2026-06-01'];
        yield 'never closed: the end of its event' => [TournamentStatus::InProgress, ['event' => '2026-05-12', 'played' => '2026-05-11', 'updated' => '2026-09-01'], '2026-05-12'];
        yield 'never closed and still played after its event' => [TournamentStatus::InProgress, ['event' => '2026-05-12', 'played' => '2026-07-03'], '2026-07-03'];
        yield 'never opened' => [TournamentStatus::Draft, ['event' => '2026-05-12'], '2026-05-12'];
        yield 'nothing known: it has not ended' => [TournamentStatus::RegistrationOpen, ['updated' => '2026-05-12'], null];
    }
}
