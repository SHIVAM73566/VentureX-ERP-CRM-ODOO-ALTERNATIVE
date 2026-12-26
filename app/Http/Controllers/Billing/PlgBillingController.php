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
use App\Services\Billing\TrialEntitlementService;
use App\Services\CompanyContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Log;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class PlgBillingController extends Controller
{
    public function __construct(private readonly TrialEntitlementService $billing) {}

    public function index(): View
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
        ]);
    }

    public function activateTrial(Request $request): RedirectResponse
    {
        $data = $request->validate(['payment_reference' => ['nullable', 'string', 'max:128']]);
        $this->billing->activateActivationPass($data);

        return redirect()->route('billing.growth')->with('success', '$1 Activation Pass active for 5 days. Your data is safe.');
    }

    public function extendTrial(Request $request): RedirectResponse
    {
        $data = $request->validate(['payment_reference' => ['nullable', 'string', 'max:128']]);
        $cycle = $this->billing->extendTrialPass($data);

        return redirect()->route('billing.growth')->with(
            'success',
            "Extended by {$cycle->days_granted} day(s). Total cumulative trial days: ".$this->billing->cumulativeTrialDays().' / 30.'
        );
    }

    public function activatePlan(Request $request): RedirectResponse
    {
        $data = $request->validate([
            'plan_key' => ['required', 'string', 'in:starter,growth,scale'],
            'billing_provider' => ['nullable', 'string', 'in:stripe,razorpay,manual'],
            'provider_subscription_id' => ['nullable', 'string', 'max:128'],
            'annual' => ['sometimes', 'boolean'],
        ]);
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
