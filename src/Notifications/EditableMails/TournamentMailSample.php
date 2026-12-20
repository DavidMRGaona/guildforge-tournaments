<?php

declare(strict_types=1);

namespace Modules\Tournaments\Notifications\EditableMails;

use App\Application\Services\TimezoneServiceInterface;

/**
 * The tournament the panel's preview shows (tournaments#212): a made-up one a week from today at
 * 18:00 in the display zone, never a real tournament or person. Its links lead nowhere real.
 */
final readonly class TournamentMailSample
{
    /** A double hyphen: generated slugs never have one, so the preview never links a real tournament */
    public const string SLUG = 'vista-previa--ejemplo';

    public const string CANCELLATION_TOKEN = 'ejemplo';

    public const int CHECK_IN_MINUTES = 30;

    private function __construct(
        public string $name,
        public string $tournament,
        public string $date,
        public string $participantInformation,
    ) {}

    public static function make(): self
    {
        $timezone = app(TimezoneServiceInterface::class);

        return new self(
            name: __('tournaments::messages.emails.editable.sample.name'),
            tournament: __('tournaments::messages.emails.editable.sample.tournament'),
            date: $timezone->format($timezone->today()->modify('+7 days')->setTime(18, 0)),
            participantInformation: __('tournaments::messages.emails.editable.sample.participant_information'),
        );
    }
}
