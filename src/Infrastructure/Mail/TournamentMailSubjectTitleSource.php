<?php

declare(strict_types=1);

namespace Modules\Tournaments\Infrastructure\Mail;

use App\Application\Authorization\Services\AuthorizationServiceInterface;
use App\Application\Mail\Contracts\MailSubjectTitleSourceInterface;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Contracts\Auth\Authenticatable;
use Illuminate\Database\Eloquent\Builder;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Modules\Tournaments\Domain\Enums\TournamentStatus;
use Modules\Tournaments\Infrastructure\Persistence\Eloquent\Models\TournamentModel;
use Modules\Tournaments\Notifications\TournamentManagementNotification;

/**
 * What the tournaments somebody muted are called now (core#1229), finished or not. The rule of their
 * page: everybody reads any that is not a draft, a cancelled one too. A draft is named only to its
 * organizers and to whoever sees the list of tournaments in the panel.
 */
final readonly class TournamentMailSubjectTitleSource implements MailSubjectTitleSourceInterface
{
    public function __construct(
        private AuthorizationServiceInterface $authorization,
    ) {}

    public function type(): string
    {
        return TournamentManagementNotification::SUBJECT_TYPE;
    }

    public function titles(array $ids, Authenticatable $account): array
    {
        $ids = array_values(array_filter($ids, Str::isUuid(...)));

        if ($ids === [] || ! $account instanceof UserModel) {
            return [];
        }

        $query = TournamentModel::query()->whereKey($ids);

        if (! $this->seesPanelList($account)) {
            $query->where(static fn (Builder $shown): Builder => $shown
                ->where('status', '!=', TournamentStatus::Draft->value)
                ->orWhereHas('organizers', static fn (Builder $organizers): Builder => $organizers->whereKey($account->id)));
        }

        $titles = [];

        foreach ($query->get(['id', 'name']) as $tournament) {
            $titles[$tournament->id] = $tournament->name;
        }

        return $titles;
    }

    private function seesPanelList(UserModel $account): bool
    {
        return $this->authorization->can($account, 'admin.access')
            && Gate::forUser($account)->allows('viewAny', TournamentModel::class);
    }
}
