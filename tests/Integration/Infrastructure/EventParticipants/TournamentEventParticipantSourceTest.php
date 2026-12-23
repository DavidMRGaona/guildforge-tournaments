<?php

declare(strict_types=1);

namespace Modules\Tournaments\Tests\Integration\Infrastructure\EventParticipants;

use App\Application\EventParticipants\DTOs\EventGuestDTO;
use App\Application\EventParticipants\Enums\EventParticipantsOutcome;
use App\Application\EventParticipants\Services\EventParticipantsInterface;
use App\Application\EventParticipants\Services\EventParticipantSourceRegistryInterface;
use App\Application\PersonalData\Services\PersonalDataReaderInterface;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Infrastructure\Persistence\Eloquent\Models\EventModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Str;
use Modules\Tournaments\Domain\Enums\ParticipantStatus;
use Modules\Tournaments\Domain\Enums\TournamentStatus;
use Modules\Tournaments\Infrastructure\EventParticipants\TournamentEventParticipantSource;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\ParticipantModel;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\TournamentModel;
use Modules\Tournaments\Infrastructure\PersonalData\NamedParticipants;
use Modules\Tournaments\Infrastructure\PersonalData\ParticipantEraser;
use Modules\Tournaments\Tests\Support\BuildsProfileTournaments;
use Tests\Support\Modules\ModuleTestCase;
use Tests\Support\SiteNotifications\AssertsNamedPeople;

/**
 * Who took part in an event through its tournament (core#1004): whoever holds a confirmed or
 * checked-in place, with an account or as a guest whose email is confirmed. Never the organizers
 * for being organizers.
 */
final class TournamentEventParticipantSourceTest extends ModuleTestCase
{
    use AssertsNamedPeople;
    use BuildsProfileTournaments;

    protected ?string $moduleName = 'tournaments';

    protected bool $autoEnableModule = true;

    protected function setUp(): void
    {
        parent::setUp();

        $this->useUtcStorage();
    }

    public function test_the_module_registers_the_source(): void
    {
        $this->assertSame(
            'tournaments',
            $this->app->make(EventParticipantSourceRegistryInterface::class)->all()[TournamentEventParticipantSource::class] ?? null,
        );
    }

    public function test_confirmed_and_checked_in_players_take_part_in_the_order_they_registered(): void
    {
        $event = $this->event();
        $tournament = $this->tournament(TournamentStatus::InProgress, [], $event);
        $second = $this->place($tournament, ParticipantStatus::CheckedIn, minutesAgo: 30);
        $first = $this->place($tournament, ParticipantStatus::Confirmed, minutesAgo: 60);
        foreach ([ParticipantStatus::Registered, ParticipantStatus::Withdrawn, ParticipantStatus::Disqualified, ParticipantStatus::Expired] as $status) {
            $this->place($tournament, $status);
        }
        $this->place($this->tournament(TournamentStatus::InProgress), ParticipantStatus::Confirmed);

        $participants = $this->source()->participantsOf($event->id);

        $this->assertSame([$first->user_id, $second->user_id], $participants->userIds);
        $this->assertSame([], $participants->guests);
    }

    public function test_draft_and_cancelled_tournaments_never_took_place(): void
    {
        foreach ([TournamentStatus::Draft, TournamentStatus::Cancelled] as $status) {
            $event = $this->event();
            $tournament = $this->tournament($status, [], $event);
            $this->place($tournament, ParticipantStatus::Confirmed);
            $this->place($tournament, ParticipantStatus::CheckedIn);

            $participants = $this->source()->participantsOf($event->id);

            $this->assertSame([], $participants->userIds, $status->value);
            $this->assertSame([], $participants->guests, $status->value);
        }
    }

    public function test_organizers_take_part_only_when_they_play(): void
    {
        $event = $this->event();
        $tournament = $this->tournament(TournamentStatus::InProgress, [], $event);
        $organizer = UserModel::factory()->create();
        $playingOrganizer = UserModel::factory()->create();
        $tournament->organizers()->attach([$organizer->id, $playingOrganizer->id]);
        $this->place($tournament, ParticipantStatus::Confirmed, $playingOrganizer);

        $this->assertSame([$playingOrganizer->id], $this->source()->participantsOf($event->id)->userIds);
    }

    public function test_guests_take_part_only_with_their_email_confirmed(): void
    {
        $event = $this->event();
        $tournament = $this->tournament(TournamentStatus::InProgress, ['allow_guests' => true], $event);
        $confirmed = $this->guest($tournament, ParticipantStatus::Confirmed, 'Invitada', 'invitada@example.com', confirmed: true, minutesAgo: 20);
        $nameless = $this->guest($tournament, ParticipantStatus::CheckedIn, '  ', 'sin-nombre@example.com', confirmed: true);
        $this->guest($tournament, ParticipantStatus::Confirmed, 'Sin confirmar', 'sin-confirmar@example.com', confirmed: false);
        $this->guest($tournament, ParticipantStatus::Registered, 'Pendiente', 'pendiente@example.com', confirmed: true);
        $this->guest($tournament, ParticipantStatus::Confirmed, 'Mal escrita', 'no-es-un-email', confirmed: true);

        $participants = $this->source()->participantsOf($event->id);

        $this->assertSame([], $participants->userIds);
        $this->assertSame(
            [
                [$confirmed->id, 'Invitada', 'invitada@example.com'],
                [$nameless->id, 'sin-nombre@example.com', 'sin-nombre@example.com'],
            ],
            array_map(
                static fn (EventGuestDTO $guest): array => [$guest->reference, $guest->displayName, $guest->email],
                $participants->guests,
            ),
        );
    }

