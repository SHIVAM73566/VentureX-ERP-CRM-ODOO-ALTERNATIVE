<?php

namespace App\Services\Billing;

use App\Support\StripeUrlGuard;
use Illuminate\Support\Facades\Http;
use RuntimeException;

/**
 * Creates Stripe-hosted Billing Portal sessions from server-side state only.
 * The Stripe customer id is read from the tenant's server-verified binding (or
 * created on the server on first use), never from the request, Blade,
 * JavaScript or the URL.
 */
class StripeBillingPortalService
{
    public function __construct(protected StripeCustomerBinding $binding) {}

    public function hasCustomer(int $companyId): bool
    {
        return $this->binding->forCompany($companyId) !== null;
    }

    /**
     * @return array{url: string}
     */
    public function createSession(int $companyId, ?string $email = null): array
    {
        $secret = (string) config('services.stripe.secret');
        if ($secret === '') {
            throw new RuntimeException('Billing management is not configured on this server.');
        }

        // Any connected tenant can self-serve billing; a Stripe customer is
        // created automatically if none exists yet (no legacy upgrade needed).
        $customerId = $this->binding->ensure($companyId, $email);

        $returnUrl = StripeUrlGuard::returnUrl(
            (string) config('services.stripe.portal_return_url'),
            route('admin.settings.index', ['tab' => 'plan'])
        );

        $response = Http::timeout(20)
            ->retry(2, 200, null, false)
            ->withToken($secret)
            ->asForm()
            ->post($this->endpoint('/v1/billing_portal/sessions'), [
                'customer' => $customerId,
                'return_url' => $returnUrl,
            ]);

        if (! $response->successful()) {
            logger()->error('stripe.portal.failed', [
                'company_id' => $companyId,
                'status' => $response->status(),
            ]);

            throw new RuntimeException('Stripe billing management is temporarily unavailable.');
        }

        $url = $response->json('url');
        if (! is_string($url)) {
            throw new RuntimeException('Stripe billing portal returned an invalid session.');
        }

        return ['url' => StripeUrlGuard::sessionUrl($url)];
    }

    protected function endpoint(string $path): string
    {
        return StripeUrlGuard::apiBase().$path;
    }
}
