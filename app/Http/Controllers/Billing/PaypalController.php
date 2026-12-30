<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Models\Billing\TrialCycle;
use App\Models\BillingEvent;
use App\Models\Company;
use App\Services\Billing\PaypalStandardService;
use App\Services\Billing\TrialEntitlementService;
use App\Services\CompanyContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;

/**
 * PayPal Standard payment flow for the Billing & Growth tiers.
 *
 * The browser is sent to PayPal's hosted checkout page. Only PayPal's signed
 * IPN (verified against PayPal and bound to a signed custom payload) can
 * activate a plan. IPN is CSRF-exempt by design; authenticity is proven by
 * the postback verification, HMAC signature, merchant account and amount.
 */
class PaypalController extends Controller
{
    public function __construct(
        protected PaypalStandardService $paypal,
        protected TrialEntitlementService $billing,
    ) {}

    public function checkout(Request $request, string $planKey): RedirectResponse|Response
    {
        $companyId = CompanyContext::id();
        if ($companyId === null) {
            abort(403, 'No company context available.');
        }
        if (! is_array(config('plans.tiers.'.$planKey)) || ! $this->paypal->ready()) {
            return redirect()->route('billing.growth')->with('error', 'PayPal is not configured or the selected tier is unknown.');
        }

        // Fail early with a friendly message instead of charging for an
        // ineligible trial pass. The service enforces the same rules on IPN.
        try {
            if ($planKey === 'trial_0a' && TrialCycle::ofCompany()->exists()) {
                throw ValidationException::withMessages(['trial' => 'Activation Pass already used; choose the $1.99 Extended Trial Pass.']);
            }
            if ($planKey === 'trial_0b'
                && (! TrialCycle::ofCompany()->where('tier', 'trial_0a')->exists()
                    || $this->billing->cumulativeTrialDays() >= (int) config('plans.trial_cap_days'))
            ) {
                throw ValidationException::withMessages(['trial' => 'Extended Trial Pass is unavailable; choose a flat-rate plan.']);
            }
        } catch (ValidationException $e) {
            return redirect()->route('billing.growth')->with('error', implode(' ', data_get($e->errors(), 'trial', ['Trial unavailable.'])));
        }

        $annual = $request->boolean('annual') && ! in_array($planKey, ['trial_0a', 'trial_0b'], true);
        try {
            $fields = $this->paypal->buildCheckoutFields($companyId, $planKey, $annual);
        } catch (\Throwable) {
            return redirect()->route('billing.growth')->with('error', 'PayPal checkout could not be prepared. Please try again.');
        }

        $inputs = '';
        foreach ($fields as $name => $value) {
            $inputs .= '<input type="hidden" name="'.e((string) $name).'" value="'.e((string) $value).'">';
        }
        $endpoint = e($this->paypal->checkoutUrl());
        $html = <<<HTML
<!DOCTYPE html>
<html lang="en"><head><meta charset="utf-8"><title>Redirecting to PayPal</title>
<meta name="robots" content="noindex,nofollow"></head>
<body>
<p>Redirecting you securely to PayPal to complete your payment…</p>
<form method="post" action="{$endpoint}" id="paypal-checkout">
{$inputs}
<button type="submit">Continue to PayPal</button>
</form>
<script>document.getElementById('paypal-checkout').submit();</script>
</body></html>
HTML;

        return response($html, 200)
            ->header('Cache-Control', 'no-store, private')
            ->header('Referrer-Policy', 'no-referrer');
    }

    public function returned(): RedirectResponse
    {
        return redirect()->route('billing.growth')->with(
            'success',
            'Payment submitted to PayPal. Your plan activates automatically once PayPal confirms it. Refresh this page in a moment if you just paid.'
        );
    }

    public function cancelled(): RedirectResponse
    {
        return redirect()->route('billing.growth')->with('error', 'PayPal payment cancelled. No charge was made and all your records are unchanged.');
    }

    /**
     * PayPal IPN receiver. Verifies the raw body with PayPal, validates the
     * signed custom payload, merchant account, currency, amount and transaction
     * idempotency before touching entitlements. Never deletes business data.
     */
    public function ipn(Request $request): Response
    {
        $raw = $request->getContent();
        $fields = $this->paypal->verifyIpn($raw);
        if ($fields === null) {
            Log::warning('paypal.ipn.rejected', ['ip' => $request->ip()]);

            return response('Invalid PayPal IPN', 400);
        }

        $custom = $this->paypal->parseCustom((string) ($fields['custom'] ?? ''));
        $txnId = trim((string) ($fields['txn_id'] ?? ''));
        if ($custom === null || $txnId === '' || strlen($txnId) > 128 || ! Company::find($custom['c'])) {
            Log::warning('paypal.ipn.unattributed', ['ip' => $request->ip()]);

            return response('Invalid PayPal IPN payload', 400);
        }

        $eventId = 'paypal_'.$txnId;
        if (BillingEvent::where('event_id', $eventId)->exists()) {
            return response('OK', 200);
        }

        $status = strtolower(trim((string) ($fields['payment_status'] ?? '')));
        $currency = strtoupper(trim((string) ($fields['mc_currency'] ?? $fields['currency_code'] ?? '')));
        $amount = (float) ($fields['mc_gross'] ?? $fields['payment_gross'] ?? 0);
        $expected = (float) (config('plans.tiers.'.$custom['p'].'.price_usd') ?? 0);

        if ($currency !== 'USD' || abs($amount - $expected) > 0.01) {
            Log::warning('paypal.ipn.amount_mismatch', ['plan_key' => $custom['p']]);

            return response('Invalid PayPal amount', 400);
        }

        BillingEvent::firstOrCreate([
            'event_id' => $eventId,
        ], [
            'event_type' => 'paypal.ipn.'.($status !== '' ? $status : 'unknown'),
            'status' => 'processed',
            'payload' => [
                'type' => 'paypal_ipn',
                'company_id' => $custom['c'],
                'plan_key' => $custom['p'],
                'txn_id' => $txnId,
            ],
            'processed_at' => now(),
        ]);

        // Only a completed, verified payment grants access. Pending, denied,
        // refunded or reversed statuses never activate or delete tenant data.
        if ($status !== 'completed') {
            return response('OK', 200);
        }

        $previous = CompanyContext::id();
        try {
            CompanyContext::set($custom['c']);
            if ($custom['p'] === 'trial_0a') {
                $this->billing->activateActivationPass([
                    'billing_provider' => 'paypal',
                    'payment_reference' => $txnId,
                ]);
            } elseif ($custom['p'] === 'trial_0b') {
                $this->billing->extendTrialPass([
                    'billing_provider' => 'paypal',
                    'payment_reference' => $txnId,
                ]);
            } else {
                $this->billing->activatePaidPlan($custom['p'], [
                    'billing_provider' => 'paypal',
                    'provider_subscription_id' => $txnId,
                    'annual' => $custom['a'] === 1,
                ]);
            }
        } catch (ValidationException) {
            // Idempotent / invalid state transitions are safe no-ops.
        } finally {
            CompanyContext::set($previous);
        }

        return response('OK', 200);
    }
}
