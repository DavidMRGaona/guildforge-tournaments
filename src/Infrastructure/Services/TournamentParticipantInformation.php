<?php

declare(strict_types=1);

namespace Modules\Tournaments\Infrastructure\Services;

use App\Domain\Text\ParticipantInformation;
use Modules\Tournaments\Application\Services\TournamentOrganizersInterface;
use Modules\Tournaments\Application\Services\TournamentParticipantInformationInterface;
use Modules\Tournaments\Domain\Entities\Participant;
use Modules\Tournaments\Domain\Repositories\ParticipantRepositoryInterface;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\TournamentModel;

final readonly class TournamentParticipantInformation implements TournamentParticipantInformationInterface
{
    public function __construct(
        private ParticipantRepositoryInterface $participants,
        private TournamentOrganizersInterface $organizers,
    ) {}

    public function textFor(string $tournamentId): ?string
    {
        $text = TournamentModel::query()->whereKey($tournamentId)->value('participant_information');

        return is_string($text) ? $text : null;
    }

    public function linesFor(string $tournamentId, ?string $userId): array
    {
        if ($userId === null || ! $this->seesIt($tournamentId, $userId)) {
            return [];
        }

        return ParticipantInformation::lines($this->textFor($tournamentId));
    }

    private function seesIt(string $tournamentId, string $userId): bool
    {
        $registration = $this->participants->findByUserAndTournament($userId, $tournamentId);

        return ($registration instanceof Participant && $registration->status()->isActive())
            || $this->organizers->isOrganizer($tournamentId, $userId);
    }
}
