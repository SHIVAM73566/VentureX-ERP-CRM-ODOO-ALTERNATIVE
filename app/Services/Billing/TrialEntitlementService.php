<?php

namespace App\Services\Billing;

use App\Models\Billing\FeatureEntitlement;
use App\Models\Billing\Referral;
use App\Models\Billing\Subscription;
use App\Models\Billing\TemplateListing;
use App\Models\Billing\TrialCreditRebate;
use App\Models\Billing\TrialCycle;
use App\Models\Billing\VendorPortalInvite;
use App\Services\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * DB-enforced micro-trial ($1 -> $1.99 up to 30 cumulative days),
 * flat-rate upscale ($39 / $89 / $179) and PLG growth mechanics.
 *
 * Guardrail: no path in this service deletes, truncates, resets or overwrites
 * tenant ERP/CRM data. Expiry and downgrade only change entitlement answers.
 */
class TrialEntitlementService
{
    public function companyId(): int
    {
        $id = CompanyContext::id();
        abort_if($id === null, 403, 'No company context available.');

        return $id;
    }

    public function cumulativeTrialDays(): int
    {
        return (int) TrialCycle::ofCompany()->sum('days_granted');
    }

    public function activeSubscription(): ?Subscription
    {
        return Subscription::ofCompany()->where('status', 'active')
            ->orderByDesc('id')->first();
    }

    public function activeTrial(): ?TrialCycle
    {
        return TrialCycle::ofCompany()->where('ends_at', '>', now())
            ->orderByDesc('ends_at')->first();
    }

    public function trialDaysRemaining(): int
    {
        $trial = $this->activeTrial();

        return $trial ? max(0, (int) ceil(now()->diffInSeconds($trial->ends_at, false) / 86400)) : 0;
    }

    public function isPaid(): bool
    {
        $subscription = $this->activeSubscription();

        return $subscription !== null
            && in_array($subscription->plan_key, ['starter', 'growth', 'scale'], true)
            && ($subscription->ends_at === null || $subscription->ends_at->gt(now()));
    }

    public function shouldPromptUpscale(): bool
    {
        return ! $this->isPaid() && ($this->cumulativeTrialDays() >= (int) config('plans.trial_cap_days') || $this->trialDaysRemaining() <= 2);
    }

    public function countdownBanner(): array
    {
        $remaining = $this->trialDaysRemaining();
        $cumulative = $this->cumulativeTrialDays();

        return [
            'paid' => $this->isPaid(),
            'days_remaining' => $remaining,
            'cumulative_trial_days' => $cumulative,
            'cap_days' => (int) config('plans.trial_cap_days'),
            'at_cap' => $cumulative >= (int) config('plans.trial_cap_days'),
            'day5_copy' => (string) config('plans.tiers.trial_0a.day5_copy'),
            'day28_copy' => (string) config('plans.tiers.trial_0b.day28_copy'),
            'message' => match (true) {
                $this->isPaid() => '',
                $cumulative >= 30 => (string) config('plans.tiers.trial_0b.day28_copy'),
                $remaining <= 5 && $cumulative > 0 => (string) config('plans.tiers.trial_0a.day5_copy'),
                $cumulative === 0 => 'Start with the $1 Activation Pass — all your records stay yours.',
                default => "{$remaining} trial day(s) left. Extend for \$1.99 or move to a flat-rate plan.",
            },
        ];
    }

    /** Tier 0A: one-time $1.00 / 5-day Activation Pass. */
    public function activateActivationPass(array $data = []): Subscription
    {
        $companyId = $this->companyId();
        $tier = config('plans.tiers.trial_0a');

        return DB::transaction(function () use ($companyId, $tier, $data) {
            $this->lockCompanyRows($companyId);
            if (TrialCycle::ofCompany()->exists()) {
                throw ValidationException::withMessages(['trial' => 'Activation Pass already used; use the Extended Trial Pass.']);
            }
            $now = now();
            $ends = $now->copy()->addDays((int) $tier['days']);

            $subscription = Subscription::create([
                'company_id' => $companyId,
                'plan_key' => 'trial_0a',
                'status' => 'active',
                'billing_provider' => $data['billing_provider'] ?? null,
                'provider_subscription_id' => $data['payment_reference'] ?? null,
                'price_usd' => $tier['price_usd'],
                'starts_at' => $now,
                'ends_at' => $ends,
                'auto_renew' => false,
            ]);
            TrialCycle::create([
                'company_id' => $companyId,
                'tier' => 'trial_0a',
                'days_granted' => (int) $tier['days'],
                'amount_paid_usd' => $tier['price_usd'],
                'starts_at' => $now,
                'ends_at' => $ends,
                'payment_reference' => $data['payment_reference'] ?? null,
            ]);
            $this->syncRebate($companyId, $tier['price_usd']);
            $this->applyPlanEntitlements($companyId, 'trial_0a');

            return $subscription;
        });
    }

