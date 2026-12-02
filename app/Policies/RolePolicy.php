<?php

namespace App\Policies;

use App\Models\User;
use App\Support\PlatformAdmin;
use App\Support\RoleTenantGuard;
use Spatie\Permission\Models\Role;

class RolePolicy
{
    public function viewAny(User $user): bool
    {
        return $this->privileged($user);
    }

    public function view(User $user, Role $role): bool
    {
        return $this->privileged($user)
            && (app(PlatformAdmin::class)->is($user) || app(RoleTenantGuard::class)->tenantLocal($role, $user));
    }

    public function create(User $user): bool
    {
        // A new role has no users yet, so it cannot alter another tenant.
        return $this->privileged($user);
    }

    public function update(User $user, Role $role): bool
    {
        return $this->privileged($user)
            && (app(PlatformAdmin::class)->is($user) || app(RoleTenantGuard::class)->tenantLocal($role, $user));
    }

    public function delete(User $user, Role $role): bool
    {
        return $this->privileged($user)
            && (app(PlatformAdmin::class)->is($user) || app(RoleTenantGuard::class)->tenantLocal($role, $user));
    }

    protected function privileged(User $user): bool
    {
        return $user->hasRole('super_admin')
            || $user->hasPermissionTo('roles.view')
            || $user->hasPermissionTo('roles.create')
            || $user->hasPermissionTo('roles.edit')
            || $user->hasPermissionTo('roles.delete');
    }
}
