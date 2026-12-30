<?php

namespace App\Support;

use RuntimeException;

/**
 * Validates every URL that can either carry the Stripe bearer token or be
 * used as a post-checkout redirect. Configuration is trusted only when it
 * matches a narrow allowlist; anything else fails closed.
 */
final class StripeUrlGuard
{
    public static function apiBase(): string
    {
        $base = rtrim((string) config('services.stripe.api_base', 'https://api.stripe.com'), '/');
        $allowed = array_map(
            fn ($value) => rtrim((string) $value, '/'),
            (array) config('services.stripe.api_base_allowed', ['https://api.stripe.com'])
        );

        if (! in_array($base, $allowed, true)) {
            throw new RuntimeException('Stripe API endpoint is not configured safely.');
        }

        return $base;
    }

    /**
     * Checkout and Billing Portal URLs are Stripe-hosted. A signed upstream
     * response is still validated so a poisoned response cannot be used as an
     * open redirect from a trusted admin URL.
     */
    public static function sessionUrl(string $url): string
    {
        $parts = parse_url($url);

        if ($parts === false
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || trim((string) ($parts['host'] ?? '')) === ''
            || isset($parts['user']) || isset($parts['pass'])
            || (isset($parts['port']) && (int) $parts['port'] !== 443)) {
            throw new RuntimeException('Stripe returned an invalid session URL.');
        }

        $host = strtolower((string) $parts['host']);
        $allowed = array_map(
            fn ($value) => strtolower(trim((string) $value)),
            (array) config('services.stripe.redirect_hosts', ['checkout.stripe.com', 'billing.stripe.com'])
        );

        if (! in_array($host, $allowed, true)) {
            throw new RuntimeException('Stripe returned an invalid session URL.');
        }

        return $url;
    }

    /**
     * Return URLs must stay inside this application. In production they are
     * derived from APP_URL, so a live HTTPS domain works automatically.
     */
    public static function returnUrl(?string $configured, string $fallback): string
    {
        $configured = trim((string) $configured);
        $appHost = strtolower(trim((string) parse_url((string) config('app.url'), PHP_URL_HOST)));

        if ($configured === '') {
            if (app()->environment('production')) {
                return self::assertProductionFallback($fallback);
            }
            $fallbackHost = strtolower(trim((string) parse_url($fallback, PHP_URL_HOST)));
            $localAllowed = array_filter(array_map(
                fn ($value) => strtolower(trim((string) $value)),
                array_merge([$appHost], (array) config('services.stripe.return_hosts', []))
            ));

            if ($fallbackHost === '' || ! in_array($fallbackHost, $localAllowed, true)) {
                throw new RuntimeException('Stripe return URL is not configured safely.');
            }

            return $fallback;
        }

        $parts = parse_url($configured);
        if ($parts === false
            || ! in_array(strtolower((string) ($parts['scheme'] ?? '')), ['http', 'https'], true)
            || trim((string) ($parts['host'] ?? '')) === ''
            || isset($parts['user']) || isset($parts['pass'])) {
            throw new RuntimeException('Stripe return URL is not configured safely.');
        }

        $host = strtolower((string) $parts['host']);
        $scheme = strtolower((string) ($parts['scheme'] ?? ''));

        if (app()->environment('production')) {
            // A localhost URL left over from local setup must never send a
            // paying customer back to 127.0.0.1. Fall back to APP_URL instead.
            if (in_array($host, ['localhost', '127.0.0.1', '::1'], true)) {
                return self::assertProductionFallback($fallback);
            }

            if ($scheme !== 'https' || ($appHost !== '' && $host !== $appHost)) {
                throw new RuntimeException('Stripe return URL must be HTTPS on the configured APP_URL host.');
            }

            return $configured;
        }

        $allowed = array_filter(array_map(
            fn ($value) => strtolower(trim((string) $value)),
            array_merge(
                [$appHost, strtolower(trim((string) parse_url($fallback, PHP_URL_HOST)))],
                (array) config('services.stripe.return_hosts', [])
            )
        ));

        if (! in_array($host, $allowed, true)) {
            throw new RuntimeException('Stripe return URL is not configured safely.');
        }

        return $configured;
    }

    protected static function assertProductionFallback(string $fallback): string
    {
        $parts = parse_url($fallback);

        if ($parts === false
            || strtolower((string) ($parts['scheme'] ?? '')) !== 'https'
            || trim((string) ($parts['host'] ?? '')) === '') {
            throw new RuntimeException('APP_URL must use HTTPS in production before accepting Stripe payments.');
        }

        return $fallback;
    }
}
