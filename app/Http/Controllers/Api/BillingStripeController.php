<?php

namespace App\Http\Controllers\Api;

use App\Services\Billing\PaypalStandardService;
use App\Services\Billing\PlgStripeCheckoutService;
use App\Services\Billing\StripeBillingPortalService;
use App\Services\Billing\TrialEntitlementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;

/**
 * Sanctum-authenticated Stripe billing API for SPAs, mobile clients and
 * integrations. Returns only hosted checkout URLs and readiness booleans —
 * never Stripe secrets, Price IDs or raw session payloads.
 */
class BillingStripeController extends ApiController
{
    public function status(PaypalStandardService $paypal): JsonResponse
    {
        $billing = app(TrialEntitlementService::class);
        $subscription = $billing->activeSubscription();

        return $this->successResponse([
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
                'ipn_endpoint' => route('billing.paypal.ipn'),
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
        ]);
    }

    public function checkout(Request $request, PlgStripeCheckoutService $checkout): JsonResponse
    {
        $validated = $request->validate([
            'plan_key' => ['required', 'string', Rule::in(array_keys(config('plans.tiers')))],
            'annual' => ['sometimes', 'boolean'],
        ]);

        $isTrial = in_array($validated['plan_key'], ['trial_0a', 'trial_0b'], true);
        $companyId = app(TrialEntitlementService::class)->companyId();

        try {
            $session = $checkout->createSession(
                $companyId,
                $validated['plan_key'],
                $request->boolean('annual') && ! $isTrial,
                $request->user()?->email
            );
        } catch (RuntimeException $e) {
            return $this->errorResponse($e->getMessage(), 503);
        }

        return $this->successResponse([
            'session_id' => $session['id'],
            'checkout_url' => $session['url'],
            'success_url' => route('billing.stripe.success').'?session_id={CHECKOUT_SESSION_ID}',
            'cancel_url' => route('billing.stripe.cancel'),
        ], 'Stripe Checkout session created.');
    }

    public function portal(Request $request, StripeBillingPortalService $portal): JsonResponse
    {
        $companyId = app(TrialEntitlementService::class)->companyId();

        try {
            $session = $portal->createSession($companyId, $request->user()?->email);
        } catch (RuntimeException $e) {
            return $this->errorResponse($e->getMessage(), 400);
        }

        return $this->successResponse(['portal_url' => $session['url']]);
    }
}
