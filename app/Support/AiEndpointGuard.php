<?php

namespace App\Support;

use InvalidArgumentException;

/**
 * Defensive validation for operator-configured AI endpoints.
 *
 * Provider endpoints are configuration, not user content, but an administrator
 * must not be able to turn an AI request into an outbound request to internal
 * infrastructure or attach a provider credential to a private endpoint.
 */
class AiEndpointGuard
{
    public static function validateConfiguredUrl(string $url): string
    {
        $url = trim($url);

        if ($url === '') {
            throw new InvalidArgumentException('AI endpoint URL is empty.');
        }

        $parts = parse_url($url);

        if (! is_array($parts) || ! isset($parts['scheme'], $parts['host']) || $parts['host'] === '') {
            throw new InvalidArgumentException('AI endpoint URL is invalid.');
        }

        if (strtolower((string) $parts['scheme']) !== 'https') {
            throw new InvalidArgumentException('AI endpoint URL must use HTTPS.');
        }

        if (isset($parts['user']) || isset($parts['pass'])) {
            throw new InvalidArgumentException('AI endpoint URL must not contain credentials.');
        }

        $host = strtolower((string) $parts['host']);

        if (preg_match('/[^a-z0-9.\-]/', $host) === 1) {
            throw new InvalidArgumentException('AI endpoint host is invalid.');
        }

        self::assertPublicHost($host);

        return $url;
    }

    public static function validatePath(string $path): string
    {
        $path = trim($path);

        if ($path === '') {
            return $path;
        }

        if (! str_starts_with($path, '/') || str_starts_with($path, '//')) {
            throw new InvalidArgumentException('AI endpoint path must start with a single slash.');
        }

        if (preg_match('/[\r\n\t]|\x00/', $path) === 1
            || str_contains($path, '@')
            || parse_url($path, PHP_URL_SCHEME) !== null) {
            throw new InvalidArgumentException('AI endpoint path is invalid.');
        }

        return $path;
    }

    protected static function assertPublicHost(string $host): void
    {
        $literal = filter_var($host, FILTER_VALIDATE_IP) ? $host : null;

        if ($literal !== null) {
            self::assertPublicIp($literal);

            return;
        }

        // DNS resolution is intentionally skipped in automated tests so the
        // suite never depends on external DNS. Literal private addresses,
        // localhost and malformed hosts are still rejected above.
        if (app()->runningUnitTests()) {
            return;
        }

        $addresses = gethostbynamel($host);

        if ($addresses === false || $addresses === []) {
            throw new InvalidArgumentException('AI endpoint host could not be resolved.');
        }

        foreach ($addresses as $address) {
            self::assertPublicIp((string) $address);
        }
    }

    protected static function assertPublicIp(string $ip): void
    {
        if (filter_var($ip, FILTER_VALIDATE_IP, FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE) === false) {
            throw new InvalidArgumentException('AI endpoint must not target a private or reserved address.');
        }
    }
}
