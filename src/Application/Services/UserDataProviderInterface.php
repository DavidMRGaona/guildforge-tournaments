<?php

declare(strict_types=1);

namespace Modules\Tournaments\Application\Services;

interface UserDataProviderInterface
{
    /**
     * `name` is the account's own name: only for the person and for the organization. Anybody else
     * reads `public_name`, which never identifies an account that has not chosen one (#228).
     *
     * @return array{name: string, public_name: string, email: string}|null
     */
    public function getUserInfo(string $userId): ?array;

    /**
     * @param  array<string>  $userIds
     * @return array<string, array{name: string, public_name: string, email: string}>
     */
    public function getUsersInfo(array $userIds): array;

    /**
     * The `public_name` of getUserInfo(), also of an account already deactivated, whose withdrawal is still
     * told. Null for one that was erased or never existed.
     */
    public function getPublicName(string $userId): ?string;

    /**
     * @return array<string>
     */
    public function getUserRoles(string $userId): array;

    /**
     * @param  array<string>  $roles
     */
    public function userHasAnyRole(string $userId, array $roles): bool;

    /**
     * The account using the email, compared without case.
     *
     * @return array{id: string, email_verified: bool}|null
     */
    public function findAccountByEmail(string $email): ?array;
}
