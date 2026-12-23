<?php

declare(strict_types=1);

return [
    'categories' => [
        'section' => 'Tournaments',
        'registrations' => [
            'label' => 'My registrations',
            'description' => 'Registration, confirmation, withdrawal, disqualification and tournament cancelled.',
            'reason' => 'It confirms something you did or changes your plans in a tournament.',
        ],
        'results' => [
            'label' => 'Results of my matches',
            'description' => 'A result reported by your opponent or disputed.',
            'reason' => 'They ask you to confirm or correct a result.',
        ],
        'reminders' => [
            'label' => 'Reminders before the tournament',
            'description' => 'A notice before a tournament you are registered for starts.',
        ],
        'management' => [
            'label' => 'Tournament management',
            'description' => 'Registrations, withdrawals and disputed results of the tournaments you manage, only in the website notices.',
        ],
    ],
    'subjects' => [
        'tournament' => 'Tournament',
    ],
];
