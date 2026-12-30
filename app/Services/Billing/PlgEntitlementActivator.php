<?php

namespace App\Services\Billing;

use App\Models\BillingEvent;
use App\Models\Company;
use App\Services\CompanyContext;
use Illuminate\Validation\ValidationException;

/**
 * Shared, idempotent activation of Billing & Growth PLG tiers from verified
 * Stripe checkout sessions (webhook or success-return verification).
 *
 * Both entry points must supply a server-verified session and a stable event
 * id; no plan is ever activated from an unverified browser parameter, and no
 * tenant data is deleted on any status transition.
 */
class PlgEntitlementActivator
{
    public function __construct(
        protected TrialEntitlementService $billing,
        protected StripeCustomerBinding $binding,
    ) {}

    /**
     * @param  array<string, mixed>  $object
     */
    public function activate(array $object, string $eventId): bool
    {
        $companyId = data_get($object, 'metadata.company_id') ?? data_get($object, 'client_reference_id');
        $planKey = (string) data_get($object, 'metadata.plan_key');

        if ((string) data_get($object, 'metadata.plg') !== '1'
            || ! is_scalar($companyId)
            || ! ctype_digit((string) $companyId)
            || ! is_array(config('plans.tiers.'.$planKey))
            || ! Company::find((int) $companyId)) {
            return false;
        }

        $companyId = (int) $companyId;
        $customerId = $this->stringId(data_get($object, 'customer'));
        if ($customerId !== '') {
            $this->binding->remember($companyId, $customerId);
        }
        $subscriptionId = $this->stringId(data_get($object, 'subscription')) ?: $eventId;
        $paymentRef = $this->stringId(data_get($object, 'payment_intent')) ?: $eventId;
        $annual = (string) data_get($object, 'metadata.annual') === '1';
        $previous = CompanyContext::id();

        try {
            CompanyContext::set($companyId);
            if ($planKey === 'trial_0a') {
                $this->billing->activateActivationPass([
                    'billing_provider' => 'stripe',
                    'payment_reference' => $paymentRef,
                ]);
            } elseif ($planKey === 'trial_0b') {
                $this->billing->extendTrialPass([
                    'billing_provider' => 'stripe',
                    'payment_reference' => $paymentRef,
                ]);
            } else {
                $this->billing->activatePaidPlan($planKey, [
                    'billing_provider' => 'stripe',
                    'provider_subscription_id' => $subscriptionId,
                    'annual' => $annual,
                ]);
            }
        } catch (ValidationException) {
            // Repeated or ineligible state transitions are safe no-ops.
        } finally {
            CompanyContext::set($previous);
        }

        return true;
    }

    /**
     * Idempotency ledger guard: returns true only for the first verified claim.
     */
    public function claim(string $eventId, string $eventType, int $companyId, string $planKey): bool
    {
        return BillingEvent::firstOrCreate([
            'event_id' => $eventId,
        ], [
            'event_type' => $eventType,
            'status' => 'processed',
            'payload' => [
                'type' => 'stripe_plg',
                'company_id' => $companyId,
                'plan_key' => $planKey,
            ],
            'processed_at' => now(),
        ])->wasRecentlyCreated;
    }

    private function stringId(mixed $value): string
    {
        if (is_array($value)) {
            $value = $value['id'] ?? null;
        }

        return is_scalar($value) ? (string) $value : '';
    }
}
