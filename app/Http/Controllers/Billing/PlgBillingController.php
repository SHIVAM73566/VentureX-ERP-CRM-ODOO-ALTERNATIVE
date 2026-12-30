<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Models\Billing\Referral;
use App\Models\Billing\TemplateListing;
use App\Models\Billing\TrialCreditRebate;
use App\Models\Billing\TrialCycle;
use App\Models\Billing\VendorPortalInvite;
use App\Models\BillingEvent;
use App\Models\Company;
use App\Services\Billing\PaypalStandardService;
use App\Services\Billing\PlgStripeCheckoutService;
use App\Services\Billing\TrialEntitlementService;
use App\Services\CompanyContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;
use RuntimeException;

class PlgBillingController extends Controller
{
    public function __construct(private readonly TrialEntitlementService $billing) {}

    public function index(PaypalStandardService $paypal): View
    {
        return view('billing.growth', [
            'banner' => $this->billing->countdownBanner(),
            'subscription' => $this->billing->activeSubscription(),
            'trialCycles' => TrialCycle::ofCompany()->orderByDesc('id')->get(),
            'rebate' => TrialCreditRebate::ofCompany()->latest()->first(),
            'referrals' => Referral::ofCompany()->latest()->limit(20)->get(),
            'templates' => TemplateListing::ofCompany()->latest()->limit(20)->get(),
            'vendorInvites' => VendorPortalInvite::ofCompany()->latest()->limit(20)->get(),
            'tiers' => config('plans.tiers'),
            'bundles' => config('plans.bundles'),
            'roi' => config('plans.feature_roi'),
            // Readiness booleans + non-secret PayPal business email only.
            'paymentProviders' => [
                'paypal' => [
                    'ready' => $paypal->ready(),
                    'business_email' => $paypal->businessEmail(),
                    'sandbox' => $paypal->isSandbox(),
                ],
                'stripe' => [
                    'ready' => trim((string) config('services.stripe.secret', '')) !== '',
                    'webhook_ready' => trim((string) config('services.stripe.webhook_secret', '')) !== '',
                ],
                'razorpay' => [
                    'ready' => trim((string) config('plans.webhooks.razorpay_secret', '')) !== '',
                ],
            ],
        ]);
    }

    /**
     * Unified payment entry point for all 5 Billing & Growth tiers.
     * PayPal and Stripe redirect to hosted checkout; manual/razorpay keep the
     * existing owner-setup activation flow. No tenant data is ever deleted.
     */
    public function pay(Request $request, string $planKey, PlgStripeCheckoutService $stripe): RedirectResponse
    {
        if (! is_array(config('plans.tiers.'.$planKey))) {
            abort(404, 'Unknown billing tier.');
        }

        $data = $request->validate([
            'billing_provider' => ['required', 'string', 'in:paypal,stripe,razorpay,manual'],
            'annual' => ['sometimes', 'boolean'],
        ]);
        $provider = $data['billing_provider'];
        $isTrial = in_array($planKey, ['trial_0a', 'trial_0b'], true);
        $annual = ! $isTrial && ! empty($data['annual']);

        if ($provider === 'paypal') {
            return redirect()->route('billing.paypal.checkout', [
                'planKey' => $planKey,
                'annual' => $annual ? 1 : 0,
            ]);
        }

        if ($provider === 'stripe') {
            try {
                $session = $stripe->createSession(
                    $this->billing->companyId(),
                    $planKey,
                    $annual,
                    auth()->user()?->email
                );
            } catch (RuntimeException $e) {
                return redirect()->route('billing.growth')->with('error', $e->getMessage());
            }

            return redirect()->away($session['url']);
        }

        // Owner-managed / Razorpay fallback: preserves the existing activation
        // behaviour for offline and manual billing setups.
        try {
            if ($planKey === 'trial_0a') {
                $this->billing->activateActivationPass([
                    'billing_provider' => $provider,
                    'payment_reference' => 'manual_'.$planKey.'_'.bin2hex(random_bytes(4)),
                ]);
                $message = '$1 Activation Pass active for 5 days. Your data is safe.';
            } elseif ($planKey === 'trial_0b') {
                $cycle = $this->billing->extendTrialPass([
                    'billing_provider' => $provider,
                    'payment_reference' => 'manual_'.$planKey.'_'.bin2hex(random_bytes(4)),
                ]);
                $message = "Extended by {$cycle->days_granted} day(s). Total cumulative trial days: ".$this->billing->cumulativeTrialDays().' / 30.';
            } else {
                $subscription = $this->billing->activatePaidPlan($planKey, [
                    'billing_provider' => $provider,
                    'provider_subscription_id' => 'manual_'.$planKey.'_'.bin2hex(random_bytes(4)),
                    'annual' => $annual,
                ]);
                $message = 'Plan '.$subscription->plan_key.' activated. Trial credits applied to your first month.';
            }
        } catch (ValidationException $e) {
            return redirect()->route('billing.growth')->with('error', implode(' ', array_merge(...array_values($e->errors()))));
        }

        return redirect()->route('billing.growth')->with('success', $message);
    }

