<?php

declare(strict_types=1);

namespace Modules\Tournaments\Tests\Support;

use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use Illuminate\Support\Str;
use Modules\Tournaments\Domain\Enums\MatchHistoryAction;
use Modules\Tournaments\Domain\Enums\MatchResult;
use Modules\Tournaments\Domain\Enums\ParticipantStatus;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\MatchHistoryModel;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\MatchModel;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\MatchReportModel;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\ParticipantModel;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\TournamentModel;

/**
 * Guests, matches and what people wrote about them, for the personal data tests. Builds on
 * BuildsFinishedTournaments.
 */
trait BuildsPersonalData
{
    use BuildsFinishedTournaments;

    /**
     * A guest with everything a registration may keep of them.
     *
     * @param  array<string, mixed>  $attributes
     */
    private function guest(TournamentModel $tournament, string $name = 'Ana García', ?string $email = 'ana@example.com', array $attributes = []): ParticipantModel
    {
        return ParticipantModel::create([
            'id' => (string) Str::uuid(),
            'tournament_id' => $tournament->id,
            'guest_name' => $name,
            'guest_email' => $email,
            'cancellation_token' => Str::random(64),
            'confirmation_token' => Str::random(64),
            'fingerprint' => hash('sha256', Str::random()),
            'status' => ParticipantStatus::Confirmed->value,
            'registered_at' => now()->subDays(2),
            'email_confirmed_at' => now()->subDays(2),
            ...$attributes,
        ]);
    }

    private function matchOf(ParticipantModel $participant): MatchModel
    {
        return MatchModel::query()
            ->where('player_1_id', $participant->id)
            ->orWhere('player_2_id', $participant->id)
            ->firstOrFail();
    }

    private function historyEntry(MatchModel $match, string $changedById, ?string $reason, MatchHistoryAction $action = MatchHistoryAction::Reset): MatchHistoryModel
    {
        return MatchHistoryModel::create([
            'id' => (string) Str::uuid(),
            'match_id' => $match->id,
            'previous_result' => MatchResult::PlayerOneWin->value,
            'new_result' => MatchResult::NotPlayed->value,
            'changed_by_id' => $changedById,
            'reason' => $reason,
            'changed_at' => now()->subDay(),
            'action' => $action->value,
        ]);
    }

    private function disputedReport(MatchModel $match, string $reportedById, ?string $disputedById, ?string $reason): MatchReportModel
    {
        return MatchReportModel::create([
            'id' => (string) Str::uuid(),
            'match_id' => $match->id,
            'result' => MatchResult::PlayerOneWin->value,
            'player_1_score' => 20,
            'player_2_score' => 5,
            'reported_by_id' => $reportedById,
            'reported_at' => now()->subDay(),
            'disputed_by_id' => $disputedById,
            'dispute_reason' => $reason,
            'disputed_at' => $disputedById === null ? null : now()->subDay(),
        ]);
    }

    /**
     * The person's own registration: of the account, or of a guest with the address.
     */
    private function registrationOf(PersonalDataSubject $subject, TournamentModel $tournament, string $name, string $email): ParticipantModel
    {
        return $subject->isAccount()
            ? ParticipantModel::create([
                'id' => (string) Str::uuid(),
                'tournament_id' => $tournament->id,
                'user_id' => $subject->userId(),
                'status' => ParticipantStatus::Confirmed->value,
                'fingerprint' => hash('sha256', Str::random()),
                'registered_at' => now()->subDays(2),
            ])
            : $this->guest($tournament, $name, $email);
    }
}
