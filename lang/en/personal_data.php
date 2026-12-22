<?php

declare(strict_types=1);

return [
    // The name left in place of a guest's once their data is erased
    'anonymous_guest' => 'Guest',

    'values' => [
        'none' => 'Not recorded',
        'yes' => 'Yes',
        'no' => 'No',
    ],

    'outcomes' => [
        'win' => 'Win',
        'loss' => 'Loss',
    ],

    'participants' => [
        'label' => 'Tournament registrations',
        'categories' => [
            'registrations' => 'Tournament registrations: name and email of whoever signs up without an account, status, dates and results',
            'registrations_purpose' => 'Managing the place, telling about anything that affects the registration and publishing rounds and standings',
            'browser' => 'Encrypted trace of the connection and browser the registration was made from',
            'browser_purpose' => 'Spotting repeated registrations. It is deleted when the tournament starts',
        ],
        'record' => 'Registration in :tournament',
        'round' => 'Round :number',
        'score' => 'Score: :score',
        'table' => 'Table :number',
        'text_by_opponent' => 'Your opponent wrote a reason (:date)',
        'text_by_organization' => 'The organizers wrote a reason (:date)',
        'fields' => [
            'event_date' => 'Event date',
            'status' => 'Status',
            'name' => 'Name',
            'email' => 'Email',
            'email_confirmed_at' => 'Email confirmed',
            'registered_at' => 'Registration date',
            'checked_in_at' => 'Check-in time',
            'browser' => 'Browser trace',
            'browser_kept' => 'Kept until the tournament starts',
            'position' => 'Position',
            'points' => 'Points',
        ],
    ],

    'results' => [
        'label' => 'Tournament results',
        'categories' => [
            'results' => 'Results the person reports, confirms, does not accept or changes, with what they write when doing it',
            'results_purpose' => 'Recording the results of each round and knowing who changed them and why',
        ],
        'records' => [
            'reported' => 'Result reported in :tournament',
            'confirmed' => 'Result confirmed in :tournament',
            'disputes' => 'Result not accepted in :tournament',
            'changes' => 'Result changed in :tournament',
        ],
        'fields' => [
            'round' => 'Round',
            'at' => 'Date',
            'outcome' => 'Result',
            'score' => 'Score',
            'action' => 'Action',
            'previous_outcome' => 'Previous result',
            'previous_score' => 'Previous score',
            'new_outcome' => 'New result',
            'new_score' => 'New score',
            'own_stats' => 'Your figures',
            'reason' => 'Reason',
        ],
    ],

    'organizers' => [
        'label' => 'Tournaments organized',
        'categories' => [
            'organization' => 'Tournaments the person organizes and the email their notices go to',
            'organization_purpose' => 'Knowing who runs each tournament and telling them about registrations, withdrawals and results not accepted',
        ],
        'records' => [
            'organized' => 'Organizing :tournament',
            'notices' => 'Notices of :tournament',
        ],
        'fields' => [
            'event_date' => 'Event date',
            'email' => 'Email the notices go to',
        ],
    ],
];
