<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Symfony\Component\HttpFoundation\Response;

class ForceHttps
{
    public function handle(Request $request, Closure $next): Response
    {
        // Local development stays on HTTP. In production, APP_URL must be an
        // HTTPS URL; URL generation and Stripe return URLs follow that value.
        if (! app()->isProduction()
            || strtolower((string) parse_url((string) config('app.url'), PHP_URL_SCHEME)) !== 'https') {
            return $next($request);
        }

        // The health check and signature-verified Stripe webhook must never be
        // turned into redirects. A 301/302 on a webhook is interpreted as a
        // failed delivery by Stripe.
        if ($request->is('up') || $request->is('billing/stripe/webhook')) {
            return $next($request);
        }

        // Behind a load balancer, X-Forwarded-Proto is trusted only when the
        // proxy IP is listed in TRUSTED_PROXIES.
        if (! $request->isSecure()) {
            return redirect()->secure($request->getRequestUri());
        }

        return $next($request);
    }
}
