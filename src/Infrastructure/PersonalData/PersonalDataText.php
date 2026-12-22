<?php

declare(strict_types=1);

namespace Modules\Tournaments\Infrastructure\PersonalData;

use App\Application\Services\TimezoneServiceInterface;
use DateTimeInterface;
use Modules\Tournaments\Domain\Enums\MatchResult;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\TournamentModel;

/**
 * How the personal data sources write values: instants as ISO 8601 for the JSON file and in the
 * display zone for the readable page, and a match from the side of the person who played it.
 */
final readonly class PersonalDataText
{
    public function __construct(private TimezoneServiceInterface $timezone) {}

    public function iso(?DateTimeInterface $instant): ?string
    {
        return $this->timezone->iso($instant);
    }

    public function when(?DateTimeInterface $instant): string
    {
        return $instant instanceof DateTimeInterface ? $this->timezone->format($instant) : $this->text(null);
    }

    public function text(?string $value): string
    {
        return $value === null || $value === '' ? __('tournaments::personal_data.values.none') : $value;
    }

    public function number(float|int $value): string
    {
        return rtrim(rtrim(number_format($value, 2, ',', ''), '0'), ',');
    }

    /**
     * Somebody's figures in a match, named as the tournament names them («Bajas: 3»).
     *
     * @param  array<string, mixed>|null  $stats
     * @return list<string>
     */
    public function stats(TournamentModel $tournament, ?array $stats): array
    {
        $names = array_column($tournament->getAttribute('stat_definitions') ?? [], 'name', 'key');
        $lines = [];

        foreach ($stats ?? [] as $key => $value) {
            if (isset($names[$key]) && is_scalar($value)) {
                $lines[] = $names[$key].': '.(is_bool($value) ? __('tournaments::personal_data.values.'.($value ? 'yes' : 'no')) : (string) $value);
            }
        }

        return $lines;
    }

    /**
     * @param  1|2|null  $seat  The player the person was, null for whoever did not play the match
     */
    public function outcome(MatchResult $result, ?int $seat): string
    {
        return match (true) {
            $seat === null => $result->value,
            $result === MatchResult::PlayerOneWin => $seat === 1 ? 'win' : 'loss',
            $result === MatchResult::PlayerTwoWin => $seat === 2 ? 'win' : 'loss',
            default => $result->value,
        };
    }

    /**
     * @param  1|2|null  $seat
     */
    public function outcomeLabel(MatchResult $result, ?int $seat): string
    {
        $outcome = $this->outcome($result, $seat);

        return in_array($outcome, ['win', 'loss'], true) ? __('tournaments::personal_data.outcomes.'.$outcome) : $result->label();
    }

    /**
     * The person's own score first; as stored for whoever did not play the match.
     *
     * @param  1|2|null  $seat
     */
    public function score(?int $playerOne, ?int $playerTwo, ?int $seat): string
    {
        if ($playerOne === null || $playerTwo === null) {
            return $this->text(null);
        }

        return $seat === 2 ? $playerTwo.'-'.$playerOne : $playerOne.'-'.$playerTwo;
    }
}
