<?php

namespace App\Http\Controllers;

use Illuminate\Http\JsonResponse;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Queue;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Str;
use Throwable;

/**
 * Dependency-aware probes.
 *
 * /healthz is a pure liveness probe (no dependencies, safe for Kubernetes).
 * /health is a readiness probe: it checks the database, cache and queue
 * configuration and returns 503 while any dependency is unavailable.
 * Exception messages are deliberately never returned to the caller.
 */
class HealthController extends Controller
{
    public function live(): JsonResponse
    {
        return response()->json([
            'status' => 'ok',
            'app' => config('app.name'),
            'time' => now()->toIso8601String(),
        ]);
    }

    public function ready(): JsonResponse
    {
        $checks = [
            'database' => $this->databaseCheck(),
            'cache' => $this->cacheCheck(),
            'queue' => $this->queueCheck(),
        ];

        $healthy = ! in_array(false, array_column($checks, 'ok'), true);

        return response()->json([
            'status' => $healthy ? 'ok' : 'error',
            'checks' => $checks,
            'time' => now()->toIso8601String(),
        ], $healthy ? 200 : 503);
    }

    /** @return array{ok: bool, error?: string} */
    private function databaseCheck(): array
    {
        try {
            DB::select('select 1');

            return ['ok' => true];
        } catch (Throwable) {
            return ['ok' => false, 'error' => 'database unavailable'];
        }
    }

    /** @return array{ok: bool, error?: string} */
    private function cacheCheck(): array
    {
        try {
            $key = 'health:probe:'.Str::random(16);
            Cache::put($key, 'ok', 10);
            $value = Cache::get($key);
            Cache::forget($key);

            return ['ok' => $value === 'ok' ? true : false];
        } catch (Throwable) {
            return ['ok' => false, 'error' => 'cache unavailable'];
        }
    }

    /** @return array{ok: bool, error?: string} */
    private function queueCheck(): array
    {
        try {
            $connection = Queue::connection();
            $driver = method_exists($connection, 'getDriverName') ? (string) $connection->getDriverName() : 'unknown';

            // The sync driver executes inline and has no backing store; it is
            // healthy as long as it can be resolved. Database-backed queues
            // additionally require their jobs table.
            if ($driver === 'database' && ! Schema::hasTable('jobs')) {
                return ['ok' => false, 'error' => 'queue jobs table missing'];
            }

            return ['ok' => true];
        } catch (Throwable) {
            return ['ok' => false, 'error' => 'queue unavailable'];
        }
    }
}
