<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Symfony\Component\HttpFoundation\Response;
use Throwable;

/**
 * Assigns a validated correlation ID to every request and echoes it in the
 * X-Request-ID response header and structured log context. Callers may supply
 * their own ID when it is a short, safe token; otherwise a UUID is generated.
 */
class AssignRequestId
{
    public function handle(Request $request, Closure $next): Response
    {
        $incoming = (string) $request->headers->get('X-Request-ID', '');
        $requestId = preg_match('/^[A-Za-z0-9._:-]{1,64}$/', $incoming) === 1
            ? $incoming
            : (string) Str::uuid();

        $request->headers->set('X-Request-ID', $requestId);

        try {
            Log::shareContext(['request_id' => $requestId]);
        } catch (Throwable) {
            // Logging must never break a request.
        }

        $response = $next($request);
        $response->headers->set('X-Request-ID', $requestId);

        return $response;
    }
}
