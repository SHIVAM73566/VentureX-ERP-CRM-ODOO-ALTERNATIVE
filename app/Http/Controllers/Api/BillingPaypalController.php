<?php

namespace App\Http\Controllers\Api;

use App\Models\Billing\TrialCycle;
use App\Services\Billing\PaypalStandardService;
use App\Services\Billing\TrialEntitlementService;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\Rule;
use RuntimeException;
use Throwable;

/**
 * Sanctum-authenticated PayPal Standard API for SPAs, mobile clients and
 * integrations. Returns only the non-secret merchant email and the signed
 * hosted-checkout form fields — never a PayPal password or API secret.
 *
 * Activation is strictly server-side: only a verified PayPal IPN can grant
 * access, so the API cannot be abused to self-activate a paid plan.
 */
class BillingPaypalController extends ApiController
{
    public function status(PaypalStandardService $paypal): JsonResponse
    {
        return $this->successResponse([
            'connected' => $paypal->ready(),
            'business_email' => $paypal->businessEmail(),
            'sandbox' => $paypal->isSandbox(),
            'checkout_endpoint' => route('api.billing.paypal.checkout'),
            'ipn_endpoint' => route('billing.paypal.ipn'),
            'return_endpoint' => route('billing.paypal.return'),
            'cancel_endpoint' => route('billing.paypal.cancel'),
            'tiers' => collect(config('plans.tiers'))->map(fn (array $tier, string $key) => [
                'plan_key' => $key,
                'name' => $tier['name'],
                'price_usd' => $tier['price_usd'],
            ])->values()->all(),
        ]);
    }

    public function checkout(
        Request $request,
        PaypalStandardService $paypal,
        TrialEntitlementService $billing,
    ): JsonResponse {
        $validated = $request->validate([
            'plan_key' => ['sometimes', 'string', Rule::in(array_keys(config('plans.tiers')))],
            'annual' => ['sometimes', 'boolean'],
        ]);

        $planKey = (string) ($validated['plan_key'] ?? $request->route('planKey', ''));
        if (! is_array(config('plans.tiers.'.$planKey))) {
            return $this->errorResponse('Unknown billing tier.', 404);
        }

        $companyId = $billing->companyId();
        $isTrial = in_array($planKey, ['trial_0a', 'trial_0b'], true);

        // Mirror the web checkout's eligibility checks so clients get an
        // immediate, friendly error instead of a rejected IPN after payment.
        if ($planKey === 'trial_0a' && TrialCycle::ofCompany()->exists()) {
            return $this->errorResponse('Activation Pass already used; choose the $1.99 Extended Trial Pass.', 409);
        }
        if ($planKey === 'trial_0b'
            && (! TrialCycle::ofCompany()->where('tier', 'trial_0a')->exists()
                || $billing->cumulativeTrialDays() >= (int) config('plans.trial_cap_days'))
        ) {
            return $this->errorResponse('Extended Trial Pass is unavailable; choose a flat-rate plan.', 409);
        }

        if (! $paypal->ready()) {
            return $this->errorResponse('PayPal business email is not configured on this server.', 503);
        }

        try {
            $fields = $paypal->buildCheckoutFields(
                $companyId,
                $planKey,
                $request->boolean('annual') && ! $isTrial
            );
        } catch (RuntimeException) {
            return $this->errorResponse('PayPal checkout could not be prepared. Please try again.', 503);
        } catch (Throwable) {
            return $this->errorResponse('PayPal checkout could not be prepared. Please try again.', 503);
        }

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
    }
}
