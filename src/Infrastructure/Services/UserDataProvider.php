<?php

declare(strict_types=1);

namespace Modules\Tournaments\Infrastructure\Services;

use App\Application\Authorization\Services\AuthorizationServiceInterface;
use App\Domain\Profiles\PublicName;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Modules\Tournaments\Application\Services\UserDataProviderInterface;

final readonly class UserDataProvider implements UserDataProviderInterface
{
    public function __construct(
        private AuthorizationServiceInterface $authorization,
    ) {}

    /**
     * @return array{name: string, public_name: string, email: string}|null
     */
    public function getUserInfo(string $userId): ?array
    {
        $user = UserModel::find($userId, ['id', 'name', 'display_name', 'email']);

        if ($user === null) {
            return null;
        }

        return [
            'name' => $user->name,
            'public_name' => $this->publicNameOf($user),
            'email' => $user->email,
        ];
    }

    /**
     * @param  array<string>  $userIds
     * @return array<string, array{name: string, public_name: string, email: string}>
     */
    public function getUsersInfo(array $userIds): array
    {
        if ($userIds === []) {
            return [];
        }

        $users = UserModel::whereIn('id', $userIds)->get(['id', 'name', 'display_name', 'email']);

        $result = [];
        foreach ($users as $user) {
            $result[$user->id] = [
                'name' => $user->name,
                'public_name' => $this->publicNameOf($user),
                'email' => $user->email,
            ];
        }

        return $result;
    }

    public function getPublicName(string $userId): ?string
    {
        $user = UserModel::query()->withTrashed()->whereNull('anonymized_at')->find($userId, ['id', 'display_name']);

        return $user instanceof UserModel ? $this->publicNameOf($user) : null;
    }

    /**
     * The roles in force, as the core decides them: a role paused because it requires
     * membership or two-factor authentication the account lacks is left out.
     *
     * @return array<string>
     */
    public function getUserRoles(string $userId): array
    {
        $user = UserModel::find($userId);

        if ($user === null) {
            return [];
        }

        return $this->authorization->getRoles($user);
    }

    /**
     * @param  array<string>  $roles
     */
    public function userHasAnyRole(string $userId, array $roles): bool
    {
        if ($roles === []) {
            return true;
        }

        $userRoles = $this->getUserRoles($userId);

        return array_intersect($userRoles, $roles) !== [];
    }

    /**
     * @return array{id: string, email_verified: bool}|null
     */
    public function findAccountByEmail(string $email): ?array
    {
        $user = UserModel::query()
            ->whereRaw('lower(email) = ?', [mb_strtolower(trim($email))])
            ->first(['id', 'email_verified_at']);

        if ($user === null) {
            return null;
        }

        return [
            'id' => (string) $user->id,
            'email_verified' => $user->email_verified_at !== null,
        ];
    }

    private function publicNameOf(UserModel $user): string
    {
        return PublicName::isMissing($user->display_name)
            ? __('tournaments::messages.participants.no_public_name')
            : trim((string) $user->display_name);
    }
}
