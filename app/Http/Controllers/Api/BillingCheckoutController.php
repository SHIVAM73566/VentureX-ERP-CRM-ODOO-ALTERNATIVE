<?php

namespace App\Http\Controllers\Api;

use App\Services\Billing\PaypalStandardService;
use App\Services\Billing\PlgStripeCheckoutService;
use App\Services\Billing\TrialEntitlementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;
use Throwable;

/**
 * Unified billing API for SPAs, mobile apps and integrations.
 *
 * One status call reports both Stripe and PayPal readiness, and one checkout
 * call creates either a Stripe Checkout session or a signed PayPal Standard
 * hosted form. No secrets, price IDs or payment tokens are ever returned.
 * Activation still requires Stripe's verified webhook/paid session retrieval
 * or PayPal's verified IPN — the API never grants entitlements directly.
 */
class BillingCheckoutController extends ApiController
{
    public function status(
        PaypalStandardService $paypal,
        TrialEntitlementService $billing,
    ): JsonResponse {
        $subscription = $billing->activeSubscription();

        return $this->successResponse([
            'providers' => [
                'stripe' => [
                    'connected' => trim((string) config('services.stripe.secret', '')) !== '',
                    'webhook_configured' => trim((string) config('services.stripe.webhook_secret', '')) !== '',
                    'webhook_endpoint' => route('billing.stripe.webhook'),
                    'success_endpoint' => route('billing.stripe.success'),
                    'cancel_endpoint' => route('billing.stripe.cancel'),
                ],
                'paypal' => [
                    'connected' => $paypal->ready(),
                    'business_email' => $paypal->businessEmail(),
                    'sandbox' => $paypal->isSandbox(),
                    'ipn_endpoint' => route('billing.paypal.ipn'),
                    'return_endpoint' => route('billing.paypal.return'),
                    'cancel_endpoint' => route('billing.paypal.cancel'),
                ],
            ],
            'subscription' => $subscription === null ? null : [
                'plan_key' => $subscription->plan_key,
                'status' => $subscription->status,
                'billing_provider' => $subscription->billing_provider,
                'ends_at' => $subscription->ends_at?->toISOString(),
            ],
            'trial_days_remaining' => $billing->trialDaysRemaining(),
            'cumulative_trial_days' => $billing->cumulativeTrialDays(),
            'trial_cap_days' => (int) config('plans.trial_cap_days'),
            'tiers' => collect(config('plans.tiers'))->map(fn (array $tier, string $key) => [
                'plan_key' => $key,
                'name' => $tier['name'],
                'price_usd' => $tier['price_usd'],
            ])->values()->all(),
        ]);
    }

    public function checkout(
        Request $request,
        PlgStripeCheckoutService $stripe,
        PaypalStandardService $paypal,
        TrialEntitlementService $billing,
    ): JsonResponse {
        $validated = $request->validate([
            'provider' => ['required', 'string', Rule::in(['stripe', 'paypal'])],
            'plan_key' => ['required', 'string', Rule::in(array_keys(config('plans.tiers')))],
            'annual' => ['sometimes', 'boolean'],
        ]);

        $companyId = $billing->companyId();
        $planKey = $validated['plan_key'];
        $isTrial = in_array($planKey, ['trial_0a', 'trial_0b'], true);
        $annual = $request->boolean('annual') && ! $isTrial;

        try {
            if ($validated['provider'] === 'stripe') {
                $session = $stripe->createSession($companyId, $planKey, $annual, $request->user()?->email);

                return $this->successResponse([
                    'provider' => 'stripe',
                    'plan_key' => $planKey,
                    'session_id' => $session['id'],
                    'checkout_url' => $session['url'],
                    'method' => 'GET',
                    'success_url' => route('billing.stripe.success').'?session_id={CHECKOUT_SESSION_ID}',
                    'cancel_url' => route('billing.stripe.cancel'),
                ], 'Stripe Checkout session created.');
            }

            $fields = $paypal->buildCheckoutFields($companyId, $planKey, $annual);

            return $this->successResponse([
                'provider' => 'paypal',
                'plan_key' => $planKey,
                'amount' => $fields['amount'],
                'currency' => $fields['currency_code'],
                'checkout_url' => $paypal->checkoutUrl(),
                'method' => 'POST',
                'fields' => $fields,
                'return_url' => $fields['return'],
                'cancel_url' => $fields['cancel_return'],
            ], 'PayPal hosted checkout prepared.');
        } catch (RuntimeException $e) {
            return $this->errorResponse($e->getMessage(), 503);
        } catch (Throwable) {
            return $this->errorResponse('Checkout is temporarily unavailable. Please try again or choose another payment method.', 503);
        }
    }
}
