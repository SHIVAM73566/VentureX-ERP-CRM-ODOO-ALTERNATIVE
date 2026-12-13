<?php

use App\Sentinel\Sentinel;
use App\Services\CompanyContext;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Route;

/*
|--------------------------------------------------------------------------
| Sentinel routes
|--------------------------------------------------------------------------
| Decoy endpoints carry no real data and always return 404. Telemetry is
| restricted to super administrators; every query is tenant-scoped unless
| the operator holds the cross-tenant permission.
*/

$decoy = function (Request $request, Sentinel $sentinel) {
    if (! $sentinel->allowlisted($request)) {
        rescue(function () use ($request, $sentinel): void {
            $sentinel->record(
                'CRITICAL_INTRUSION',
                $request,
                90,
                ['honeypot'],
                $sentinel->enforcing() ? 'contain' : 'monitor',
            );
        });

        // A link planted on another site must not be able to log out or ban a victim.
        if ($sentinel->enforcing() && $request->headers->get('Sec-Fetch-Site') !== 'cross-site') {
            rescue(fn () => $sentinel->contain($request));
        }
    }

    return response()->json(['message' => 'Not found.'], 404);
};

Route::middleware('web')->group(function () use ($decoy): void {
    Route::get('api/internal/db-dump', $decoy);
    Route::get('api/v1/superadmin-config', $decoy);
});

Route::middleware(['web', 'auth', 'role:super_admin', 'two_factor', 'throttle:30,1'])
    ->get('api/security/live-telemetry', function (Request $request) {
        $data = $request->validate([
            'type' => 'nullable|in:threat,CRITICAL_INTRUSION,ai_prompt,incident,proposal',
            'min_score' => 'nullable|integer|min:0|max:100',
        ]);

        $query = DB::table('sentinel_events');

        if ($attribute = config('sentinel.tenant_attribute')) {
            if (! $request->user()->can('security.view-all')) {
                $tenant = $request->user()->{$attribute};
                abort_if($tenant === null, 403);
                $query->where('tenant_id', (string) $tenant);
            }
        }

        $query->when($data['type'] ?? null, fn ($q, $value) => $q->where('type', $value))
            ->when($data['min_score'] ?? null, fn ($q, $value) => $q->where('score', '>=', $value));

        $day = (clone $query)->where('created_at', '>=', now()->subDay());
        $page = $query->orderByDesc('seq')->paginate(25, ['seq', 'type', 'score', 'payload', 'created_at']);

        return response()->json([
            'mode' => config('sentinel.mode'),
            'last_24h' => [
                'events' => (clone $day)->count(),
                'critical' => (clone $day)->where('score', '>=', config('sentinel.thresholds.block'))->count(),
                'honeypot' => (clone $day)->where('type', 'CRITICAL_INTRUSION')->count(),
            ],
            'events' => $page,
        ]);
    })->name('security.sentinel.telemetry');

Route::middleware(['auth', 'throttle:30,1'])
    ->post('api/security/rag-feedback', function (Request $request) {
        $data = $request->validate([
            'pipeline' => 'required|string|max:80',
            'query_hash' => 'nullable|string|size:64',
            'rating' => 'required|integer|in:-1,1',
            'comment' => 'nullable|string|max:1000',
        ]);

        DB::table('sentinel_rag_feedback')->insert([
            'pipeline_key' => $data['pipeline'],
            'query_hash' => $data['query_hash'] ?? hash('sha256', (string) $request->input('question', '')),
            'rating' => (int) $data['rating'],
            'comment' => $data['comment'] ?? null,
            'tenant_id' => CompanyContext::id() !== null
                ? (string) CompanyContext::id()
                : null,
            'user_id' => $request->user()?->getAuthIdentifier(),
            'created_at' => now(),
        ]);

        return response()->json(['success' => true]);
    })->name('security.sentinel.rag-feedback');
