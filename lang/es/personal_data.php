<?php

declare(strict_types=1);

return [
    // The name left in place of a guest's once their data is erased
    'anonymous_guest' => 'Invitado/a',

    'values' => [
        'none' => 'No consta',
        'yes' => 'Sí',
        'no' => 'No',
    ],

    'outcomes' => [
        'win' => 'Victoria',
        'loss' => 'Derrota',
    ],

    'participants' => [
        'label' => 'Inscripciones en torneos',
        'categories' => [
            'registrations' => 'Inscripciones en torneos: nombre y email de quien se inscribe sin cuenta, estado, fechas y resultados',
            'registrations_purpose' => 'Gestionar la plaza, avisar de lo que afecta a la inscripción y publicar las rondas y la clasificación',
            'browser' => 'Huella cifrada de la conexión y el navegador desde los que se hace la inscripción',
            'browser_purpose' => 'Detectar inscripciones repetidas. Se borra cuando empieza el torneo',
        ],
        'record' => 'Inscripción en :tournament',
        'round' => 'Ronda :number',
        'score' => 'Tanteo: :score',
        'table' => 'Mesa :number',
        'text_by_opponent' => 'Hay un motivo escrito por tu rival (:date)',
        'text_by_organization' => 'Hay un motivo escrito por la organización (:date)',
        'fields' => [
            'event_date' => 'Fecha del evento',
            'status' => 'Estado',
            'name' => 'Nombre',
            'email' => 'Email',
            'email_confirmed_at' => 'Email confirmado',
            'registered_at' => 'Fecha de inscripción',
            'checked_in_at' => 'Hora de check-in',
            'browser' => 'Huella del navegador',
            'browser_kept' => 'Se guarda hasta que empiece el torneo',
            'position' => 'Puesto',
            'points' => 'Puntos',
        ],
    ],

    'results' => [
        'label' => 'Resultados de torneos',
        'categories' => [
            'results' => 'Resultados que la persona comunica, confirma, no acepta o cambia, con lo que escribe al hacerlo',
            'results_purpose' => 'Registrar los resultados de cada ronda y saber quién los ha cambiado y por qué',
        ],
        'records' => [
            'reported' => 'Resultado comunicado en :tournament',
            'confirmed' => 'Resultado confirmado en :tournament',
            'disputes' => 'Resultado no aceptado en :tournament',
            'changes' => 'Cambio de resultado en :tournament',
        ],
        'fields' => [
            'round' => 'Ronda',
            'at' => 'Fecha',
            'outcome' => 'Resultado',
            'score' => 'Tanteo',
            'action' => 'Acción',
            'previous_outcome' => 'Resultado anterior',
            'previous_score' => 'Tanteo anterior',
            'new_outcome' => 'Resultado nuevo',
            'new_score' => 'Tanteo nuevo',
            'own_stats' => 'Tus estadísticas',
            'reason' => 'Motivo',
        ],
    ],

    'organizers' => [
        'label' => 'Organización de torneos',
        'categories' => [
            'organization' => 'Torneos que la persona organiza y email al que llegan sus avisos',
            'organization_purpose' => 'Saber quién lleva cada torneo y avisar de inscripciones, bajas y resultados no aceptados',
        ],
        'records' => [
            'organized' => 'Organización de :tournament',
            'notices' => 'Avisos de :tournament',
        ],
        'fields' => [
            'event_date' => 'Fecha del evento',
            'email' => 'Email que recibe los avisos',
        ],
    ],
];
