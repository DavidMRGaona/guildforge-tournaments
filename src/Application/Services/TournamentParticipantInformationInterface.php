<?php

declare(strict_types=1);

namespace Modules\Tournaments\Application\Services;

/**
 * «Información para los inscritos» of a tournament (tournaments#212): what changes with each
 * tournament («trae la lista impresa»), written in the panel and drawn with the core's rules
 * (App\Domain\Text\ParticipantInformation). It may carry contact or access details, so only the
 * participants and the organizers see it.
 */
interface TournamentParticipantInformationInterface
{
    /**
     * The text as written now, for a mail built in the queue worker; null without text or tournament.
     */
    public function textFor(string $tournamentId): ?string;

    /**
     * The lines for the tournament's page: only for a person with an active registration (registered,
     * confirmed or checked in) or among its organizers; an empty list for anybody else, visitors included.
     *
     * @return list<list<array{text: string, href: string|null}>>
     */
    public function linesFor(string $tournamentId, ?string $userId): array;
}
