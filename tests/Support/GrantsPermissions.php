<?php

declare(strict_types=1);

namespace Modules\Tournaments\Tests\Support;

use App\Infrastructure\Persistence\Eloquent\Models\PermissionModel;
use App\Infrastructure\Persistence\Eloquent\Models\RoleModel;
use App\Infrastructure\Persistence\Eloquent\Models\UserModel;
use Illuminate\Support\Str;

/**
 * Accounts whose only role holds the given permissions.
 */
trait GrantsPermissions
{
    private function userWith(string ...$keys): UserModel
    {
        $role = RoleModel::create(['name' => 'role-'.Str::lower(Str::random(6)), 'display_name' => 'Rol de ejemplo']);

        foreach ($keys as $key) {
            // "module:resource.action" for a module permission, "resource.action" for a core one
            $parts = explode(':', $key, 2);
            $module = isset($parts[1]) ? $parts[0] : null;
            [$resource, $action] = explode('.', $parts[1] ?? $parts[0], 2);
            $permission = PermissionModel::firstOrCreate(
                ['key' => $key],
                ['label' => $key, 'resource' => $resource, 'action' => $action, 'module' => $module],
            );
            $role->permissions()->attach($permission->id);
        }

        $user = UserModel::factory()->create();
        $user->roles()->attach($role->id);

        return $user;
    }
}
