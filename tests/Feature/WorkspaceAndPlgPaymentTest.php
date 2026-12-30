<?php

namespace Tests\Feature;

use App\Models\Billing\Subscription;
use App\Models\Billing\TrialCycle;
use App\Models\BillingEvent;
use App\Models\Company;
use App\Models\Customer;
use App\Models\LayerEntitlement;
use App\Models\User;
use App\Models\Workspace\OmnichannelMessage;
use App\Services\Billing\PaypalStandardService;
use App\Services\Billing\PlgStripeCheckoutService;
use App\Services\Billing\TrialEntitlementService;
use App\Services\CompanyContext;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Regression coverage for the unified Workspace ingest fix and the Billing &
 * Growth PayPal Standard / Stripe Checkout payment flows.
 */
class WorkspaceAndPlgPaymentTest extends TestCase
{
    private Company $company;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->company = Company::create(['name' => 'Payments Co', 'email' => 'payments@example.test', 'is_active' => true]);
        $this->user = User::create([
            'name' => 'Payments Owner',
            'email' => 'owner-payments@example.test',
            'password' => 'password',
            'company_id' => $this->company->id,
            'is_active' => true,
        ]);
        CompanyContext::set($this->company->id);
        $this->actingAs($this->user);

        config([
            'app.url' => 'http://127.0.0.1:8000',
            'services.paypal.business_email' => 'chaturvedishivam179@gmail.com',
            'services.paypal.sandbox' => false,
            'services.paypal.ipn_secret' => 'ipn_test_signing_key',
            'services.stripe.secret' => 'sk_test_not_a_real_key',
            'services.stripe.webhook_secret' => 'whsec_test_secret',
            'services.stripe.api_base' => 'https://api.stripe.com',
            'services.stripe.success_url' => null,
            'services.stripe.cancel_url' => null,
            'services.stripe.return_hosts' => ['127.0.0.1'],
        ]);
    }

    private function paypal(): PaypalStandardService
    {
        return app(PaypalStandardService::class);
    }

    /**
     * @return array<string, string>
     */
    private function signedIpn(string $planKey = 'trial_0a', string $status = 'Completed', ?string $amount = null, ?string $txnId = null): array
    {
        $fields = $this->paypal()->buildCheckoutFields($this->company->id, $planKey);
        $price = (string) config('plans.tiers.'.$planKey.'.price_usd');

        return [
            'cmd' => '_notify-validate',
            'payment_status' => $status,
            'txn_id' => $txnId ?? 'PAYPAL-TXN-'.bin2hex(random_bytes(4)),
            'business' => 'chaturvedishivam179@gmail.com',
            'receiver_email' => 'chaturvedishivam179@gmail.com',
            'mc_currency' => 'USD',
            'mc_gross' => $amount ?? $price,
            'custom' => $fields['custom'],
        ];
    }

    private function postIpn(array $fields, bool $verified = true)
    {
        if ($verified) {
            Http::fake([
                'ipnpb.paypal.com/*' => Http::response('VERIFIED', 200),
            ]);
        } else {
            Http::fake([
                'ipnpb.paypal.com/*' => Http::response('INVALID', 200),
            ]);
        }

        return $this->call('POST', route('billing.paypal.ipn'), [], [], [], [], http_build_query($fields));
    }

    private function signedStripeEvent(array $event, bool $valid = true)
    {
        $raw = json_encode($event, JSON_UNESCAPED_SLASHES);
        $timestamp = time();
        $signature = hash_hmac('sha256', $timestamp.'.'.$raw, $valid ? 'whsec_test_secret' : 'wrong_secret');

        return $this->call(
            'POST',
            route('billing.stripe.webhook'),
            [],
            [],
            [],
            ['HTTP_STRIPE_SIGNATURE' => 't='.$timestamp.',v1='.$signature, 'CONTENT_TYPE' => 'application/json'],
            $raw
        );
    }

    // ---------------------------------------------------------------- workspace

    public function test_workspace_ingest_message_with_no_duplicate_suggestions_succeeds(): void
    {
        $this->post(route('workspace.store'), [
            'action' => 'ingest_message',
            'channel' => 'web_form',
            'contact_email' => 'brandnew@example.test',
            'body' => 'First contact message with zero duplicates',
        ])->assertRedirect(route('workspace.index'));

        $this->assertSame(1, OmnichannelMessage::ofCompany()->count());
        $this->assertSame(
            'First contact message with zero duplicates',
            OmnichannelMessage::ofCompany()->firstOrFail()->body
        );
        $this->get(route('workspace.index'))->assertOk()->assertSee('brandnew@example.test');
    }

    // -------------------------------------------------------------- billing page

    public function test_growth_page_offers_payment_options_for_all_five_tiers_without_secrets(): void
    {
        $response = $this->get(route('billing.growth'))->assertOk();

        foreach (array_keys(config('plans.tiers')) as $planKey) {
            $response->assertSee(route('billing.pay', ['planKey' => $planKey]));
        }
        $response->assertSee('PayPal — Live')
            ->assertSee('chaturvedishivam179@gmail.com')
            ->assertSee('Stripe — Connected')
            ->assertDontSee('sk_test_not_a_real_key')
            ->assertDontSee('whsec_test_secret')
            ->assertDontSee('ipn_test_signing_key');
    }

    // ------------------------------------------------------------------- paypal

    public function test_paypal_checkout_fields_are_signed_and_sandbox_mode_is_honored(): void
    {
        $fields = $this->paypal()->buildCheckoutFields($this->company->id, 'growth', true);
        $custom = $this->paypal()->parseCustom($fields['custom']);

        $this->assertSame(['c' => $this->company->id, 'p' => 'growth', 'a' => 1], $custom);
        $this->assertSame('89.00', $fields['amount']);
        $this->assertSame('chaturvedishivam179@gmail.com', $fields['business']);
        $this->assertSame('https://www.paypal.com/cgi-bin/webscr', $this->paypal()->checkoutUrl());
        $this->assertNull($this->paypal()->parseCustom($fields['custom'].'tampered'));

        config(['services.paypal.sandbox' => true]);
        $this->assertSame('https://www.sandbox.paypal.com/cgi-bin/webscr', $this->paypal()->checkoutUrl());

        $this->get(route('billing.paypal.checkout', ['planKey' => 'starter']))
            ->assertOk()
            ->assertSee('https://www.sandbox.paypal.com/cgi-bin/webscr')
            ->assertSee('39.00')
            ->assertSee('name="custom"', false);
    }

    public function test_paypal_ipn_rejects_unverified_tampered_and_mismatched_payments(): void
    {
        $this->postIpn($this->signedIpn(), false)->assertStatus(400);
        $this->assertSame(0, BillingEvent::count());

        $tampered = $this->signedIpn();
        $tampered['custom'] = 'forged.signature';
        $this->postIpn($tampered)->assertStatus(400);

        $wrongMerchant = $this->signedIpn();
        $wrongMerchant['receiver_email'] = 'attacker@example.test';
        $this->postIpn($wrongMerchant)->assertStatus(400);

        $wrongAmount = $this->signedIpn('trial_0a', 'Completed', '0.01');
        $this->postIpn($wrongAmount)->assertStatus(400);

        $this->assertSame(0, TrialCycle::count());
        $this->assertSame(0, Subscription::count());
    }

    public function test_verified_paypal_ipn_activates_only_once_and_preserves_customer_records(): void
    {
        $customer = Customer::create([
            'company_id' => $this->company->id,
            'name' => 'Valued ERP Customer',
            'email' => 'valued@example.test',
        ]);

        $fields = $this->signedIpn('trial_0a');
        $this->postIpn($fields)->assertOk();
        $this->postIpn($fields)->assertOk();

        $this->assertSame(1, BillingEvent::count());
        $this->assertSame(1, TrialCycle::ofCompany()->count());
        $this->assertSame('paypal', Subscription::ofCompany()->firstOrFail()->billing_provider);
        $this->assertSame(5, app(TrialEntitlementService::class)->cumulativeTrialDays());
        $this->assertSame(
            'Valued ERP Customer',
            Customer::findOrFail($customer->id)->name
        );
    }

    public function test_pending_paypal_ipn_never_activates_a_plan(): void
    {
        $this->postIpn($this->signedIpn('growth', 'Pending'))->assertOk();

        $this->assertSame(0, Subscription::count());
        $this->assertSame(1, BillingEvent::count());
    }

    // ------------------------------------------------------------------- stripe

    public function test_stripe_plg_checkout_uses_inline_price_data_and_server_metadata(): void
    {
        Http::fake([
            'api.stripe.com/v1/checkout/sessions' => Http::response([
                'id' => 'cs_test_plg_123',
                'url' => 'https://checkout.stripe.com/c/pay/cs_test_plg_123',
            ], 200),
        ]);

        $session = app(PlgStripeCheckoutService::class)->createSession($this->company->id, 'growth', true, 'owner@example.test');

        $this->assertSame('cs_test_plg_123', $session['id']);
        Http::assertSent(function ($request) {
            $body = $request->data();
            $metadata = $body['metadata'] ?? [];

            return $request->url() === 'https://api.stripe.com/v1/checkout/sessions'
                && $body['mode'] === 'subscription'
                && $body['line_items'][0]['price_data']['unit_amount'] === 8900
                && $body['line_items'][0]['price_data']['recurring']['interval'] === 'month'
                && ($metadata['company_id'] ?? null) === (string) $this->company->id
                && ($metadata['plan_key'] ?? null) === 'growth'
                && ($metadata['plg'] ?? null) === '1'
                && ($metadata['annual'] ?? null) === '1'
                && $request->hasHeader('Idempotency-Key');
        });
    }

    public function test_pay_endpoint_dispatches_to_paypal_and_stripe(): void
    {
        Http::fake([
            'api.stripe.com/v1/checkout/sessions' => Http::response([
                'id' => 'cs_test_dispatch',
                'url' => 'https://checkout.stripe.com/c/pay/cs_test_dispatch',
            ], 200),
        ]);

        $this->post(route('billing.pay', ['planKey' => 'starter']), [
            'billing_provider' => 'paypal',
        ])->assertRedirect(route('billing.paypal.checkout', ['planKey' => 'starter', 'annual' => 0]));

        $this->post(route('billing.pay', ['planKey' => 'starter']), [
            'billing_provider' => 'stripe',
        ])->assertRedirect('https://checkout.stripe.com/c/pay/cs_test_dispatch');
    }

    public function test_stripe_paid_plg_webhook_activates_plan_idempotently_and_unpaid_is_ignored(): void
    {
        $customer = Customer::create([
            'company_id' => $this->company->id,
            'name' => 'Persisted Customer',
            'email' => 'persist@example.test',
        ]);

        $event = [
            'id' => 'evt_plg_paid_1',
            'type' => 'checkout.session.completed',
            'created' => time(),
            'data' => ['object' => [
                'id' => 'cs_test_plg_paid',
                'payment_status' => 'unpaid',
                'client_reference_id' => (string) $this->company->id,
                'metadata' => [
                    'company_id' => (string) $this->company->id,
                    'plan_key' => 'growth',
                    'plg' => '1',
                    'annual' => '1',
                ],
            ]],
        ];
        $this->signedStripeEvent($event)->assertOk();
        $this->assertSame(0, Subscription::count());

        $event['data']['object']['payment_status'] = 'paid';
        $event['data']['object']['customer'] = 'cus_plg_123';
        $event['id'] = 'evt_plg_paid_2';
        $this->signedStripeEvent($event)->assertOk();
        $this->signedStripeEvent($event)->assertOk();

        $subscription = Subscription::ofCompany()->where('status', 'active')->firstOrFail();
        $this->assertSame('growth', $subscription->plan_key);
        $this->assertSame('stripe', $subscription->billing_provider);
        $this->assertSame(1, Subscription::ofCompany()->where('plan_key', 'growth')->count());
        $this->assertSame('Persisted Customer', Customer::findOrFail($customer->id)->name);
        $this->assertSame('cus_plg_123', $this->company->fresh()->stripe_customer_id);
        $this->assertSame(2, BillingEvent::count());
    }

    public function test_stripe_webhook_rejects_invalid_signature(): void
    {
        $this->signedStripeEvent([
            'id' => 'evt_bad_sig',
            'type' => 'checkout.session.completed',
            'created' => time(),
            'data' => ['object' => []],
        ], false)->assertStatus(400);

        $this->assertSame(0, BillingEvent::count());
    }

    // --------------------------------------------------- stripe web endpoints

    public function test_stripe_checkout_uses_built_in_return_endpoints(): void
    {
        Http::fake([
            'api.stripe.com/v1/checkout/sessions' => Http::response([
                'id' => 'cs_test_returns',
                'url' => 'https://checkout.stripe.com/c/pay/cs_test_returns',
            ], 200),
        ]);

        $this->get(route('billing.stripe.checkout', ['planKey' => 'growth', 'annual' => 1]))
            ->assertRedirect('https://checkout.stripe.com/c/pay/cs_test_returns');

        Http::assertSent(function ($request) {
            $body = $request->data();

            return str_contains((string) ($body['success_url'] ?? ''), '/billing/stripe/success?session_id={CHECKOUT_SESSION_ID}')
                && str_contains((string) ($body['cancel_url'] ?? ''), '/billing/stripe/cancel');
        });
    }

    public function test_stripe_success_endpoint_verifies_payment_and_activates_once(): void
    {
        $customer = Customer::create([
            'company_id' => $this->company->id,
            'name' => 'Stripe Success Customer',
            'email' => 'stripe-success@example.test',
        ]);

        $session = [
            'id' => 'cs_test_verified',
            'payment_status' => 'paid',
            'client_reference_id' => (string) $this->company->id,
            'metadata' => [
                'company_id' => (string) $this->company->id,
                'plan_key' => 'growth',
                'plg' => '1',
                'annual' => '0',
            ],
        ];
        Http::fake([
            'api.stripe.com/v1/checkout/sessions/cs_test_verified' => Http::response($session, 200),
        ]);

        $this->get(route('billing.stripe.success', ['session_id' => 'cs_test_verified']))
            ->assertRedirect(route('billing.growth'));
        $this->get(route('billing.stripe.success', ['session_id' => 'cs_test_verified']))
            ->assertRedirect(route('billing.growth'));

        $this->assertSame(1, Subscription::ofCompany()->where('plan_key', 'growth')->count());
        $this->assertSame('stripe', Subscription::ofCompany()->firstOrFail()->billing_provider);
        $this->assertSame('Stripe Success Customer', Customer::findOrFail($customer->id)->name);
    }

    public function test_stripe_success_rejects_unpaid_and_cross_tenant_sessions(): void
    {
        $unpaid = [
            'id' => 'cs_test_unpaid',
            'payment_status' => 'unpaid',
            'metadata' => ['company_id' => (string) $this->company->id, 'plan_key' => 'growth', 'plg' => '1'],
        ];
        $foreign = [
            'id' => 'cs_test_foreign',
            'payment_status' => 'paid',
            'metadata' => ['company_id' => '99999', 'plan_key' => 'growth', 'plg' => '1'],
        ];
        Http::fake([
            'api.stripe.com/v1/checkout/sessions/cs_test_unpaid' => Http::response($unpaid, 200),
            'api.stripe.com/v1/checkout/sessions/cs_test_foreign' => Http::response($foreign, 200),
        ]);

        $this->get(route('billing.stripe.success', ['session_id' => 'cs_test_unpaid']))
            ->assertRedirect(route('billing.growth'));
        $this->get(route('billing.stripe.success', ['session_id' => 'cs_test_foreign']))
            ->assertRedirect(route('billing.growth'));

        $this->assertSame(0, Subscription::count());
        $this->assertSame(0, BillingEvent::count());
    }

    public function test_stripe_cancel_and_portal_endpoints_are_available(): void
    {
        config(['services.stripe.portal_return_url' => null]);
        $portalSession = LayerEntitlement::create([
            'company_id' => $this->company->id,
            'layer_key' => 'granular_rbac',
            'status' => 'active',
            'stripe_customer_id' => 'cus_test_portal',
        ]);
        $this->assertNotNull($portalSession);

        $this->get(route('billing.stripe.cancel'))->assertRedirect(route('billing.growth'));

        Http::fake([
            'api.stripe.com/v1/billing_portal/sessions' => Http::response([
                'url' => 'https://billing.stripe.com/session/test_portal',
            ], 200),
        ]);

        $this->post(route('billing.stripe.portal'))
            ->assertRedirect('https://billing.stripe.com/session/test_portal');
    }

    public function test_stripe_portal_enables_self_service_after_plg_payment_without_legacy_upgrade(): void
    {
        $event = [
            'id' => 'evt_plg_portal',
            'type' => 'checkout.session.completed',
            'created' => time(),
            'data' => ['object' => [
                'id' => 'cs_test_plg_portal',
                'payment_status' => 'paid',
                'customer' => 'cus_plg_portal_1',
                'client_reference_id' => (string) $this->company->id,
                'metadata' => [
                    'company_id' => (string) $this->company->id,
                    'plan_key' => 'starter',
                    'plg' => '1',
                ],
            ]],
        ];
        $this->signedStripeEvent($event)->assertOk();

        Http::fake([
            'api.stripe.com/v1/billing_portal/sessions' => Http::response([
                'url' => 'https://billing.stripe.com/session/plg_self_serve',
            ], 200),
        ]);

        $this->post(route('billing.stripe.portal'))
            ->assertRedirect('https://billing.stripe.com/session/plg_self_serve');

        Http::assertSent(fn ($request) => $request->url() === 'https://api.stripe.com/v1/billing_portal/sessions'
            && str_contains(urldecode($request->body()), 'cus_plg_portal_1'));
        $this->assertSame(0, LayerEntitlement::where('company_id', $this->company->id)->count());
    }

    // ------------------------------------------------------- stripe rest api

    public function test_sanctum_billing_stripe_api_exposes_status_and_checkout(): void
    {
        $token = $this->user->createToken('billing-client', ['billing.read', 'billing.write']);
        app('auth')->forgetGuards();
        $this->withToken($token->plainTextToken);

        $status = $this->getJson('/api/billing/stripe/status')->assertOk()->assertJsonPath('success', true);
        $status->assertJsonPath('data.stripe.connected', true)
            ->assertJsonPath('data.stripe.webhook_endpoint', route('billing.stripe.webhook'))
            ->assertJsonPath('data.paypal.business_email', 'chaturvedishivam179@gmail.com')
            ->assertDontSee('sk_test_not_a_real_key');

        Http::fake([
            'api.stripe.com/v1/checkout/sessions' => Http::response([
                'id' => 'cs_test_api',
                'url' => 'https://checkout.stripe.com/c/pay/cs_test_api',
            ], 200),
        ]);

        $this->postJson('/api/billing/stripe/checkout', ['plan_key' => 'starter'])
            ->assertOk()
            ->assertJsonPath('success', true)
            ->assertJsonPath('data.session_id', 'cs_test_api')
            ->assertJsonPath('data.checkout_url', 'https://checkout.stripe.com/c/pay/cs_test_api');

        $this->postJson('/api/billing/stripe/checkout', ['plan_key' => 'not_a_plan'])
            ->assertStatus(422);
    }

    public function test_read_only_token_cannot_create_stripe_checkout(): void
    {
        $token = $this->user->createToken('billing-reader', ['billing.read']);
        app('auth')->forgetGuards();
        $this->withToken($token->plainTextToken);

        $this->getJson('/api/billing/stripe/status')->assertOk();
        $this->postJson('/api/billing/stripe/checkout', ['plan_key' => 'starter'])->assertForbidden();
    }
}
