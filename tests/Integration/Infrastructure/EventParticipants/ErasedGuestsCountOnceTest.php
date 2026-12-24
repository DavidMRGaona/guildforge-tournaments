<?php

declare(strict_types=1);

namespace Modules\Tournaments\Tests\Integration\Infrastructure\EventParticipants;

use App\Application\EventParticipants\DTOs\EventGuestDTO;
use App\Application\EventParticipants\DTOs\EventParticipantsDTO;
use App\Application\EventParticipants\Enums\EventParticipantsOutcome;
use App\Application\EventParticipants\Services\EventParticipantsInterface;
use App\Application\EventParticipants\Services\EventParticipantSourceRegistryInterface;
use App\Application\PersonalData\Services\PersonalDataReaderInterface;
use App\Application\Privacy\Services\RetentionPolicyInterface;
use App\Domain\PeriodActivities\ValueObjects\ActivityPeriod;
use App\Domain\PersonalData\ValueObjects\PersonalDataSubject;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use DateTimeImmutable;
use Illuminate\Database\Eloquent\Builder;
use Modules\Tournaments\Domain\Enums\ParticipantStatus;
use Modules\Tournaments\Domain\Enums\TournamentStatus;
use Modules\Tournaments\Domain\Repositories\ParticipantRepositoryInterface;
use Modules\Tournaments\Infrastructure\PeriodActivities\TournamentPeriodActivitySource;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\ParticipantModel;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\TournamentModel;
use Modules\Tournaments\Infrastructure\PersonalData\ParticipantEraser;
use Modules\Tournaments\Infrastructure\Services\GuestAnonymizer;
use Modules\Tournaments\Tests\Support\BuildsPersonalData;
use Tests\Support\EventParticipants\FakeEventParticipantSource;
use Tests\Support\Modules\ModuleTestCase;
use Tests\Support\Privacy\FakeRetentionPolicy;

/**
 * The people of an event do not add up when the data of its guests is erased (core#1281): one who
 * still counts through another registration is marked, and left out of the ones nobody can name. An
 * event has one tournament at most, so the other registration is always another module's or the
 * one of an account. Read with the core's own reader.
 */
final class ErasedGuestsCountOnceTest extends ModuleTestCase
{
    use BuildsPersonalData;

    private const string ANA = 'ana@example.com';

    protected ?string $moduleName = 'tournaments';

    protected bool $autoEnableModule = true;

    /** Another module's source */
    private FakeEventParticipantSource $others;

    protected function setUp(): void
    {
        parent::setUp();

        $this->others = new FakeEventParticipantSource;
        $this->app->instance(FakeEventParticipantSource::class, $this->others);
        $this->app->make(EventParticipantSourceRegistryInterface::class)->register(FakeEventParticipantSource::class, 'game-tables');
    }

    public function test_a_guest_another_module_still_names_is_marked_and_the_total_does_not_change(): void
    {
        $tournament = $this->finishedTournament(['completed_at' => now()->subDays(91)]);
        $ana = $this->guest($tournament);
        $luis = $this->guest($tournament, 'Luis Pérez', 'luis@example.com');
        $this->alsoNamed($tournament, 'Ana@Example.com');
        $this->assertSame(2, $this->total($tournament));

        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::defaults());
        $this->app->make(GuestAnonymizer::class)->run();

        $this->assertNull($ana->refresh()->guest_email);
        $this->assertTrue($ana->counted_elsewhere);
        $this->assertNull($luis->refresh()->guest_email);
        $this->assertFalse($luis->counted_elsewhere);
        $this->assertSame(2, $this->total($tournament));