    public function activateTrial(Request $request, PlgStripeCheckoutService $stripe): RedirectResponse
    {
        $data = $request->validate([
            'payment_reference' => ['nullable', 'string', 'max:128'],
            'billing_provider' => ['nullable', 'string', 'in:stripe,paypal,razorpay,manual'],
        ]);
        if (in_array($data['billing_provider'] ?? null, ['stripe', 'paypal'], true)) {
            return $this->pay($request->merge(['plan_key' => 'trial_0a']), 'trial_0a', $stripe);
        }
        $this->billing->activateActivationPass($data);

        return redirect()->route('billing.growth')->with('success', '$1 Activation Pass active for 5 days. Your data is safe.');
    }

    public function extendTrial(Request $request, PlgStripeCheckoutService $stripe): RedirectResponse
    {
        $data = $request->validate([
            'payment_reference' => ['nullable', 'string', 'max:128'],
            'billing_provider' => ['nullable', 'string', 'in:stripe,paypal,razorpay,manual'],
        ]);
        if (in_array($data['billing_provider'] ?? null, ['stripe', 'paypal'], true)) {
            return $this->pay($request->merge(['plan_key' => 'trial_0b']), 'trial_0b', $stripe);
        }
        $cycle = $this->billing->extendTrialPass($data);

        return redirect()->route('billing.growth')->with(
            'success',
            "Extended by {$cycle->days_granted} day(s). Total cumulative trial days: ".$this->billing->cumulativeTrialDays().' / 30.'
        );
    }

    public function activatePlan(Request $request, PlgStripeCheckoutService $stripe): RedirectResponse
    {
        $data = $request->validate([
            'plan_key' => ['required', 'string', 'in:starter,growth,scale'],
            'billing_provider' => ['nullable', 'string', 'in:stripe,paypal,razorpay,manual'],
            'provider_subscription_id' => ['nullable', 'string', 'max:128'],
            'annual' => ['sometimes', 'boolean'],
        ]);
        if (in_array($data['billing_provider'] ?? null, ['stripe', 'paypal'], true)) {
            return $this->pay($request, $data['plan_key'], $stripe);
        }
        $subscription = $this->billing->activatePaidPlan($data['plan_key'], $data);

        return redirect()->route('billing.growth')->with(
            'success',
            'Plan '.$subscription->plan_key.' activated. Trial credits applied to your first month.'
        );
    }

