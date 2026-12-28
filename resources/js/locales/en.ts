export default {
    tournaments: {
        title: 'Tournaments',
        description: 'Tournament information',

        // Surveys of the tournament (core survey links contract)
        surveys: {
            heading: 'Surveys',
            manage: 'Tournament surveys',
            respond: 'Answer "{title}"',
            results: 'Results of "{title}"',
        },

        // The player's own match of the current round (tournament page)
        my_match: {
            title: 'Your match',
            table: 'Table {number}',
            against: 'against {name}',
            bye: 'You have a bye this round: it gives you {points} point. | You have a bye this round: it gives you {points} points.',
            bye_no_points: 'You have a bye this round: it gives no points.',
            result: 'Result',
            win: '{name} wins',
            draw: 'Draw',
            score_of: 'Score of {name}',
            stats_of: 'Stats of {name}',
            optional: 'optional',
            submit: 'Send result',
            correct: 'Correct',
            cancel: 'Cancel',
            confirm: 'Confirm',
            dispute: 'Dispute',
            send: 'Send',
            reason: 'Reason',
            reason_help: 'Tell the organizers what really happened.',
            reason_required: 'Write the reason so the organizers can review it.',
            send_another: 'Send another result',
            reported_by: '{name} reported: {result}',
            waiting_for: 'Waiting for {name} to confirm it: {result}',
            left_from_confirmation:
                'You sent it when {name} still had to confirm it: {result}. Correct it or send it again so it counts.',
            disputed_without_reason:
                '{name} disputes it. You may correct it. Otherwise the organizers decide.',
            disputed_by:
                '{name} disputes it: {reason}. You may correct it. Otherwise the organizers decide.',
            you_disputed: 'You disputed the result: the organizers will review it.',
            official: 'Result: {result}',
            admin_only: 'The organizers will record the result of this match.',
            not_playing:
                'You no longer play in this tournament: the organizers will record the result.',
            round_pending: 'You can report the result once the round starts.',
            trusted_hint: 'The result counts as soon as you send it.',
            confirmation_hint: '{name} will have to confirm it.',
            guest_hint: '{name} has no account: the organizers will confirm the result.',
            error: 'It could not be sent. Please try again.',
        },

        // My tournaments page
        my_tournaments: {
            title: 'My tournaments',
            subtitle: 'Your registrations and the tournaments you have played',
            browse_tournaments: 'Browse tournaments',
            upcoming: 'Coming up',
            in_progress: 'Under way',
            history: 'History',
            empty_title: 'You are not registered for any tournament',
            empty_description: 'Browse the tournaments available and join in',
            no_upcoming: 'You have no tournaments coming up',
            position: 'Position',
            position_of: '{position} of {total}',
            points: 'pts',
            next_match: 'Next match',
            round: 'Round',
            table: 'Table',
            vs: 'vs.',
            bye: 'Bye',
            check_in_now: 'Check in',
            until: 'until',
            view_tournament: 'View tournament',
            view_all: 'View all my tournaments',
            load_more: 'Load more ({count})',
        },

        // Public profile of a member
        public_profile: {
            ongoing: 'Under way',
            upcoming: 'Coming up',
            recent: 'Latest results',
            round: 'Round {round}',
            position: 'Place {position}',
            points: '{points} point | {points} points',
        },

        // Profile section
        profile: {
            tabLabel: 'Tournaments',
        },

        // Status labels
        status: {
            draft: 'Draft',
            registration_upcoming: 'Registration opening soon',
            registration_open: 'Registration open',
            registration_closed: 'Registration closed',
            in_progress: 'In progress',
            finished: 'Finished',
            cancelled: 'Cancelled',
        },

        // Participant status
        participant_status: {
            registered: 'Registered',
            confirmed: 'Confirmed',
            checked_in: 'Checked in',
            withdrawn: 'Withdrawn',
            disqualified: 'Disqualified',
            expired: 'Expired',
        },

        // Round status
        round_status: {
            pending: 'Pending',
            in_progress: 'In progress',
            finished: 'Finished',
        },

        // Match result
        match_result: {
            player_one_win: 'Player 1 wins',
            player_two_win: 'Player 2 wins',
            draw: 'Draw',
            double_loss: 'Double loss',
            bye: 'Bye',
            not_played: 'Not played',
        },

        // Record format
        record: {
            win_short: 'W',
            draw_short: 'D',
            loss_short: 'L',
        },

        // Listing page
        listing: {
            subtitle: 'Compete in our tournaments',
            filterBy: 'Filter by',
            noTournaments: 'No tournaments available',
            registrationOpen: 'Registration open',
            startedAt: 'Started on',
            completedAt: 'Completed on',
            registrationOpensAt: 'Registration opens',
            roundProgress: 'Round {current} of {max}',
            viewTournament: 'View tournament: {name}',
            filters: {
                all: 'All',
                active: 'Active',
                upcoming: 'Upcoming',
                past: 'Past',
            },
        },

        // Public pages
        public: {
            event_tournament: 'Event tournament',
            view_tournament: 'View tournament',
            participants: 'participants',
            participants_heading: 'Participants',
            current_round: 'Current round',
            round_label: 'Round {current}/{max}',
            spots_available: 'Spots available',
            spots_remaining: '{count} spots available',
            tournament_full: 'Tournament full',
            register: 'Register',
            withdraw: 'Cancel registration',
            withdraw_title: 'Cancel registration',
            withdraw_confirm: 'Are you sure you want to cancel your registration?',
            gdpr_consent: 'I accept the processing of my data according to the',
            data_consent: 'I accept the processing of my data to manage my registration',
            privacy_policy: 'privacy policy',
            already_registered: 'Already registered',
            registered_status: 'Status: {status}',
            check_in_now: 'Check in',
            check_in_title: 'Check-in',
            guest_check_in_open:
                'If you signed up, check in with the email of your registration until {time}.',
            guest_check_in_upcoming:
                'Check-in opens on {date} at {time}. If you signed up, you will use the email of your registration.',
            check_in_opens_on: 'Check-in opens on {date} at {time}.',
            go_to_check_in: 'Go to check-in',
            registration_open: 'Registration open',
            registration_upcoming: 'Registration opening soon',
            registration_opens_on: 'Registration opens on {date}',
            cannot_register: 'Cannot register',
            cannot_withdraw: 'Cannot cancel registration',
            login_to_register: 'Sign in to register',
            cannot_register_full: 'The tournament has no spots left.',
            cannot_register_role:
                'This tournament is reserved for certain roles and your account has none of them.',
            started_at: 'Started',
            current_round_title: 'Round {round} in progress',
            matches_completed: '{completed} of {total} matches completed',
            standings: 'Standings',
            view_all_standings: 'View full standings',
            player: 'Player',
            points: 'Points',
            record: 'Record',
            matches: 'Matches',
            wins: 'W',
            draws: 'D',
            losses: 'L',
            buchholz: 'Buchholz',
            owp: 'OMW%',
            no_standings: 'No standings available yet',
            standings_description: 'Tournament standings for {name}',
            tiebreakers_legend: 'Tiebreaker criteria',
            buchholz_description: "Sum of all the opponents' points",
            owp_description: "Opponents' match-win percentage",
            rounds: 'Rounds',
            rounds_description: 'Tournament rounds and matches for {name}',
            no_rounds: 'No rounds generated yet',
            round_number: 'Round {number}',
            matches_label: 'matches',
            no_matches: 'No matches in this round',
            bye: 'Bye (resting)',
            disputed: 'Disputed',
            pending_confirmation: 'Pending confirmation',
            registered_participants: 'Registered participants',
            no_participants_yet: 'No participants registered yet',
            guest_registration: 'Guest registration',
            guest_name: 'Name',
            guest_email: 'Email',
            registered_successfully: 'You have registered successfully',
            withdrawn_successfully: 'You have cancelled your registration successfully',
            registration_error: 'Registration error',
            session_expired: 'Your session has expired. Reload the page and try again.',
            guest_confirmation_hold:
                'We will email you to confirm the registration. If you do not confirm it before {date}, the seat will be released.',
            guest_confirmation_wait:
                'We will email you to confirm the registration. Your seat is not guaranteed until you confirm it.',
            already_registered_here:
                'There is already a registration from this browser for this tournament.',
            sign_in: 'Sign in',
        },

        // Guest cancellation page
        cancellation: {
            title: 'Cancel registration',
            confirm_message: 'Are you sure you want to cancel your registration for {tournament}?',
            already_cancelled: 'Your registration has already been cancelled',
            tournament_started:
                'The tournament has already started: you can no longer cancel your registration',
            tournament_cancelled: 'The tournament has been cancelled',
            confirm_button: 'Yes, cancel registration',
            participant: 'Participant',
            tournament: 'Tournament',
            date: 'Date',
            guest: 'Guest',
            view_tournaments: 'View tournaments',
        },

        // Guest email confirmation page
        confirmation: {
            title: 'Confirm registration',
            participant: 'Participant',
            tournament: 'Tournament',
            deadline: 'Confirm it before {date}',
            wait_notice: 'Your place is not guaranteed until you confirm it.',
            confirm_button: 'Confirm registration',
            already_confirmed: 'Your registration was already confirmed.',
            invalid:
                'This link is no longer valid. If registration is still open, you can sign up again.',
            view_tournament: 'View tournament',
            view_tournaments: 'View tournaments',
        },

        // Public check-in page
        check_in: {
            title: 'Check-in',
            enter_email: 'Enter your email to check in',
            email: 'Email',
            confirm_attendance: 'Press the button to confirm you are here.',
            or_login: 'or sign in',
            submit: 'Check in',
            success: 'Checked in!',
            success_time: 'Checked in at {time}',
            not_allowed: 'Check-in is only available from the admin panel',
            not_registered: 'You are not registered for this tournament',
            window_opens_at: 'Check-in opens on {date} at {time}',
            window_closed_started: 'Check-in has closed',
            data_consent: 'I accept the processing of my data to check in',
            connection_error:
                'The check-in could not be completed. Check your connection and try again.',
        },
    },
};
