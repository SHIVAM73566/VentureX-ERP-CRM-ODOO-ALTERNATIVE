<?php

namespace App\Services\Billing;

use App\Support\StripeUrlGuard;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Creates Stripe Checkout sessions for the 5 Billing & Growth tiers using
 * inline price_data, so no STRIPE_PRICE_* mapping is needed for PLG plans.
 * The server-side STRIPE_SECRET is the only credential used and is never
 * rendered into Blade, JavaScript, logs or URLs.
 */
class PlgStripeCheckoutService
{
    public function __construct(protected StripeCustomerBinding $binding) {}

    /**
     * @return array{id: string, url: string}
     */
    public function createSession(int $companyId, string $planKey, bool $annual = false, ?string $email = null): array
    {
        $secret = trim((string) config('services.stripe.secret', ''));
        if ($secret === '') {
            throw new RuntimeException('Stripe is not connected yet. Add STRIPE_SECRET and STRIPE_WEBHOOK_SECRET on the billing server to enable Stripe payments.');
        }
        $tier = config('plans.tiers.'.$planKey);
        if (! is_array($tier) || $companyId <= 0) {
            throw new RuntimeException('Unknown billing tier.');
        }

        $isTrial = in_array($planKey, ['trial_0a', 'trial_0b'], true);
        $mode = $isTrial ? 'payment' : 'subscription';
        $unitAmount = (int) round(((float) $tier['price_usd']) * 100);
        if ($unitAmount <= 0) {
            throw new RuntimeException('This tier is not purchasable.');
        }

        $priceData = [
            'currency' => 'usd',
            'unit_amount' => $unitAmount,
            'product_data' => ['name' => 'VentureX ERP & CRM — '.(string) $tier['name']],
        ];
        if ($mode === 'subscription') {
            // Annual lock-in keeps monthly billing with a 12-month rate lock
            // so the customer is never surprised by an upfront 12x charge.
            $priceData['recurring'] = ['interval' => 'month'];
        }

        $metadata = [
            'company_id' => (string) $companyId,
            'plan_key' => $planKey,
            'plg' => '1',
            'billing_provider' => 'stripe',
            'annual' => $annual && ! $isTrial ? '1' : '0',
        ];

        $payload = [
            'mode' => $mode,
            'client_reference_id' => (string) $companyId,
            'line_items' => [[
                'price_data' => $priceData,
                'quantity' => 1,
            ]],
            'metadata' => $metadata,
            'success_url' => StripeUrlGuard::returnUrl(
                (string) config('services.stripe.success_url'),
                $this->successReturnUrl()
            ),
            'cancel_url' => StripeUrlGuard::returnUrl(
                (string) config('services.stripe.cancel_url'),
                route('billing.stripe.cancel')
            ),
        ];

        if ($mode === 'subscription') {
            $payload['subscription_data'] = ['metadata' => $metadata];
        }
        $boundCustomer = $this->binding->forCompany($companyId);
        if ($boundCustomer !== null) {
            // Keep all checkouts for this tenant on the same Stripe customer so
            // invoices and self-service billing stay in one place.
            $payload['customer'] = $boundCustomer;
        } elseif ($email !== null && filter_var($email, FILTER_VALIDATE_EMAIL) !== false) {
            $payload['customer_email'] = $email;
        }

        $idempotencyKey = hash('sha256', implode('|', [
            'plg_checkout', $companyId, $planKey, $annual && ! $isTrial ? '1' : '0', now()->toDateString(),
        ]));

        $response = Http::timeout(20)
            ->retry(2, 200, null, false)
            ->withToken($secret)
            ->withHeaders(['Idempotency-Key' => $idempotencyKey])
            ->asForm()
            ->post(StripeUrlGuard::apiBase().'/v1/checkout/sessions', $payload);

        if (! $response->successful()) {
            // Log status only: the body can echo PII or request identifiers.
            logger()->error('stripe.plg_checkout.failed', [
                'company_id' => $companyId,
                'plan_key' => $planKey,
                'status' => $response->status(),
                'error_type' => $response->json('error.type'),
                'error_code' => $response->json('error.code'),
            ]);

            throw new RuntimeException('Stripe checkout is temporarily unavailable. Please try again or choose another payment method.');
        }

        $sessionId = $response->json('id');
        $url = $response->json('url');
        if (! is_string($sessionId) || $sessionId === '' || ! is_string($url) || $url === '') {
            throw new RuntimeException('Stripe checkout returned an invalid session.');
        }

        return ['id' => $sessionId, 'url' => StripeUrlGuard::sessionUrl($url)];
    }

    /**
     * Stripe substitutes {CHECKOUT_SESSION_ID} literally on success. Laravel's
     * route() URL-encodes braces, so restore the exact placeholder.
     */
    private function successReturnUrl(): string
    {
        return str_replace(
            '%7BCHECKOUT_SESSION_ID%7D',
            '{CHECKOUT_SESSION_ID}',
            route('billing.stripe.success').'?session_id={CHECKOUT_SESSION_ID}'
        );
    }
}
