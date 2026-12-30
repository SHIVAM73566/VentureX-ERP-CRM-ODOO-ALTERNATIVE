<?php

namespace App\Services\Billing;

use App\Support\StripeUrlGuard;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Retrieves a Checkout Session from Stripe's API using the server secret so a
 * returning browser can be credited even if a webhook has not yet been
 * registered. Only a session with payment_status=paid and matching tenant
 * metadata is ever returned.
 */
class StripeSessionVerifier
{
    /**
     * @return array<string, mixed>|null a verified paid PLG session
     */
    public function verifiedPaidPlgSession(string $sessionId, int $expectedCompanyId): ?array
    {
        if (! preg_match('/^cs_(test|live)_[A-Za-z0-9]+$/', $sessionId)) {
            return null;
        }
        $secret = trim((string) config('services.stripe.secret', ''));
        if ($secret === '') {
            throw new RuntimeException('Stripe is not connected yet.');
        }

        $response = Http::timeout(20)
            ->retry(2, 200, null, false)
            ->withToken($secret)
            ->get(StripeUrlGuard::apiBase().'/v1/checkout/sessions/'.rawurlencode($sessionId));

        if (! $response->successful()) {
            logger()->warning('stripe.session_verify.failed', [
                'status' => $response->status(),
                'company_id' => $expectedCompanyId,
            ]);

            return null;
        }

        $session = $response->json();
        if (! is_array($session) || ($session['id'] ?? null) !== $sessionId) {
            return null;
        }
        if (($session['payment_status'] ?? null) !== 'paid'
            || (string) data_get($session, 'metadata.plg') !== '1') {
            return null;
        }

        $companyId = data_get($session, 'metadata.company_id') ?? data_get($session, 'client_reference_id');
        if (! is_scalar($companyId) || (int) $companyId !== $expectedCompanyId) {
            return null;
        }
        if (! is_array(config('plans.tiers.'.(string) data_get($session, 'metadata.plan_key')))) {
            return null;
        }

        return $session;
    }
}
