<?php

namespace App\Http\Controllers\Billing;

use App\Http\Controllers\Controller;
use App\Services\Billing\PlgEntitlementActivator;
use App\Services\Billing\PlgStripeCheckoutService;
use App\Services\Billing\StripeBillingPortalService;
use App\Services\Billing\StripeSessionVerifier;
use App\Services\Billing\TrialEntitlementService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use RuntimeException;

/**
 * User-facing Stripe endpoints for Billing & Growth:
 * - GET  /billing/stripe/checkout/{planKey} → hosted Checkout redirect
 * - GET  /billing/stripe/success            → server-verified activation
 * - GET  /billing/stripe/cancel             → safe cancel return
 * - POST /billing/stripe/portal             → hosted Billing Portal redirect
 *
 * No Stripe secret, price id or session bearer token is ever rendered into
 * Blade, JavaScript or logs. The webhook remains authoritative; success-return
 * verification makes payments work even before a webhook is registered.
 */
class StripePaymentController extends Controller
{
    public function __construct(
        protected TrialEntitlementService $billing,
        protected PlgStripeCheckoutService $checkout,
        protected StripeSessionVerifier $verifier,
        protected PlgEntitlementActivator $activator,
        protected StripeBillingPortalService $portal,
    ) {}

    public function checkout(Request $request, string $planKey): RedirectResponse
    {
        if (! is_array(config('plans.tiers.'.$planKey))) {
            abort(404, 'Unknown billing tier.');
        }

        $isTrial = in_array($planKey, ['trial_0a', 'trial_0b'], true);
        try {
            $session = $this->checkout->createSession(
                $this->billing->companyId(),
                $planKey,
                $request->boolean('annual') && ! $isTrial,
                $request->user()?->email
            );
        } catch (RuntimeException $e) {
            Log::warning('stripe.checkout.unavailable', [
                'company_id' => $this->billing->companyId(),
                'plan_key' => $planKey,
                'status' => 'configuration_or_upstream_error',
            ]);

            return redirect()->route('billing.growth')->with('error', $e->getMessage());
        }

        return redirect()->away($session['url']);
    }

    public function success(Request $request): RedirectResponse
    {
        $sessionId = (string) $request->query('session_id', '');
        $companyId = $this->billing->companyId();

        try {
            $session = $this->verifier->verifiedPaidPlgSession($sessionId, $companyId);
        } catch (RuntimeException $e) {
            return redirect()->route('billing.growth')->with('error', $e->getMessage());
        }

        if ($session === null) {
            return redirect()->route('billing.growth')->with(
                'error',
                'Payment is not confirmed yet. Your plan activates automatically as soon as Stripe confirms it; refresh this page in a moment.'
            );
        }

        $eventId = 'stripe_session_'.$sessionId;
        $planKey = (string) data_get($session, 'metadata.plan_key');

        if ($this->activator->claim($eventId, 'checkout.session.completed', $companyId, $planKey)) {
            $this->activator->activate($session, $eventId);
        }

        return redirect()->route('billing.growth')->with(
            'success',
            'Payment confirmed by Stripe. Your plan is active and all your records are intact.'
        );
    }

    public function cancel(): RedirectResponse
    {
        return redirect()->route('billing.growth')->with(
            'error',
            'Stripe checkout was cancelled. No charge was made and all your records are unchanged.'
        );
    }

    public function portal(Request $request): RedirectResponse
    {
        try {
            $session = $this->portal->createSession($this->billing->companyId(), $request->user()?->email);
        } catch (RuntimeException $e) {
            return redirect()->route('billing.growth')->with('error', $e->getMessage());
        }

        return redirect()->away($session['url']);
    }
}
