<?php

declare(strict_types=1);

// Only what tournaments#212 added: any other key falls back to the site's fallback locale (APP_FALLBACK_LOCALE)
return [
    'config' => [
        'participant_information' => 'Information for participants',
        'participant_information_help' => 'What belongs to this tournament: list format, what to bring, when to arrive. It goes with the registration, approval and reminder mails (guests included) and shows on the tournament page, only to whoever is registered and its organizers. Text with links, up to 1,000 characters. It can be changed at any time, also once the tournament is published. This text is not deleted when somebody\'s personal data is: if you write down a person\'s contact details, remove them yourself.',
    ],

    'emails' => [
        'editable' => [
            'registration_received' => [
                'label' => 'Registration received',
                'description' => 'To whoever registers, when their registration waits for the organizers to approve it.',
            ],
            'registration_confirmed' => [
                'label' => 'Registration confirmed',
                'description' => 'To whoever registers, when their registration is done without waiting for the organizers.',
            ],
            'registration_approved' => [
                'label' => 'Registration approved',
                'description' => 'To whoever registered, when the organizers approve their registration.',
            ],
            'reminder' => [
                'label' => 'Tournament reminder',
                'description' => 'To every participant, a few hours before the tournament starts.',
            ],
            'tournament_cancelled' => [
                'label' => 'Tournament cancelled',
                'description' => 'To every participant, when the organizers cancel the tournament.',
            ],
            'placeholders' => [
                'name' => 'Name of the participant',
                'tournament' => 'Tournament name',
                'date' => 'Date and time of the event',
                'tournament_url' => 'Link to the tournament page',
            ],
            'variants' => [
                'account' => 'With an account',
                'guest' => 'Guest',
            ],
            'sample' => [
                'name' => 'Ana',
                'tournament' => 'Spring tournament',
                'participant_information' => 'Bring your army list printed. Tables open at 9:30.',
            ],
        ],
    ],
];