    /** Tier 0B: repeatable $1.99 pass, hard DB-enforced 30 cumulative trial days. */
    public function extendTrialPass(array $data = []): TrialCycle
    {
        $companyId = $this->companyId();
        $tier = config('plans.tiers.trial_0b');

        return DB::transaction(function () use ($companyId, $tier, $data) {
            $this->lockCompanyRows($companyId);
            if (! TrialCycle::ofCompany()->where('tier', 'trial_0a')->exists()) {
                throw ValidationException::withMessages(['trial' => 'Activate the $1 Activation Pass first.']);
            }
            $cap = (int) config('plans.trial_cap_days');
            $used = $this->cumulativeTrialDays();
            $remainingCap = $cap - $used;
            if ($remainingCap <= 0) {
                // Day 30: upgrade prompt ONLY, all records remain untouched.
                throw ValidationException::withMessages([
                    'trial' => '30-day trial cap reached. Choose a flat-rate plan; all your data is safe.',
                ]);
            }
            $days = min((int) $tier['days'], $remainingCap);
            $now = now();
            $current = $this->activeTrial();
            $starts = $current && $current->ends_at->gt($now) ? $current->ends_at : $now;
            $ends = $starts->copy()->addDays($days);

            $cycle = TrialCycle::create([
                'company_id' => $companyId,
                'tier' => 'trial_0b',
                'days_granted' => $days,
                'amount_paid_usd' => $tier['price_usd'],
                'starts_at' => $starts,
                'ends_at' => $ends,
                'payment_reference' => $data['payment_reference'] ?? null,
            ]);
            Subscription::where('company_id', $companyId)->where('status', 'active')
                ->update(['status' => 'expired']);
            Subscription::create([
                'company_id' => $companyId,
                'plan_key' => 'trial_0b',
                'status' => 'active',
                'billing_provider' => $data['billing_provider'] ?? null,
                'provider_subscription_id' => $data['payment_reference'] ?? null,
                'price_usd' => $tier['price_usd'],
                'starts_at' => $starts,
                'ends_at' => $ends,
                'auto_renew' => false,
            ]);
            $this->syncRebate($companyId, $tier['price_usd']);
            $this->applyPlanEntitlements($companyId, 'trial_0b');

            return $cycle;
        });
    }

    /** Paid flat-rate upscale with 100% trial-credit rebate on the first month. */
    public function activatePaidPlan(string $planKey, array $data = []): Subscription
    {
        $companyId = $this->companyId();
        $plan = config('plans.tiers.'.$planKey);
        if (! is_array($plan) || in_array($planKey, ['trial_0a', 'trial_0b'], true)) {
            throw ValidationException::withMessages(['plan_key' => 'Unknown paid plan.']);
        }

        return DB::transaction(function () use ($companyId, $planKey, $plan, $data) {
            $this->lockCompanyRows($companyId);
            $now = now();
            $ends = ! empty($data['annual']) ? $now->copy()->addYear() : $now->copy()->addMonth();
            Subscription::where('company_id', $companyId)->where('status', 'active')
                ->update(['status' => 'expired']);

            $subscription = Subscription::create([
                'company_id' => $companyId,
                'plan_key' => $planKey,
                'status' => 'active',
                'billing_provider' => $data['billing_provider'] ?? null,
                'provider_subscription_id' => $data['provider_subscription_id'] ?? null,
                'price_usd' => $plan['price_usd'],
                'starts_at' => $now,
                'ends_at' => $ends,
                'auto_renew' => (bool) ($data['auto_renew'] ?? true),
            ]);
            $this->applyRebate($companyId, $planKey, (float) $plan['price_usd']);
            $this->applyPlanEntitlements($companyId, $planKey);

            return $subscription;
        });
    }

    private function lockCompanyRows(int $companyId): void
    {
        DB::table('trial_cycles')->where('company_id', $companyId)->lockForUpdate()->get();
        DB::table('subscriptions')->where('company_id', $companyId)->lockForUpdate()->get();
    }