    /**
     * Whoever has a place and cannot be written to counts from the start (core#1173), so the figure of
     * the event does not change once its guests' retention period is over.
     */
    public function test_guests_count_the_same_before_and_after_their_data_is_erased(): void
    {
        $event = $this->event();
        $tournament = $this->tournament(TournamentStatus::InProgress, ['allow_guests' => true], $event);
        $this->guest($tournament, ParticipantStatus::Confirmed, 'Invitada', 'invitada@example.com', confirmed: true);
        $this->guest($tournament, ParticipantStatus::CheckedIn, 'Invitado', 'invitado@example.com', confirmed: true);
        $this->guest($tournament, ParticipantStatus::Confirmed, 'Sin confirmar', 'sin-confirmar@example.com', confirmed: false);
        $this->guest($tournament, ParticipantStatus::Confirmed, 'Solo un nombre', null, confirmed: true);
        $this->guest($tournament, ParticipantStatus::Confirmed, 'Mal escrita', 'no-es-un-email', confirmed: true);
        $this->guest($tournament, ParticipantStatus::Withdrawn, 'Se fue', 'se-fue@example.com', confirmed: true);
        $player = $this->place($tournament, ParticipantStatus::Confirmed);
        $before = $this->source()->participantsOf($event->id);

        $this->app->make(ParticipantEraser::class)->guests(static fn (Builder $guests): Builder => $guests->where('tournament_id', $tournament->id));
        $after = $this->source()->participantsOf($event->id);

        $this->assertSame([2, 2], [count($before->guests), $before->unidentified]);
        $this->assertSame([0, 4], [count($after->guests), $after->unidentified]);
        $this->assertSame([$player->user_id], $after->userIds);
    }

    /** Their notices go with their data and their place does not: still somebody nobody can name */
    public function test_a_guest_erased_by_request_leaves_the_notices_and_stays_in_the_total(): void
    {
        $event = $this->event();
        $tournament = $this->tournament(TournamentStatus::InProgress, ['allow_guests' => true], $event);
        $guest = $this->guest($tournament, ParticipantStatus::Confirmed, 'Jane Doe', 'jane@example.test', confirmed: true);
        $this->guest($tournament, ParticipantStatus::Confirmed, 'John Doe', 'john@example.test', confirmed: true);
        $named = NamedParticipants::reference($guest->id);
        $this->keepNoticesNaming($named);
        $attendance = fn (): array => [
            ($read = $this->app->make(EventParticipantsInterface::class)->participantsOf($event->id))->outcome,
            count($read->guests),
            $read->unidentified,
            $read->totalCount(),
        ];
        $this->assertSame([EventParticipantsOutcome::Read, 2, 0, 2], $attendance());

        $erased = $this->app->make(PersonalDataReaderInterface::class)->eraseFor(PersonalDataSubject::forEmail('jane@example.test'));

        $this->assertSame([], $erased->failedSources);
        $this->assertNoNoticeNames($named);
        $this->assertSame([EventParticipantsOutcome::Read, 1, 1, 2], $attendance());
    }

    public function test_an_unknown_event_has_nobody(): void
    {
        $participants = $this->source()->participantsOf((string) Str::uuid7());

        $this->assertSame([], $participants->userIds);
        $this->assertSame([], $participants->guests);
    }

    private function source(): TournamentEventParticipantSource
    {
        return $this->app->make(TournamentEventParticipantSource::class);
    }

    private function event(): EventModel
    {
        return EventModel::factory()->published()->create(['start_date' => now()->addDays(3), 'end_date' => now()->addDays(3)->addHours(6)]);
    }

    private function place(TournamentModel $tournament, ParticipantStatus $status, ?UserModel $user = null, int $minutesAgo = 0): ParticipantModel
    {
        return ParticipantModel::create([
            'id' => (string) Str::uuid(),
            'tournament_id' => $tournament->id,
            'user_id' => ($user ?? UserModel::factory()->create())->id,
            'status' => $status->value,
            'registered_at' => now()->subMinutes($minutesAgo),
        ]);
    }

    private function guest(TournamentModel $tournament, ParticipantStatus $status, string $name, ?string $email, bool $confirmed, int $minutesAgo = 10): ParticipantModel
    {
        return ParticipantModel::create([
            'id' => (string) Str::uuid(),
            'tournament_id' => $tournament->id,
            'user_id' => null,
            'guest_name' => $name,
            'guest_email' => $email,
            'status' => $status->value,
            'registered_at' => now()->subMinutes($minutesAgo),
            'email_confirmed_at' => $confirmed ? now()->subMinutes(5) : null,
        ]);
    }
}
