<?php

declare(strict_types=1);

namespace Modules\Tournaments\Infrastructure\Observers;

use App\Application\Mail\Services\MailSubjectMuteServiceInterface;
use App\Domain\Surveys\Events\SurveySubjectCancelled;
use App\Domain\Text\ParticipantInformation;
use Illuminate\Contracts\Events\ShouldHandleEventsAfterCommit;
use Illuminate\Support\Facades\Log;
use Modules\Tournaments\Domain\Enums\TournamentStatus;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\TournamentModel;
use Modules\Tournaments\Infrastructure\Surveys\TournamentSurveySubjectSource;
use Throwable;

/**
 * A tournament deleted before it ended will never end: a surveys module, if any, drops the
 * surveys prepared for its end (core event). A change to its «Información para los inscritos» is
 * logged once committed (tournaments#212).
 */
final readonly class TournamentObserver implements ShouldHandleEventsAfterCommit
{
    private const string SUBJECT_TYPE = 'tournaments.tournament';

    /**
     * Who wrote the information for participants and when (the log's time), never the text: it may
     * carry contact or access details.
     */
    /**
     * Only a cancelled tournament has a date of cancellation: brought back, it must not count its
     * guests' retention period from the old one.
     */
    public function saving(TournamentModel $tournament): void
    {
        if ($tournament->status !== TournamentStatus::Cancelled && $tournament->cancelled_at !== null) {
            $tournament->cancelled_at = null;
        }
    }

    public function created(TournamentModel $tournament): void
    {
        if (! ParticipantInformation::isEmpty($tournament->participant_information)) {
            $this->logParticipantInformationChange($tournament);
        }
    }

    public function updated(TournamentModel $tournament): void
    {
        if ($tournament->wasChanged('participant_information')) {
            $this->logParticipantInformationChange($tournament);
        }
    }

    public function deleted(TournamentModel $tournament): void
    {
        $this->forgetNotices((string) $tournament->getKey());

        if ($tournament->status->isFinal()) {
            return;
        }

        event(new SurveySubjectCancelled(TournamentSurveySubjectSource::TYPE, (string) $tournament->getKey(), now()->toDateTimeImmutable()));
    }

    private function logParticipantInformationChange(TournamentModel $tournament): void
    {
        Log::info('Tournament participant information changed.', [
            'tournament_id' => (string) $tournament->getKey(),
            'actor_id' => auth()->id(),
        ]);
    }

    /**
     * The bell must not link to a page that is gone: forget the notices about the tournament
     * (and the mutes of it) for everybody.
     */
    private function forgetNotices(string $tournamentId): void
    {
        try {
            app(MailSubjectMuteServiceInterface::class)->forgetSubject(self::SUBJECT_TYPE, $tournamentId);
        } catch (Throwable $exception) {
            Log::warning('Tournaments could not forget the mutes and notices of a deleted tournament.', [
                'tournament_id' => $tournamentId,
                'exception' => $exception->getMessage(),
            ]);
        }
    }
}