    public function recordReferral(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'referral_code' => ['nullable', 'string', 'max:32'],
            'referred_email' => ['nullable', 'email', 'max:190'],
        ]);
        $referral = $this->billing->recordReferral($data);

        return redirect()->route('billing.growth')->with('success', 'Referral code '.$referral->referral_code.' created.');
    }

    public function createTemplate(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'slug' => ['required', 'string', 'max:96'],
            'title' => ['required', 'string', 'max:160'],
            'category' => ['nullable', 'string', 'max:64'],
            'description' => ['nullable', 'string', 'max:1000'],
            'referral_code' => ['nullable', 'string', 'max:32'],
            'price_usd' => ['nullable', 'numeric', 'min:0'],
        ]);
        $this->billing->createTemplateListing($data);

        return redirect()->route('billing.growth')->with('success', 'Template listing published with referral code.');
    }

    public function inviteVendor(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'vendor_email' => ['required', 'email', 'max:190'],
            'document_type' => ['required', 'in:purchase_order,invoice'],
            'document_id' => ['nullable', 'integer'],
        ]);
        $this->billing->issueVendorPortalInvite($data);

        return redirect()->route('billing.growth')->with('success', 'One-click Vendor Portal invite created (token stored as hash only).');
    }

    /**
     * Razorpay webhook: HMAC-SHA256 signature verification over "{timestamp}|{raw}"
     * plus strict idempotency via billing_events. Never logs secrets or raw bodies.
     */
    public function razorpayWebhook(Request $request): Response
    {
        $raw = $request->getContent();
        $signature = (string) $request->header('X-Razorpay-Signature', '');
        $timestamp = (string) $request->header('X-Razorpay-Timestamp', '');
        $secret = (string) config('plans.webhooks.razorpay_secret', '');

        $expected = $secret !== '' && $timestamp !== ''
            ? hash_hmac('sha256', $timestamp.'|'.$raw, $secret)
            : '';
        $validTimestamp = ctype_digit($timestamp) && abs(time() - (int) $timestamp) <= 300;
        if ($expected === '' || ! $validTimestamp || ! hash_equals($expected, $signature)) {
            Log::warning('razorpay.webhook.rejected', ['ip' => $request->ip()]);

            return response('Invalid Razorpay signature', 400);
        }

        $payload = json_decode($raw, true);
        if (! is_array($payload)) {
            return response('Invalid payload', 400);
        }
        $eventId = 'rzp_'.(string) ($payload['event_id'] ?? $payload['id'] ?? $timestamp.'_'.hash('sha256', $raw));
        $eventType = (string) ($payload['event'] ?? 'unknown');

        if (BillingEvent::where('event_id', $eventId)->exists()) {
            return response('OK', 200);
        }
        BillingEvent::create([
            'event_id' => $eventId,
            'event_type' => $eventType,
            'status' => 'processed',
            'payload' => ['type' => $eventType, 'timestamp' => $timestamp],
            'processed_at' => now(),
        ]);

        $notes = is_array($payload['payload']['payment']['entity']['notes'] ?? null)
            ? $payload['payload']['payment']['entity']['notes']
            : [];
        $companyId = (int) ($notes['company_id'] ?? 0);
        $planKey = (string) ($notes['plan_key'] ?? '');

        if (in_array($eventType, ['payment.captured', 'subscription.charged'], true) && $companyId > 0) {
            $previous = CompanyContext::id();
            try {
                CompanyContext::set($companyId);
                if (in_array($planKey, ['trial_0a', 'trial_0b'], true)) {
                    if ($planKey === 'trial_0a' && ! TrialCycle::ofCompany()->exists()) {
                        $this->billing->activateActivationPass(['billing_provider' => 'razorpay', 'payment_reference' => $eventId]);
                    } elseif ($planKey === 'trial_0b' && TrialCycle::ofCompany()->where('tier', 'trial_0a')->exists()) {
                        $this->billing->extendTrialPass(['billing_provider' => 'razorpay', 'payment_reference' => $eventId]);
                    }
                } elseif (in_array($planKey, ['starter', 'growth', 'scale'], true) && Company::find($companyId)) {
                    $this->billing->activatePaidPlan($planKey, ['billing_provider' => 'razorpay', 'provider_subscription_id' => $eventId]);
                }
            } catch (ValidationException) {
                // Idempotent / invalid state transitions are safe no-ops.
            } finally {
                CompanyContext::set($previous);
            }
        }

        return response('OK', 200);
    }
}
