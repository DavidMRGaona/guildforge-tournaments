export default {
    tournaments: {
        title: 'Torneos',
        description: 'Información del torneo',

        // Surveys of the tournament (core survey links contract)
        surveys: {
            heading: 'Encuestas',
            manage: 'Encuestas del torneo',
            respond: 'Responder "{title}"',
            results: 'Resultados de "{title}"',
        },

        // The player's own match of the current round (tournament page)
        my_match: {
            title: 'Tu partida',
            table: 'Mesa {number}',
            against: 'contra {name}',
            bye: 'Descansas en esta ronda: el bye te da {points} punto. | Descansas en esta ronda: el bye te da {points} puntos.',
            bye_no_points: 'Descansas en esta ronda: el bye no suma puntos.',
            result: 'Resultado',
            win: 'Gana {name}',
            draw: 'Empate',
            score_of: 'Puntuación de {name}',
            stats_of: 'Estadísticas de {name}',
            optional: 'opcional',
            submit: 'Enviar resultado',
            correct: 'Corregir',
            cancel: 'Cancelar',
            confirm: 'Confirmar',
            dispute: 'Discutir',
            send: 'Enviar',
            reason: 'Motivo',
            reason_help: 'Cuenta a la organización qué pasó en realidad.',
            reason_required: 'Escribe el motivo para que la organización lo revise.',
            send_another: 'Enviar otro resultado',
            reported_by: '{name} ha informado: {result}',
            waiting_for: 'Esperando a que {name} lo confirme: {result}',
            left_from_confirmation:
                'Lo enviaste cuando hacía falta que {name} lo confirmara: {result}. Corrígelo o envíalo de nuevo para que cuente.',
            disputed_without_reason:
                '{name} lo discute. Puedes corregirlo. Si no, decidirá la organización.',
            disputed_by:
                '{name} lo discute: {reason}. Puedes corregirlo. Si no, decidirá la organización.',
            you_disputed: 'Has discutido el resultado: lo revisará la organización.',
            official: 'Resultado: {result}',
            admin_only: 'La organización registrará el resultado de esta partida.',
            not_playing: 'Ya no juegas en este torneo: la organización registrará el resultado.',
            round_pending: 'Podrás informar del resultado cuando empiece la ronda.',
            trusted_hint: 'El resultado contará en cuanto lo envíes.',
            confirmation_hint: '{name} tendrá que confirmarlo.',
            guest_hint: '{name} no tiene cuenta: la organización confirmará el resultado.',
            error: 'No se ha podido enviar. Inténtalo de nuevo.',
        },

        // My tournaments page
        my_tournaments: {
            title: 'Mis torneos',
            subtitle: 'Tus inscripciones y participaciones en torneos',
            browse_tournaments: 'Explorar torneos',
            upcoming: 'Próximos',
            in_progress: 'En curso',
            history: 'Historial',
            empty_title: 'No estás inscrito en ningún torneo',
            empty_description: 'Explora los torneos disponibles y únete a competir',
            no_upcoming: 'No tienes torneos próximos',
            position: 'Posición',
            position_of: '{position}º de {total}',
            points: 'pts',
            next_match: 'Próxima partida',
            round: 'Ronda',
            table: 'Mesa',
            vs: 'vs.',
            bye: 'Descanso',
            check_in_now: 'Hacer check-in',
            until: 'hasta',
            view_tournament: 'Ver torneo',
            view_all: 'Ver todos mis torneos',
            load_more: 'Cargar más ({count})',
        },

        // Public profile of a member
        public_profile: {
            ongoing: 'En curso',
            upcoming: 'Próximos',
            recent: 'Últimos resultados',
            round: 'Ronda {round}',
            position: 'Puesto {position}',
            points: '{points} punto | {points} puntos',
        },

        // Profile section
        profile: {
            tabLabel: 'Torneos',
        },

        // Status labels
        status: {
            draft: 'Borrador',
            registration_upcoming: 'Inscripción próximamente',
            registration_open: 'Inscripción abierta',
            registration_closed: 'Inscripción cerrada',
            in_progress: 'En curso',
            finished: 'Finalizado',
            cancelled: 'Cancelado',
        },

        // Participant status
        participant_status: {
            registered: 'Inscrito',
            confirmed: 'Confirmado',
            checked_in: 'Registrado',
            withdrawn: 'Retirado',
            disqualified: 'Descalificado',
            expired: 'Caducada',
        },

        // Round status
        round_status: {
            pending: 'Pendiente',
            in_progress: 'En curso',
            finished: 'Finalizada',
        },

        // Match result
        match_result: {
            player_one_win: 'Victoria jugador 1',
            player_two_win: 'Victoria jugador 2',
            draw: 'Empate',
            double_loss: 'Doble derrota',
            bye: 'Bye',
            not_played: 'Sin jugar',
        },

        // Record format
        record: {
            win_short: 'V',
            draw_short: 'E',
            loss_short: 'D',
        },

        // Listing page
        listing: {
            subtitle: 'Compite en nuestros torneos',
            filterBy: 'Filtrar por',
            noTournaments: 'No hay torneos disponibles',
            registrationOpen: 'Inscripción abierta',
            startedAt: 'Iniciado el',
            completedAt: 'Finalizado el',
            registrationOpensAt: 'Inscripción desde',
            roundProgress: 'Ronda {current} de {max}',
            viewTournament: 'Ver torneo: {name}',
            filters: {
                all: 'Todos',
                active: 'En curso',
                upcoming: 'Próximos',
                past: 'Finalizados',
            },
        },

        // Public pages
        public: {
            event_tournament: 'Torneo del evento',
            view_tournament: 'Ver torneo',
            participants: 'participantes',
            participants_heading: 'Participantes',
            current_round: 'Ronda actual',
            round_label: 'Ronda {current}/{max}',
            spots_available: 'Plazas disponibles',
            spots_remaining: '{count} plazas disponibles',
            tournament_full: 'Torneo completo',
            register: 'Inscribirse',
            withdraw: 'Cancelar inscripción',
            withdraw_title: 'Cancelar inscripción',
            withdraw_confirm: '¿Estás seguro de que quieres cancelar tu inscripción?',
            gdpr_consent: 'Acepto el tratamiento de mis datos según la',
            data_consent: 'Acepto el tratamiento de mis datos para gestionar mi inscripción',
            privacy_policy: 'política de privacidad',
            already_registered: 'Ya estás inscrito',
            registered_status: 'Estado: {status}',
            check_in_now: 'Hacer check-in',
            check_in_title: 'Check-in',
            guest_check_in_open:
                'Si te inscribiste, haz el check-in con el email de tu inscripción hasta las {time}.',
            guest_check_in_upcoming:
                'El check-in abre el {date} a las {time}. Si te inscribiste, lo harás con el email de tu inscripción.',
            check_in_opens_on: 'El check-in abre el {date} a las {time}.',
            go_to_check_in: 'Ir al check-in',
            registration_open: 'Inscripción abierta',
            registration_upcoming: 'Inscripción próximamente',
            registration_opens_on: 'La inscripción se abre el {date}',
            cannot_register: 'No puedes inscribirte',
            cannot_withdraw: 'No puedes cancelar tu inscripción',
            login_to_register: 'Inicia sesión para inscribirte',
            cannot_register_full: 'El torneo ha completado todas sus plazas.',
            cannot_register_role:
                'Este torneo está reservado a ciertos roles y tu cuenta no tiene ninguno.',
            started_at: 'Iniciado',
            current_round_title: 'Ronda {round} en curso',
            matches_completed: '{completed} de {total} partidas completadas',
            standings: 'Clasificación',
            view_all_standings: 'Ver clasificación completa',
            player: 'Jugador',
            points: 'Puntos',
            record: 'Récord',
            matches: 'Partidas',
            wins: 'V',
            draws: 'E',
            losses: 'D',
            buchholz: 'Buchholz',
            owp: 'OMW%',
            no_standings: 'Aún no hay clasificación disponible',
            standings_description: 'Clasificación del torneo {name}',
            tiebreakers_legend: 'Criterios de desempate',
            buchholz_description: 'Suma de los puntos de todos los oponentes',
            owp_description: 'Porcentaje de victorias de los oponentes',
            rounds: 'Rondas',
            rounds_description: 'Rondas y partidas del torneo {name}',
            no_rounds: 'Aún no se han generado rondas',
            round_number: 'Ronda {number}',
            matches_label: 'partidas',
            no_matches: 'No hay partidas en esta ronda',
            bye: 'Bye (descansa)',
            disputed: 'Discutido',
            pending_confirmation: 'Pendiente de confirmación',
            registered_participants: 'Participantes inscritos',
            no_participants_yet: 'Aún no hay participantes inscritos',
            guest_registration: 'Registro como invitado',
            guest_name: 'Nombre',
            guest_email: 'Correo electrónico',
            registered_successfully: 'Te has inscrito correctamente',
            withdrawn_successfully: 'Has cancelado tu inscripción correctamente',
            registration_error: 'Error al inscribirse',
            session_expired: 'Tu sesión ha caducado. Recarga la página e inténtalo de nuevo.',
            guest_confirmation_hold:
                'Te enviaremos un email para confirmar la inscripción. Si no la confirmas antes del {date}, la plaza se liberará.',
            guest_confirmation_wait:
                'Te enviaremos un email para confirmar la inscripción. Tu plaza no está garantizada hasta que la confirmes.',
            already_registered_here:
                'Ya hay una inscripción desde este navegador para este torneo.',
            sign_in: 'Inicia sesión',
        },

        // Guest cancellation page
        cancellation: {
            title: 'Cancelar inscripción',
            confirm_message:
                '¿Estás seguro de que quieres cancelar tu inscripción en el torneo {tournament}?',
            already_cancelled: 'Tu inscripción ya ha sido cancelada',
            tournament_started: 'El torneo ya ha comenzado: ya no puedes cancelar tu inscripción',
            tournament_cancelled: 'El torneo se ha cancelado',
            confirm_button: 'Sí, cancelar inscripción',
            participant: 'Participante',
            tournament: 'Torneo',
            date: 'Fecha',
            guest: 'Invitado',
            view_tournaments: 'Ver torneos',
        },

        // Guest email confirmation page
        confirmation: {
            title: 'Confirmar inscripción',
            participant: 'Participante',
            tournament: 'Torneo',
            deadline: 'Confírmala antes del {date}',
            wait_notice: 'Tu plaza no está garantizada hasta que la confirmes.',
            confirm_button: 'Confirmar inscripción',
            already_confirmed: 'Tu inscripción ya estaba confirmada.',
            invalid:
                'Este enlace ya no es válido. Si las inscripciones siguen abiertas, puedes volver a apuntarte.',
            view_tournament: 'Ver torneo',
            view_tournaments: 'Ver torneos',
        },

        // Public check-in page
        check_in: {
            title: 'Check-in',
            enter_email: 'Introduce tu email para hacer check-in',
            email: 'Email',
            confirm_attendance: 'Pulsa el botón para confirmar que estás aquí.',
            or_login: 'o inicia sesión',
            submit: 'Hacer check-in',
            success: '¡Check-in realizado!',
            success_time: 'Check-in realizado a las {time}',
            not_allowed: 'El check-in solo está disponible desde administración',
            not_registered: 'No estás inscrito en este torneo',
            window_opens_at: 'El check-in abre el {date} a las {time}',
            window_closed_started: 'El check-in ha cerrado',
            data_consent: 'Acepto el tratamiento de mis datos para hacer el check-in',
            connection_error:
                'No se ha podido completar el check-in. Comprueba tu conexión e inténtalo de nuevo.',
        },
    },
};
