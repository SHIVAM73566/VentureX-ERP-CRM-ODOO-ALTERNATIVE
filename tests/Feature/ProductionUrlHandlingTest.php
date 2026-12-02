<?php

namespace Tests\Feature;

use App\Http\Middleware\ForceHttps;
use App\Support\StripeUrlGuard;
use Illuminate\Http\Request;
use RuntimeException;
use Tests\TestCase;

class ProductionUrlHandlingTest extends TestCase
{
    public function test_local_development_keeps_http_return_urls(): void
    {
        $fallback = 'http://127.0.0.1:8000/admin/settings?tab=plan';

        $this->assertSame(
            $fallback,
            StripeUrlGuard::returnUrl($fallback, $fallback)
        );
    }

    public function test_production_falls_back_to_https_app_url_when_env_has_stale_localhost_url(): void
    {
        $this->app->instance('env', 'production');
        config([
            'app.url' => 'https://erp.example.test',
            'services.stripe.success_url' => 'http://127.0.0.1:8000/admin/settings?tab=plan',
        ]);

        $fallback = 'https://erp.example.test/admin/settings?tab=plan';

        $this->assertSame(
            $fallback,
            StripeUrlGuard::returnUrl((string) config('services.stripe.success_url'), $fallback)
        );
    }

    public function test_production_rejects_http_app_url_for_stripe_return_urls(): void
    {
        $this->app->instance('env', 'production');
        config(['app.url' => 'http://erp.example.test']);

        $this->expectException(RuntimeException::class);

        StripeUrlGuard::returnUrl(null, 'http://erp.example.test/admin/settings?tab=plan');
    }

    public function test_force_https_redirects_http_in_production_but_exempts_webhook_and_health(): void
    {
        $this->app->instance('env', 'production');
        config(['app.url' => 'https://erp.example.test']);

        $middleware = new ForceHttps;

        $redirect = $middleware->handle(Request::create('http://erp.example.test/dashboard'), fn () => response('OK'));
        $this->assertSame(302, $redirect->getStatusCode());
        $this->assertStringStartsWith('https://', (string) $redirect->headers->get('Location'));

        foreach (['/up', '/billing/stripe/webhook'] as $path) {
            $response = $middleware->handle(Request::create('http://erp.example.test'.$path), fn () => response('OK'));
            $this->assertSame(200, $response->getStatusCode());
        }
    }

    public function test_force_https_does_not_redirect_local_development(): void
    {
        $this->app->instance('env', 'local');
        config(['app.url' => 'http://127.0.0.1:8000']);

        $response = (new ForceHttps)->handle(
            Request::create('http://127.0.0.1:8000/dashboard'),
            fn () => response('OK')
        );

        $this->assertSame(200, $response->getStatusCode());
    }
}
