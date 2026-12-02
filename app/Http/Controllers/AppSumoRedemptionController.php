<?php

namespace App\Http\Controllers;

use App\Services\AppSumoRedemptionService;
use App\Services\AuditLogger;
use App\Services\CompanyContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;

/**
 * Card-free AppSumo redemption for every signed-in buyer.
 *
 * The admin settings form stays where it is, but it is hidden behind the
 * super_admin role and the configure permission. AppSumo reviewers could not
 * find a code field there, so the same service is exposed on the dashboard
 * with only the normal auth/two-factor guards.
 */
class AppSumoRedemptionController extends Controller
{
    public function redeem(Request $request, AppSumoRedemptionService $appsumo): RedirectResponse
    {
        $validated = $request->validate([
            'appsumo_code' => ['required', 'string', 'max:128'],
        ]);

        $companyId = CompanyContext::id();
        if (! $companyId) {
            return redirect()->route('dashboard')->with('error', 'No company context available.');
        }

        $result = $appsumo->redeem($companyId, trim($validated['appsumo_code']));

        AuditLogger::log('update', 'appsumo_code', null, ['action' => 'dashboard_redeem'], [
            'ok' => $result['ok'],
            'count' => $result['count'] ?? null,
            'tier' => $result['tier'] ?? null,
        ]);

        return redirect()->route('dashboard')->with(
            $result['ok'] ? 'success' : 'error',
            $result['message']
        );
    }
}
