<?php

namespace App\Support;

use App\Models\User;
use Spatie\Permission\Models\Role;

/**
 * Roles are global Spatie records while users are tenant-scoped. A tenant
 * administrator may manage only roles that are local to their own tenant;
 * the privileged super_admin role is always reserved for platform admins.
 */
class RoleTenantGuard
{
    public function tenantLocal(Role $role, User $user): bool
    {
        $companyId = (int) $user->company_id;

        if ($companyId === 0 || $role->name === 'super_admin') {
            return false;
        }

        return ! $role->users()
            ->where(function ($query) use ($companyId) {
                $query->where('company_id', '!=', $companyId)
                    ->orWhereNull('company_id');
            })
            ->exists();
    }
}
