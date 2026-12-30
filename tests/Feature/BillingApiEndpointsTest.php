<?php

namespace Tests\Feature;

use App\Models\Billing\Subscription;
use App\Models\BillingEvent;
use App\Models\Company;
use App\Models\User;
use App\Services\Billing\PaypalStandardService;
use App\Services\CompanyContext;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Sanctum REST API coverage for Stripe + PayPal hosted checkout endpoints and
 * public provider callbacks. Verifies ability enforcement, signed checkout
 * payloads and that only verified provider callbacks activate plans.
 */
class BillingApiEndpointsTest extends TestCase
{
    private Company $company;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = Company::create(['name' => 'Billing API Co', 'email' => 'billing-api@example.test', 'is_active' => true]);
        $this->user = User::create([
            'name' => 'Billing API Owner',
            'email' => 'billing-api-owner@example.test',
            'password' => 'password',
            'company_id' => $this->company->id,
            'is_active' => true,
        ]);
        CompanyContext::set($this->company->id);

        config([
            'app.url' => 'http://127.0.0.1:8000',
            'services.paypal.business_email' => 'chaturvedishivam179@gmail.com',
            'services.paypal.sandbox' => false,
            'services.paypal.ipn_secret' => 'ipn_api_test_key',
            'services.stripe.secret' => 'sk_test_not_a_real_key',
            'services.stripe.webhook_secret' => 'whsec_test_secret',
            'services.stripe.api_base' => 'https://api.stripe.com',
            'services.stripe.success_url' => null,
            'services.stripe.cancel_url' => null,
            'services.stripe.return_hosts' => ['127.0.0.1'],
        ]);
    }

    private function signedIpn(string $planKey = 'trial_0a'): array
    {
        $fields = app(PaypalStandardService::class)->buildCheckoutFields($this->company->id, $planKey);

        return [
            'payment_status' => 'Completed',
            'txn_id' => 'API-TXN-'.bin2hex(random_bytes(4)),
            'business' => 'chaturvedishivam179@gmail.com',
            'receiver_email' => 'chaturvedishivam179@gmail.com',
            'mc_currency' => 'USD',
            'mc_gross' => number_format((float) config('plans.tiers.'.$planKey.'.price_usd'), 2, '.', ''),
            'custom' => $fields['custom'],
        ];
    }

    public function test_billing_api_requires_authentication_and_exposes_no_secrets(): void
    {
        $this->getJson('/api/billing/status')->assertUnauthorized();
        $this->getJson('/api/billing/paypal/status')->assertUnauthorized();
        $this->getJson('/api/billing/stripe/status')->assertUnauthorized();

        $token = $this->user->createToken('billing-reader', ['billing.read']);
        $response = $this->withToken($token->plainTextToken)->getJson('/api/billing/status')->assertOk();

        $response->assertJsonPath('data.providers.paypal.connected', true)
            ->assertJsonPath('data.providers.paypal.business_email', 'chaturvedishivam179@gmail.com')
            ->assertJsonPath('data.providers.stripe.connected', true)
            ->assertJsonPath('data.providers.stripe.webhook_endpoint', route('billing.stripe.webhook'))
            ->assertJsonPath('data.providers.paypal.ipn_endpoint', route('billing.paypal.ipn'))
            ->assertDontSee('sk_test_not_a_real_key')
            ->assertDontSee('whsec_test_secret')
            ->assertDontSee('ipn_api_test_key');

        $this->withToken($token->plainTextToken)->getJson('/api/billing/paypal/status')->assertOk();
        $this->withToken($token->plainTextToken)->getJson('/api/billing/stripe/status')->assertOk();
    }

    public function test_billing_write_ability_is_required_for_all_checkout_endpoints(): void
    {
        $read = $this->user->createToken('reader', ['billing.read']);
        $write = $this->user->createToken('writer', ['billing.write']);

        $this->withToken($read->plainTextToken)
            ->postJson('/api/billing/checkout', ['provider' => 'paypal', 'plan_key' => 'growth'])
            ->assertForbidden();
        $this->withToken($read->plainTextToken)
            ->postJson('/api/billing/paypal/checkout', ['plan_key' => 'growth'])
            ->assertForbidden();
        $this->withToken($read->plainTextToken)
            ->postJson('/api/billing/stripe/checkout', ['plan_key' => 'growth'])
            ->assertForbidden();

        // Sanctum caches the resolved guard user across test requests; clear it
        // before switching from the read-only token to the write token.
        app('auth')->forgetGuards();
        $this->withToken($write->plainTextToken)
            ->postJson('/api/billing/checkout', ['provider' => 'paypal', 'plan_key' => 'growth'])
            ->assertOk();
    }

    public function test_paypal_api_checkout_returns_signed_fields_and_validates_tiers(): void
    {
        $token = $this->user->createToken('writer', ['billing.read', 'billing.write']);

        $response = $this->withToken($token->plainTextToken)
            ->postJson('/api/billing/paypal/checkout', ['plan_key' => 'growth', 'annual' => true])
            ->assertOk();

        $response->assertJsonPath('data.provider', 'paypal')
            ->assertJsonPath('data.amount', '89.00')
            ->assertJsonPath('data.currency', 'USD')
            ->assertJsonPath('data.checkout_url', 'https://www.paypal.com/cgi-bin/webscr')
            ->assertJsonPath('data.fields.business', 'chaturvedishivam179@gmail.com')
            ->assertJsonPath('data.fields.item_number', 'growth');

        $custom = $response->json('data.fields.custom');
        $this->assertNotNull(app(PaypalStandardService::class)->parseCustom($custom));

        $this->withToken($token->plainTextToken)
            ->getJson('/api/billing/paypal/checkout/trial_0a')
            ->assertOk()
            ->assertJsonPath('data.fields.amount', '1.00');

        $this->withToken($token->plainTextToken)
            ->postJson('/api/billing/paypal/checkout', ['plan_key' => 'not_a_plan'])
            ->assertUnprocessable();

        $this->withToken($token->plainTextToken)
            ->postJson('/api/billing/checkout', ['provider' => 'bitcoin', 'plan_key' => 'growth'])
            ->assertUnprocessable();
    }

    public function test_unified_checkout_dispatches_to_stripe_with_inline_price_data(): void
    {
        Http::fake([
            'api.stripe.com/v1/checkout/sessions' => Http::response([
                'id' => 'cs_test_api_unified',
                'url' => 'https://checkout.stripe.com/c/pay/cs_test_api_unified',
            ], 200),
        ]);

        $token = $this->user->createToken('writer', ['billing.write']);
        $this->withToken($token->plainTextToken)
            ->postJson('/api/billing/checkout', ['provider' => 'stripe', 'plan_key' => 'starter'])
            ->assertOk()
            ->assertJsonPath('data.provider', 'stripe')
            ->assertJsonPath('data.checkout_url', 'https://checkout.stripe.com/c/pay/cs_test_api_unified');

        Http::assertSent(fn ($request) => $request->url() === 'https://api.stripe.com/v1/checkout/sessions'
            && ($request->data()['line_items'][0]['price_data']['unit_amount'] ?? null) === 3900);
    }

    public function test_public_api_callbacks_verify_signatures_before_activating(): void
    {
        Http::fake(['ipnpb.paypal.com/*' => Http::response('VERIFIED', 200)]);

        $this->call('POST', '/api/billing/paypal/ipn', [], [], [], [], 'txn_id=forged')->assertStatus(400);
        $this->assertSame(0, BillingEvent::count());

        $ipn = $this->signedIpn('trial_0a');
        $this->assertNotNull(app(PaypalStandardService::class)->parseCustom($ipn['custom']));
        $this->assertTrue(app(PaypalStandardService::class)->matchesBusiness($ipn));
        $this->call('POST', '/api/billing/paypal/ipn', [], [], [], [], http_build_query($ipn))->assertOk();
        Http::assertSentCount(1);
        Http::assertSent(fn ($request) => str_contains($request->url(), 'ipnpb.paypal.com'));
        $this->assertSame(1, Subscription::ofCompany()->count());
        $this->assertSame('paypal', Subscription::ofCompany()->firstOrFail()->billing_provider);

        $raw = json_encode([
            'id' => 'evt_api_bad',
            'type' => 'checkout.session.completed',
            'created' => time(),
            'data' => ['object' => []],
        ], JSON_UNESCAPED_SLASHES);
        $this->call(
            'POST',
            '/api/billing/stripe/webhook',
            [],
            [],
            [],
            ['HTTP_STRIPE_SIGNATURE' => 't='.time().',v1='.str_repeat('0', 64), 'CONTENT_TYPE' => 'application/json'],
            $raw
        )->assertStatus(400);
    }
}
