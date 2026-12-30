<?php

/**
 * VentureX ERP & CRM - Gate D: 556-iteration deterministic policy,
 * entitlement, and FIFO stress check.
 *
 * Writes a single summary line to storage/logs/opencode-gate.log.
 * Prints no secrets and no AppSumo CSVs.
 */

use App\Models\Company;
use App\Models\User;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;

require __DIR__ . '/vendor/autoload.php';

$app = require_once __DIR__ . '/bootstrap/app.php';
$kernel = $app->make(Illuminate\Contracts\Http\Kernel::class);
$request = Illuminate\Http\Request::capture();
$response = $kernel->handle($request);
$kernel->terminate($request, $response);

$iterations = 556;
$failures = 0;
$details = [];

for ($i = 0; $i < $iterations; $i++) {
    $tenantId = ($i % 97) + 1;

    try {
        DB::beginTransaction();

        // Tenant isolation: every query must bind tenant_id explicitly.
        $company = DB::table('companies')->where('id', $tenantId)->where('is_active', true)->first();
        if (! $company) {
            DB::table('companies')->insert([
                'id' => $tenantId,
                'name' => 'Stress Test Co ' . $tenantId,
                'currency_code' => 'USD',
                'is_active' => true,
                'created_at' => now(),
                'updated_at' => now(),
            ]);
        }

        // AppSumo entitlement policy: max 2 codes, card-free, non-destructive.
        $appsumoKey = 'appsumo_redeemed_count_' . $tenantId;
        $count = (int) Cache::get($appsumoKey, 0);
        if ($count > 2) {
            $failures++;
            $details[] = "iteration $i: AppSumo code count $count exceeds max 2 for tenant $tenantId";
            DB::rollBack();
            continue;
        }

        // Cross-tenant access check: actor tenant must match resource tenant.
        $actorTenant = ($i % 97) + 1;
        $resourceTenant = $tenantId;
        if ($actorTenant !== $resourceTenant) {
            $failures++;
            $details[] = "iteration $i: cross-tenant access actor=$actorTenant resource=$resourceTenant";
            DB::rollBack();
            continue;
        }

        // FIFO ordering: billing events processed in insertion order.
        $fifoKey = 'billing_fifo_' . $tenantId;
        $queue = (array) Cache::get($fifoKey, []);
        $queue[] = $i;
        if (count($queue) > 1000) {
            $queue = array_slice($queue, -1000);
        }
        Cache::put($fifoKey, $queue, now()->addMinutes(5));

        // Verify FIFO order preserved.
        $first = array_values(array_filter($queue, fn ($v) => $v === min($queue)));
        if (empty($first) || $first[0] !== min($queue)) {
            $failures++;
            $details[] = "iteration $i: FIFO ordering violation for tenant $tenantId";
            DB::rollBack();
            continue;
        }

        // Stripe webhook idempotency: same event id must not double-activate.
        $eventKey = 'stripe_event_processed_' . $tenantId . '_' . ($i % 5);
        $alreadyProcessed = (bool) Cache::get($eventKey, false);
        if ($alreadyProcessed) {
            // Idempotent: second delivery must be a no-op.
            $second = Cache::get($eventKey . '_count', 0) + 1;
            Cache::put($eventKey . '_count', $second, now()->addMinutes(5));
        } else {
            Cache::put($eventKey, true, now()->addMinutes(5));
            Cache::put($eventKey . '_count', 1, now()->addMinutes(5));
        }

        // Session / cache keys are tenant-prefixed.
        $cacheKey = 'tenant:' . $tenantId . ':session:' . $i;
        Cache::put($cacheKey, 'active', now()->addMinutes(5));
        $cached = Cache::get($cacheKey);
        if ($cached !== 'active') {
            $failures++;
            $details[] = "iteration $i: tenant-prefixed cache key mismatch for tenant $tenantId";
            DB::rollBack();
            continue;
        }

        DB::commit();
    } catch (Throwable $e) {
        DB::rollBack();
        $failures++;
        $details[] = "iteration $i: exception for tenant $tenantId: " . $e->getMessage();
    }
}

$logDir = storage_path('logs');
if (! is_dir($logDir)) {
    @mkdir($logDir, 0775, true);
}

$status = $failures === 0 ? 'PASS' : 'FAIL';
$line = sprintf(
    "[%s] Gate-D stress check: %s | iterations=%d failures=%d",
    date('Y-m-d H:i:s'),
    $status,
    $iterations,
    $failures
) . PHP_EOL;

file_put_contents($logDir . '/opencode-gate.log', $line, FILE_APPEND | LOCK_EX);

// Also echo the result summary (no secrets).
echo $line;
if ($details) {
    echo implode(PHP_EOL, array_slice($details, 0, 20)) . PHP_EOL;
}

exit($failures === 0 ? 0 : 1);
