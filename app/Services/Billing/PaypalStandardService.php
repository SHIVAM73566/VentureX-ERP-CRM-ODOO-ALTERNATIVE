<?php

namespace App\Services\Billing;

use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * PayPal Standard hosted checkout and IPN verification.
 *
 * No PayPal API password, access token or client secret is required or stored.
 * The merchant's non-secret business email comes from server config, and the
 * `custom` field carrying tenant/plan identifiers is HMAC-signed so an IPN
 * cannot be redirected to another tenant or tier.
 */
class PaypalStandardService
{
    private const CUSTOM_TTL_SECONDS = 86400;

    public function businessEmail(): string
    {
        return trim((string) config('services.paypal.business_email', ''));
    }

    public function ready(): bool
    {
        return filter_var($this->businessEmail(), FILTER_VALIDATE_EMAIL) !== false;
    }

    public function isSandbox(): bool
    {
        return (bool) config('services.paypal.sandbox', false);
    }

    public function checkoutUrl(): string
    {
        return $this->isSandbox()
            ? 'https://www.sandbox.paypal.com/cgi-bin/webscr'
            : 'https://www.paypal.com/cgi-bin/webscr';
    }

    /**
     * @return array<string, string>
     */
    public function buildCheckoutFields(int $companyId, string $planKey, bool $annual = false): array
    {
        $tier = config('plans.tiers.'.$planKey);
        if (! is_array($tier) || $companyId <= 0) {
            throw new RuntimeException('Unknown billing tier.');
        }
        if (! $this->ready()) {
            throw new RuntimeException('PayPal business email is not configured on this server.');
        }

        return [
            'cmd' => '_xclick',
            'business' => $this->businessEmail(),
            'item_name' => 'VentureX ERP & CRM — '.(string) $tier['name'],
            'item_number' => $planKey,
            'amount' => number_format((float) $tier['price_usd'], 2, '.', ''),
            'currency_code' => 'USD',
            'no_shipping' => '1',
            'no_note' => '1',
            'rm' => '1',
            'notify_url' => route('billing.paypal.ipn'),
            'return' => route('billing.paypal.return'),
            'cancel_return' => route('billing.paypal.cancel'),
            'custom' => $this->signCustom([
                'c' => $companyId,
                'p' => $planKey,
                'a' => $annual ? 1 : 0,
                't' => time(),
                'n' => bin2hex(random_bytes(6)),
            ]),
        ];
    }

    /**
     * Parse and authenticate the signed `custom` field from an IPN.
     *
     * @return array{c: int, p: string, a: int}|null
     */
    public function parseCustom(string $custom): ?array
    {
        $parts = explode('.', $custom, 2);
        if (count($parts) !== 2 || $parts[0] === '' || ! ctype_xdigit($parts[1])) {
            return null;
        }
        if (! hash_equals(hash_hmac('sha256', $parts[0], $this->signingKey()), $parts[1])) {
            return null;
        }

        $decoded = base64_decode(strtr($parts[0], '-_', '+/'), true);
        if ($decoded === false) {
            return null;
        }
        $data = json_decode($decoded, true);
        if (! is_array($data)
            || ! isset($data['c'], $data['p'], $data['t'])
            || ! ctype_digit((string) $data['c'])
            || ! is_string($data['p'])
            || ! is_int($data['t'])
            || abs(time() - $data['t']) > self::CUSTOM_TTL_SECONDS
            || ! is_array(config('plans.tiers.'.$data['p']))
        ) {
            return null;
        }

        return [
            'c' => (int) $data['c'],
            'p' => $data['p'],
            'a' => ($data['a'] ?? 0) === 1 ? 1 : 0,
        ];
    }

    /**
     * Verify the raw IPN body with PayPal itself before trusting any field.
     *
     * @return array<string, mixed>|null parsed IPN fields, or null if invalid
     */
    public function verifyIpn(string $rawBody): ?array
    {
        if ($rawBody === '' || strlen($rawBody) > 16384) {
            return null;
        }
        parse_str($rawBody, $fields);
        if (! is_array($fields) || ! $this->matchesBusiness($fields)) {
            return null;
        }

        $endpoint = $this->isSandbox()
            ? (string) config('services.paypal.sandbox_ipn_url')
            : (string) config('services.paypal.live_ipn_url');
        $allowed = [
            'https://ipnpb.paypal.com/cgi-bin/webscr',
            'https://ipnpb.sandbox.paypal.com/cgi-bin/webscr',
        ];
        if (! in_array($endpoint, $allowed, true)) {
            return null;
        }

        try {
            $response = Http::timeout(20)
                ->withHeaders([
                    'Content-Type' => 'application/x-www-form-urlencoded',
                    'User-Agent' => 'VentureX-IPN-Verifier',
                ])
                ->post($endpoint, 'cmd=_notify-validate&'.$rawBody);
        } catch (\Throwable) {
            return null;
        }

        if (! $response->successful() || trim($response->body()) !== 'VERIFIED') {
            return null;
        }

        return $fields;
    }

    /**
     * @param  array<string, mixed>  $fields
     */
    public function matchesBusiness(array $fields): bool
    {
        $expected = strtolower($this->businessEmail());
        $candidates = [];
        foreach (['business', 'receiver_email'] as $key) {
            $value = strtolower(trim((string) ($fields[$key] ?? '')));
            if ($value !== '') {
                $candidates[] = $value;
            }
        }

        return $candidates !== [] && collect($candidates)->every(fn (string $email) => hash_equals($expected, $email));
    }

    private function signCustom(array $payload): string
    {
        $encoded = rtrim(strtr(base64_encode((string) json_encode($payload, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');

        return $encoded.'.'.hash_hmac('sha256', $encoded, $this->signingKey());
    }

    private function signingKey(): string
    {
        $key = trim((string) config('services.paypal.ipn_secret', ''));
        if ($key === '') {
            $key = trim((string) config('app.key', ''));
        }
        if ($key === '') {
            throw new RuntimeException('Application key is required for signed PayPal checkout.');
        }

        return $key;
    }
}
