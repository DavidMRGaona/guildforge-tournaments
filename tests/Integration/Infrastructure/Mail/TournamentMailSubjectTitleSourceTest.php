<?php

declare(strict_types=1);

namespace Modules\Tournaments\Tests\Integration\Infrastructure\Mail;

use App\Application\Mail\Contracts\MailSubjectTitleSourceInterface;
use App\Infrastructure\Persistence\Eloquent\Models\EventModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Modules\Tournaments\Domain\Enums\TournamentStatus;
use Modules\Tournaments\Infrastructure\Mail\TournamentMailSubjectTitleSource;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\TournamentModel;
use Modules\Tournaments\Tests\Support\BuildsProfileTournaments;
use Modules\Tournaments\Tests\Support\GrantsPermissions;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\Support\Mail\MailSubjectTitleSourceTestCase;

/**
 * What a muted tournament is called now (core#1229): the contract's checks, and who reads the name
 * of a draft.
 */
final class TournamentMailSubjectTitleSourceTest extends MailSubjectTitleSourceTestCase
{
    use BuildsProfileTournaments;
    use GrantsPermissions;

    protected ?string $moduleName = 'tournaments';

    protected function mailSubjectTitleSource(): MailSubjectTitleSourceInterface
    {
        return $this->app->make(TournamentMailSubjectTitleSource::class);
    }

    protected function createTitledSubject(UserModel $account): string
    {
        return $this->tournament(TournamentStatus::InProgress)->id;
    }

    protected function createTitledSubjectHiddenFrom(UserModel $account): string
    {
        return $this->tournament(TournamentStatus::Draft)->id;
    }

    protected function changeSubjectTitle(string $id): string
    {
        TournamentModel::query()->findOrFail($id)->update(['name' => 'Copa del norte']);

        return 'Copa del norte';
    }

    /**
     * @return iterable<string, array{TournamentStatus}>
     */
    public static function shownStatuses(): iterable
    {
        foreach (TournamentStatus::cases() as $status) {
            if ($status !== TournamentStatus::Draft) {
                yield $status->value => [$status];
            }
        }
    }

    #[DataProvider('shownStatuses')]
    public function test_anybody_reads_the_name_of_a_tournament_whose_page_opens(TournamentStatus $status): void
    {
        $tournament = $this->tournament($status, ['name' => 'Copa del sur']);
        $user = UserModel::factory()->create();

        $this->get(route('tournaments.show', $tournament->slug))->assertOk();
        $this->assertSame('Copa del sur', $this->mailSubjectTitleFor($user, $tournament->id));
    }

    /** Its page does not ask for the event either */
    public function test_the_name_does_not_wait_for_the_event_to_be_published(): void
    {
        $event = EventModel::factory()->create(['is_published' => false]);
        $tournament = $this->tournament(TournamentStatus::RegistrationOpen, ['name' => 'Copa del sur'], $event);

        $this->get(route('tournaments.show', $tournament->slug))->assertOk();
        $this->assertSame('Copa del sur', $this->mailSubjectTitleFor(UserModel::factory()->create(), $tournament->id));
    }

    public function test_only_its_organizers_and_whoever_sees_the_panel_list_read_the_name_of_a_draft(): void
    {
        $draft = $this->tournament(TournamentStatus::Draft, ['name' => 'Copa secreta']);
        $organizer = UserModel::factory()->create();
        $draft->organizers()->attach($organizer->id);
        $this->tournament(TournamentStatus::Draft)->organizers()->attach(($other = UserModel::factory()->create())->id);

        $this->get(route('tournaments.show', $draft->slug))->assertNotFound();
        $this->assertSame('Copa secreta', $this->mailSubjectTitleFor($organizer, $draft->id));
        $this->assertSame('Copa secreta', $this->mailSubjectTitleFor($this->userWith('admin.access', 'tournaments:tournaments.view_any'), $draft->id));
        $this->assertNull($this->mailSubjectTitleFor($this->userWith('tournaments:tournaments.view_any'), $draft->id));
        $this->assertNull($this->mailSubjectTitleFor($other, $draft->id));
        $this->assertNull($this->mailSubjectTitleFor($this->userWith('admin.access', 'tournaments:tournaments.report_results'), $draft->id));
    }
}
