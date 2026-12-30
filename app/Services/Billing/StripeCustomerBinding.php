<?php

namespace App\Services\Billing;

use App\Models\Company;
use App\Models\LayerEntitlement;
use App\Support\StripeUrlGuard;
use Illuminate\Support\Facades\Http;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/**
 * Single tenant-scoped Stripe customer binding.
 *
 * Both the legacy add-on webhook and the Billing & Growth PLG checkout keep
 * the same Stripe customer for a company, so the self-service Billing Portal
 * is available after any Stripe payment — and can create a customer on demand
 * for trial/AppSumo/PayPal accounts without requiring a legacy upgrade.
 *
 * Only non-secret Stripe customer identifiers are stored or logged.
 */
class StripeCustomerBinding
{
    public function forCompany(int $companyId): ?string
    {
        if ($companyId <= 0) {
            return null;
        }

        if (Schema::hasTable('companies') && Schema::hasColumn('companies', 'stripe_customer_id')) {
            $stored = Company::query()->whereKey($companyId)->value('stripe_customer_id');
            if ($this->validId($stored)) {
                return (string) $stored;
            }
        }

        if (Schema::hasTable('layer_entitlements') && Schema::hasColumn('layer_entitlements', 'stripe_customer_id')) {
            $legacy = LayerEntitlement::query()
                ->where('company_id', $companyId)
                ->whereNotNull('stripe_customer_id')
                ->where('stripe_customer_id', '!=', '')
                ->orderByDesc('id')
                ->value('stripe_customer_id');
            if ($this->validId($legacy)) {
                $this->remember($companyId, (string) $legacy);

                return (string) $legacy;
            }
        }

        return null;
    }

    public function remember(int $companyId, mixed $customerId): void
    {
        if (! $this->validId($customerId) || $companyId <= 0) {
            return;
        }
        $customerId = (string) $customerId;

        if (Schema::hasTable('companies') && Schema::hasColumn('companies', 'stripe_customer_id')) {
            Company::query()
                ->whereKey($companyId)
                ->where(fn ($q) => $q->whereNull('stripe_customer_id')->orWhere('stripe_customer_id', '!=', $customerId))
                ->update(['stripe_customer_id' => $customerId]);
        }

        if (Schema::hasTable('layer_entitlements') && Schema::hasColumn('layer_entitlements', 'stripe_customer_id')) {
            LayerEntitlement::query()
                ->where('company_id', $companyId)
                ->where(fn ($q) => $q->whereNull('stripe_customer_id')->orWhere('stripe_customer_id', ''))
                ->update(['stripe_customer_id' => $customerId]);
        }
    }

    /**
     * Return the existing customer or create one on the server with Stripe.
     * Never trusts a customer id supplied by the browser.
     */
    public function ensure(int $companyId, ?string $email = null): string
    {
        $existing = $this->forCompany($companyId);
        if ($existing !== null) {
            return $existing;
        }

        $secret = trim((string) config('services.stripe.secret', ''));
        if ($secret === '') {
            throw new RuntimeException('Billing management is not configured on this server.');
        }

        $company = Schema::hasTable('companies') ? Company::find($companyId) : null;
        $payload = [
            'metadata' => [
                'company_id' => (string) $companyId,
                'plg' => '1',
            ],
        ];
        $contactEmail = filter_var((string) $email, FILTER_VALIDATE_EMAIL)
            ? (string) $email
            : (string) ($company?->email ?? '');
        if (filter_var($contactEmail, FILTER_VALIDATE_EMAIL) !== false) {
            $payload['email'] = $contactEmail;
        }
        if (is_string($company?->name) && trim($company->name) !== '') {
            $payload['name'] = mb_substr(trim($company->name), 0, 200);
        }

        $response = Http::timeout(20)
            ->retry(2, 200, null, false)
            ->withToken($secret)
            ->asForm()
            ->post(StripeUrlGuard::apiBase().'/v1/customers', $payload);

        if (! $response->successful() || ! $this->validId($response->json('id'))) {
            logger()->error('stripe.customer_create.failed', [
                'company_id' => $companyId,
                'status' => $response->status(),
                'error_type' => $response->json('error.type'),
                'error_code' => $response->json('error.code'),
            ]);

            throw new RuntimeException('Stripe billing management is temporarily unavailable.');
        }

        $customerId = (string) $response->json('id');
        $this->remember($companyId, $customerId);

        return $customerId;
    }

    private function validId(mixed $value): bool
    {
        return is_string($value)
            && strlen($value) <= 128
            && preg_match('/^cus_[A-Za-z0-9_]+$/', $value) === 1;
    }
}
