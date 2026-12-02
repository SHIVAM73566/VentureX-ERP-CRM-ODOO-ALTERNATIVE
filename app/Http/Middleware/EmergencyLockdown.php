<?php

namespace App\Http\Middleware;

use App\Services\CompanyContext;
use App\Services\SecurityStateService;
use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

/**
 * Emergency Security Mode: blocks access to the application except for
 * exempted routes and super administrators, until it is lifted.
 */
class EmergencyLockdown
{
    public function handle(Request $request, Closure $next): Response
    {
        // Before the one-time installer completes there is no cache/audit
        // schema yet. Let the installer run; lockdown applies afterwards.
        if (! file_exists(storage_path('.installed'))) {
            return $next($request);
        }

        $companyId = (int) CompanyContext::id();

        if (! SecurityStateService::lockdownEnabled($companyId)) {
            return $next($request);
        }

        // The tenant's own super admins may still reach the controls to lift
        // the lockdown. A super admin from another company never qualifies.
        $user = $request->user();
        if ($user
            && $user->hasRole('super_admin')
            && (int) $user->company_id === $companyId
        ) {
            return $next($request);
        }

        $except = config('security.lockdown.except', []);
        if ($request->routeIs(...$except)) {
            return $next($request);
        }

        abort(503, 'Emergency security mode is active. Contact your administrator.');
    }
}
