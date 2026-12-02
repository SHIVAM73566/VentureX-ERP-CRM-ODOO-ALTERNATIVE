<?php

namespace App\Policies;

use App\Models\Company;
use App\Models\User;
use App\Support\PlatformAdmin;

class CompanyPolicy
{
    public function viewAny(User $user): bool
    {
        return app(PlatformAdmin::class)->is($user)
            || $user->hasPermissionTo('companies.view');
    }

    public function view(User $user, Company $company): bool
    {
        return $this->ownOrPlatform($user, $company) && $user->hasPermissionTo('companies.view');
    }

    public function create(User $user): bool
    {
        return app(PlatformAdmin::class)->is($user);
    }

    public function update(User $user, Company $company): bool
    {
        return $this->ownOrPlatform($user, $company) && $user->hasPermissionTo('companies.edit');
    }

    public function delete(User $user, Company $company): bool
    {
        return app(PlatformAdmin::class)->is($user)
            && $user->hasPermissionTo('companies.delete');
    }

    protected function ownOrPlatform(User $user, Company $company): bool
    {
        return app(PlatformAdmin::class)->is($user)
            || (int) $company->id === (int) $user->company_id;
    }
}
