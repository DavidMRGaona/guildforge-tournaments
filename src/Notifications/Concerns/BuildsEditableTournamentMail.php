<?php

declare(strict_types=1);

namespace Modules\Tournaments\Notifications\Concerns;

use App\Application\Mail\Content\DTOs\ResolvedMailContentDTO;
use App\Application\Mail\Content\Services\EditableMailContentInterface;
use App\Domain\Mail\Content\MailContentDocument;
use App\Notifications\Support\ParticipantInformationMail;
use Illuminate\Notifications\Messages\MailMessage;
use Modules\Tournaments\Application\Services\TournamentParticipantInformationInterface;
use Modules\Tournaments\Notifications\EditableMails\TournamentMailSample;

/**
 * What the participant mails editable from the panel share (tournaments#212): the content the
 * association wrote, or the unsaved one of the panel's preview, and the tournament's «Información
 * para los inscritos», both read when the mail is built in the queue worker. The using class
 * declares `$participantName`, `$tournamentName` and `$tournamentId` (null for a notification
 * queued before it existed).
 */
trait BuildsEditableTournamentMail
{
    /** The panel's preview: this unsaved content (null: the original text) and sample data */
    private bool $previewing = false;

    private ?MailContentDocument $previewDocument = null;

    private function previewing(?MailContentDocument $document): static
    {
        $this->previewing = true;
        $this->previewDocument = $document;

        return $this;
    }

    /**
     * What every participant mail may name: values are plain text, the core escapes them. The
     * tournament's link falls back to the list for a mail queued before it knew its slug.
     *
     * @return array<string, string>
     */
    private function tournamentValues(?string $eventDate, ?string $tournamentSlug): array
    {
        return [
            'name' => $this->participantName,
            'tournament' => $this->tournamentName,
            'date' => $eventDate ?? '',
            'tournament_url' => $tournamentSlug !== null ? route('tournaments.show', $tournamentSlug) : route('tournaments.index'),
        ];
    }

    /**
     * @param  array<string, string>  $values
     */
    private function editableContent(string $key, array $values): ResolvedMailContentDTO
    {
        $editable = app(EditableMailContentInterface::class);

        if (! $this->previewing) {
            return $editable->for($key, $values);
        }

        return $this->previewDocument instanceof MailContentDocument
            ? $editable->resolve($key, $this->previewDocument, $values)
            : ResolvedMailContentDTO::original();
    }

    /**
     * The tournament's information for participants as it is now (a reminder sent days after it was
     * queued shows the text in force), right before the association's text; nothing without text.
     */
    private function addParticipantInformation(MailMessage $mail): MailMessage
    {
        if ($this->previewing) {
            return ParticipantInformationMail::addTo($mail, TournamentMailSample::make()->participantInformation);
        }

        // ?? like isset(): a notification queued before this property existed comes back without it
        $tournamentId = $this->tournamentId ?? null;

        return $tournamentId === null
            ? $mail
            : ParticipantInformationMail::addTo($mail, app(TournamentParticipantInformationInterface::class)->textFor($tournamentId));
    }
}