    private function syncRebate(int $companyId, float $amount): void
    {
        $rebate = TrialCreditRebate::ofCompany()->where('status', 'available')->first()
            ?? TrialCreditRebate::create(['company_id' => $companyId, 'credited_usd' => 0, 'applied_usd' => 0]);
        $rebate->update([
            'credited_usd' => round(((float) $rebate->credited_usd + $amount) * ((int) config('plans.rebate_percent') / 100), 2),
        ]);
    }

    private function applyRebate(int $companyId, string $planKey, float $monthlyPrice): void
    {
        $rebate = TrialCreditRebate::ofCompany()->where('status', 'available')->first();
        if (! $rebate) {
            return;
        }
        $applied = min((float) $rebate->credited_usd, $monthlyPrice);
        $rebate->update([
            'applied_usd' => $applied,
            'first_paid_plan' => $planKey,
            'status' => 'applied',
            'applied_at' => now(),
        ]);
    }

    private function applyPlanEntitlements(int $companyId, string $planKey): void
    {
        $plan = config('plans.tiers.'.$planKey);
        foreach ($plan['features'] as $feature) {
            FeatureEntitlement::updateOrCreate(
                ['company_id' => $companyId, 'feature_key' => $feature, 'source' => 'plan'],
                ['enabled' => true, 'limit_value' => null, 'expires_at' => null]
            );
        }
        foreach ($plan['locks'] ?? [] as $locked) {
            FeatureEntitlement::updateOrCreate(
                ['company_id' => $companyId, 'feature_key' => $locked, 'source' => 'plan'],
                ['enabled' => false, 'limit_value' => 0, 'expires_at' => null]
            );
        }
    }

    public function isFeatureLocked(string $featureKey): bool
    {
        if ($this->isPaid()) {
            $plan = config('plans.tiers.'.$this->activeSubscription()->plan_key);

            return ! in_array($featureKey, $plan['features'], true);
        }
        $entitlement = FeatureEntitlement::ofCompany()
            ->where('feature_key', $featureKey)->where('enabled', true)->first();

        return $entitlement === null;
    }

    public function featureRoi(string $featureKey): array
    {
        return config('plans.feature_roi.'.$featureKey, [
            'label' => ucwords(str_replace('_', ' ', $featureKey)),
            'roi' => 'Included in Growth and Scale plans.',
        ]);
    }

    public function recordReferral(array $data): Referral
    {
        $companyId = $this->companyId();
        $code = strtoupper(trim((string) ($data['referral_code'] ?? '')));
        if ($code === '') {
            $code = config('plans.plg.template_referral_code_prefix').'-'.strtoupper(bin2hex(random_bytes(3)));
        }
        if (Referral::where('referral_code', $code)->exists()) {
            throw ValidationException::withMessages(['referral_code' => 'Referral code already exists.']);
        }

        return Referral::create([
            'company_id' => $companyId,
            'referrer_user_id' => auth()->id(),
            'referral_code' => $code,
            'referred_email' => $data['referred_email'] ?? null,
            'status' => 'pending',
            'reward_usd' => (float) config('plans.plg.referral_sender_reward_usd'),
        ]);
    }

    public function createTemplateListing(array $data): TemplateListing
    {
        if (empty($data['slug']) || empty($data['title'])) {
            throw ValidationException::withMessages(['slug' => 'Slug and title are required.']);
        }

        return TemplateListing::create([
            'company_id' => $this->companyId(),
            'slug' => trim((string) $data['slug']),
            'title' => trim((string) $data['title']),
            'category' => $data['category'] ?? 'General',
            'description' => $data['description'] ?? null,
            'referral_code' => $data['referral_code'] ?? null,
            'price_usd' => $data['price_usd'] ?? 0,
            'status' => 'active',
        ]);
    }

    /** One-click vendor portal invite; stores only a SHA-256 hash of the token. */
    public function issueVendorPortalInvite(array $data): VendorPortalInvite
    {
        if (empty($data['vendor_email']) || ! filter_var($data['vendor_email'], FILTER_VALIDATE_EMAIL)) {
            throw ValidationException::withMessages(['vendor_email' => 'A valid vendor email is required.']);
        }
        $documentType = $data['document_type'] ?? 'purchase_order';
        if (! in_array($documentType, ['purchase_order', 'invoice'], true)) {
            throw ValidationException::withMessages(['document_type' => 'Must be purchase_order or invoice.']);
        }

        return VendorPortalInvite::create([
            'company_id' => $this->companyId(),
            'vendor_email' => strtolower(trim((string) $data['vendor_email'])),
            'document_type' => $documentType,
            'document_id' => $data['document_id'] ?? null,
            'token_hash' => hash('sha256', bin2hex(random_bytes(24))),
            'status' => 'invited',
        ]);
    }
}