        // The other module erases theirs later, when nobody else names them: it counts from then on
        $this->others->set($tournament->event_id, new EventParticipantsDTO(unidentified: 1));
        $this->assertSame(2, $this->total($tournament));
    }

    public function test_a_guest_nobody_else_names_still_counts_through_the_tournament(): void
    {
        $tournament = $this->finishedTournament();
        $ana = $this->guest($tournament);
        $this->alsoNamed($tournament, 'luis@example.com');

        $this->eraseGuestsOf($tournament);

        $this->assertFalse($ana->refresh()->counted_elsewhere);
        $this->assertSame(2, $this->total($tournament));
    }

    public function test_a_guest_who_also_came_with_their_account_is_marked(): void
    {
        $user = UserModel::factory()->create(['email' => self::ANA]);
        $here = $this->finishedTournament();
        $this->enroll($here, $user);
        $elsewhere = $this->finishedTournament();
        $this->others->set($elsewhere->event_id, new EventParticipantsDTO([(string) $user->id]));

        foreach ([$here, $elsewhere] as $tournament) {
            $ana = $this->guest($tournament);
            $this->assertSame(1, $this->total($tournament));

            $this->eraseGuestsOf($tournament);

            $this->assertTrue($ana->refresh()->counted_elsewhere);
            $this->assertSame(1, $this->total($tournament));
        }
    }

    /** The account is the last thing erased, so its address is still there when the module asks */
    public function test_somebody_who_leaves_after_coming_with_their_account_and_as_a_guest_counts_once(): void
    {
        $user = UserModel::factory()->create(['email' => self::ANA, 'email_verified_at' => now()]);
        $tournament = $this->finishedTournament();
        $this->enroll($tournament, $user);
        $guest = $this->guest($tournament);
        $this->assertSame(1, $this->total($tournament));

        $this->eraseByRequest(PersonalDataSubject::forAccount((string) $user->id, self::ANA));

        $this->assertNotNull($user->refresh()->anonymized_at);
        $this->assertTrue($guest->refresh()->counted_elsewhere);
        $this->assertSame(1, $this->total($tournament));
    }

    public function test_a_request_by_address_counts_the_same_guest_in_each_event(): void
    {
        $alone = $this->finishedTournament();
        $shared = $this->finishedTournament();
        $first = $this->guest($alone);
        $second = $this->guest($shared);
        $this->guest($shared, 'Luis Pérez', 'luis@example.com');
        $this->alsoNamed($shared, self::ANA);

        $this->eraseByRequest(PersonalDataSubject::forEmail(self::ANA));

        $this->assertNull($first->refresh()->guest_email);
        $this->assertFalse($first->counted_elsewhere);
        $this->assertTrue($second->refresh()->counted_elsewhere);
        $this->assertSame(1, $this->total($alone));
        $this->assertSame(2, $this->total($shared));
    }

    public function test_whoever_was_in_no_list_is_never_asked_about(): void
    {
        $tournament = $this->finishedTournament();
        $guests = [
            $this->guest($tournament, attributes: ['status' => ParticipantStatus::Withdrawn->value]),
            $this->guest($tournament, attributes: ['status' => ParticipantStatus::Registered->value]),
            $this->guest($tournament, 'Eva Ruiz', 'eva@example.com', ['email_confirmed_at' => null]),
            $this->guest($tournament, 'Solo un nombre', null),
            $this->guest($tournament, 'Mal escrita', 'no-es-un-email'),
        ];
        $draft = $this->tournament(TournamentStatus::Draft);
        $guests[] = $this->guest($draft);
        $this->alsoNamed($tournament, self::ANA, 'eva@example.com');
        $this->alsoNamed($draft, self::ANA);

        $this->eraseGuestsOf($tournament);
        $this->eraseGuestsOf($draft);

        $this->assertSame([], $this->others->asked);
        foreach ($guests as $guest) {
            $this->assertNotNull($guest->refresh()->anonymized_at);
            $this->assertFalse($guest->counted_elsewhere);
        }
        // Two of another module, and the two with a place who never had an address to be told apart by
        $this->assertSame(4, $this->total($tournament));
    }

    /**
     * The place given up by the request itself counts nowhere: asked about it, the person would be
     * taken for one who still goes.
     */
    public function test_a_place_the_request_withdraws_is_given_up_before_asking(): void
    {
        $user = UserModel::factory()->create(['name' => 'Ana García', 'email' => self::ANA, 'email_verified_at' => now()]);
        $tournament = $this->tournament(TournamentStatus::RegistrationOpen, ['allow_guests' => true]);
        $guest = $this->guest($tournament);
        $this->alsoNamed($tournament, self::ANA);

        $this->eraseByRequest(PersonalDataSubject::forAccount((string) $user->id, self::ANA));

        $this->assertSame(ParticipantStatus::Withdrawn, $guest->refresh()->status);
        $this->assertNull($guest->guest_email);
        $this->assertFalse($guest->counted_elsewhere);
        $this->assertSame([], $this->others->asked);
        $this->assertSame(1, $this->total($tournament));
    }

    /** The account took it over: the person counts by it, whoever else names the address */
    public function test_a_registration_an_account_took_over_is_never_marked(): void
    {
        $tournament = $this->finishedTournament();
        $sentAt = now()->subDays(3);
        $this->enroll($tournament, UserModel::factory()->create(['email' => self::ANA]))->update(['confirmation_sent_at' => $sentAt]);
        $claimed = $this->guest($tournament, attributes: [
            'status' => ParticipantStatus::Withdrawn->value,
            'cancellation_token' => null,
            'confirmation_token' => null,
            'confirmation_sent_at' => $sentAt,
        ]);
        $this->alsoNamed($tournament, self::ANA);

        $this->app->instance(RetentionPolicyInterface::class, FakeRetentionPolicy::defaults());
        $this->app->make(GuestAnonymizer::class)->run();

        $this->assertNull($claimed->refresh()->guest_email);
        $this->assertFalse($claimed->counted_elsewhere);
        $this->assertSame([], $this->others->asked);
        $this->assertSame(1, $this->total($tournament));
    }

    public function test_the_figures_of_the_tournament_itself_do_not_change(): void
    {
        $tournament = $this->finishedTournament();
        $tournament->event?->update(['start_date' => now()->subDays(2), 'end_date' => now()->subDays(2)->addHours(6)]);
        $ana = $this->guest($tournament);
        $this->playMatch($tournament, $ana, $this->guest($tournament, 'Luis Pérez', 'luis@example.com'));
        $this->recalculateStandings($tournament);
        $this->alsoNamed($tournament, self::ANA);
        $figures = function () use ($tournament): array {
            $participants = $this->app->make(ParticipantRepositoryInterface::class);
            $period = new ActivityPeriod(new DateTimeImmutable('-3 days'), new DateTimeImmutable('+1 day'));

            return [
                $participants->countActiveByTournament($tournament->id),
                count($participants->findPlayableByTournament($tournament->id)),
                count($participants->findWhoPlayed($tournament->id)),
                $this->app->make(TournamentPeriodActivitySource::class)->activities($period)[0]->attendance->people?->count(),
            ];
        };
        $this->assertSame([2, 2, 2, 2], $figures());

        $this->eraseGuestsOf($tournament);

        $this->assertTrue($ana->refresh()->counted_elsewhere);
        $this->assertSame([2, 2, 2, 2], $figures());
    }

    public function test_erasing_again_changes_nothing_stored(): void
    {
        $tournament = $this->finishedTournament();
        $ana = $this->guest($tournament);
        $this->guest($tournament, 'Luis Pérez', 'luis@example.com');
        $this->alsoNamed($tournament, self::ANA);
        $this->eraseGuestsOf($tournament);
        $stored = static fn (): array => ParticipantModel::query()->orderBy('id')->get()->map->getAttributes()->all();
        $erased = $stored();
        $this->assertTrue($ana->refresh()->counted_elsewhere);

        // Even when nobody else names them any more
        $this->others->set($tournament->event_id, new EventParticipantsDTO);
        $this->travel(1)->day();
        $this->eraseGuestsOf($tournament);
        $this->eraseByRequest(PersonalDataSubject::forEmail(self::ANA));

        $this->assertSame($erased, $stored());
    }

    /** Another module's participants, each with one of these addresses */
    private function alsoNamed(TournamentModel $tournament, string ...$emails): void
    {
        $this->others->set($tournament->event_id, new EventParticipantsDTO(guests: array_map(
            static fn (string $email): EventGuestDTO => new EventGuestDTO('table-'.$email, 'En una mesa', $email),
            array_values($emails),
        )));
    }

    private function eraseGuestsOf(TournamentModel $tournament): void
    {
        $this->app->make(ParticipantEraser::class)->guests(static fn (Builder $guests): Builder => $guests->where('tournament_id', $tournament->id));
    }

    private function eraseByRequest(PersonalDataSubject $subject): void
    {
        $this->assertSame([], $this->app->make(PersonalDataReaderInterface::class)->eraseFor($subject)->failedSources);
    }

    private function total(TournamentModel $tournament): int
    {
        $read = $this->app->make(EventParticipantsInterface::class)->participantsOf($tournament->event_id);
        $this->assertSame(EventParticipantsOutcome::Read, $read->outcome);

        return $read->totalCount();
    }
}
