<?php

declare(strict_types=1);

namespace App\Sentinel;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Throwable;

/**
 * Request guard for Sentinel.
 *
 * Detection always fails open so a keyring or cache fault cannot take the ERP
 * down. Enforcement (ban checks, block/throttle responses) only happens when
 * sentinel.mode is "enforce".
 */
final class SentinelGuard
{
    public function __construct(private readonly Sentinel $sentinel) {}

    public function handle(Request $request, Closure $next)
    {
        if (config('sentinel.enabled', true) !== true || $this->sentinel->allowlisted($request)) {
            return $next($request);
        }

        $banned = false;
        $result = null;

        try {
            $banned = $this->sentinel->enforcing()
                && Cache::has($this->sentinel->banKey($request));

            if (! $banned) {
                $result = $this->sentinel->evaluate($request);
            }
        } catch (Throwable $e) {
            report($e);

            return $next($request);
        }

        // Denial is returned outside the try/catch above: HttpException thrown
        // by abort() must never be swallowed into a fail-open response.
        if ($banned) {
            return $this->deny($request, 403);
        }

        $deny = null;

        if ($this->sentinel->enforcing()) {
            if ($result['action'] === 'block') {
                $deny = 403;
            } elseif ($result['action'] === 'throttle'
                && $this->sentinel->hit('slow:'.sha1($this->sentinel->banKey($request)), 60) > 10) {
                $deny = 429;
            }
        }

        if ($result['action'] !== 'allow') {
            try {
                $this->sentinel->record('threat', $request, $result['score'], $result['rules'], $result['action']);
            } catch (Throwable $e) {
                report($e);
            }
        }

        if ($deny !== null) {
            if ($deny === 403) {
                try {
                    $this->sentinel->contain($request);
                } catch (Throwable $e) {
                    report($e);
                }
            }

            return $this->deny($request, $deny);
        }

        $actor = $request->user()?->getAuthIdentifier() ?? $request->ip();
        $response = $next($request);

        if ($response->getStatusCode() === 403) {
            try {
                $this->sentinel->hit("403:$actor", 600);
            } catch (Throwable $e) {
                report($e);
            }
        }

        return $response;
    }

    private function deny(Request $request, int $status)
    {
        if ($request->expectsJson() || $request->is('api/*')) {
            return response()->json(['message' => 'Request denied.'], $status);
        }

        abort($status, 'Request denied.');
    }
}
