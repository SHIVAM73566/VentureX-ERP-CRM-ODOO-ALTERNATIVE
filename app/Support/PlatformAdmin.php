<?php

namespace App\Support;

use App\Models\User;

/**
 * Platform administrators are deliberately distinct from tenant super admins.
 *
 * Their identities come from explicit configuration rather than a mutable
 * database role, so a tenant administrator cannot promote themselves or
 * another tenant's user into the global control plane.
 */
class PlatformAdmin
{
    public function is(User $user): bool
    {
        if (! $user->hasRole('super_admin')) {
            return false;
        }

        $emails = array_filter(array_map(
            'strtolower',
            array_map('trim', explode(',', (string) config('platform.admin_emails', '')))
        ));

        return in_array(strtolower((string) $user->email), $emails, true);
    }
}
