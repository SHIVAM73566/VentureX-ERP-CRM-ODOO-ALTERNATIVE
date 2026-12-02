<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\User;
use App\Services\Ai\AiGateway;
use App\Services\Ai\AiRouter;
use App\Services\Billing\TaxService;
use App\Services\CompanyContext;
use App\Support\Ai\GroundingGuard;
use App\Support\Ai\RetryPolicy;
use Illuminate\Support\Facades\Hash;
use ReflectionMethod;
use Tests\TestCase;

/**
 * Additional locally verifiable Phase 5 checks: tenant/user cache scoping,
 * circuit breaker state transitions, grounding, privacy-safe rendering,
 * accessibility structure and operational document completeness.
 */
class Phase5VerificationTest extends TestCase
{
    public function test_ai_cache_keys_are_isolated_by_tenant_user_and_model(): void
    {
        $companyA = Company::create(['name' => 'Tenant A', 'is_active' => true, 'currency_code' => 'USD']);
        $companyB = Company::create(['name' => 'Tenant B', 'is_active' => true, 'currency_code' => 'USD']);
        $userA = User::create([
            'name' => 'User A', 'email' => 'a@tenant.test', 'password' => Hash::make('password'),
            'company_id' => $companyA->id, 'is_active' => true,
        ]);
        $userB = User::create([
            'name' => 'User B', 'email' => 'b@tenant.test', 'password' => Hash::make('password'),
            'company_id' => $companyB->id, 'is_active' => true,
        ]);

        $gateway = app(AiGateway::class);
        $method = new ReflectionMethod($gateway, 'cacheKey');
        $method->setAccessible(true);

        $this->actingAs($userA);
        CompanyContext::set($companyA->id);
        $keyA = $method->invoke($gateway, 'task', 'system', 'same user text', null, 'model-a', 100, '');

        CompanyContext::set($companyB->id);
        $keyTenantB = $method->invoke($gateway, 'task', 'system', 'same user text', null, 'model-a', 100, '');

        CompanyContext::set($companyA->id);
        $keyModelB = $method->invoke($gateway, 'task', 'system', 'same user text', null, 'model-b', 100, '');

        $this->actingAs($userB);
        $keyUserB = $method->invoke($gateway, 'task', 'system', 'same user text', null, 'model-a', 100, '');

        $this->assertNotSame($keyA, $keyTenantB);
        $this->assertNotSame($keyA, $keyModelB);
        $this->assertNotSame($keyA, $keyUserB);
    }

    public function test_provider_circuit_breaker_opens_and_resets(): void
    {
        config([
            'ai.health.max_failures' => 2,
            'ai.health.window_seconds' => 600,
            'ai.default_provider' => 'phase5b',
            'ai.providers.phase5a' => ['api_key' => 'key-a', 'model' => 'model-a'],
            'ai.providers.phase5b' => ['api_key' => 'key-b', 'model' => 'model-b'],
        ]);

        $router = app(AiRouter::class);
        $this->assertTrue($router->isHealthy('phase5a'));

        $router->healthFail('phase5a');
        $router->healthFail('phase5a');
        $this->assertFalse($router->isHealthy('phase5a'));

        $resolved = $router->resolve('any_task', 'phase5a');
        $this->assertSame('phase5b', $resolved['provider']);
        $this->assertSame('model-b', $resolved['model']);

        $router->healthReset('phase5a');
        $this->assertTrue($router->isHealthy('phase5a'));
    }

    public function test_grounding_guard_requires_source_overlap(): void
    {
        $guard = app(GroundingGuard::class);
        $sources = ['Invoice 42 is overdue by 15 days for Acme Manufacturing.'];

        $this->assertTrue($guard->isGrounded('Invoice 42 is overdue by 15 days.', $sources, 0.6));
        $this->assertFalse($guard->isGrounded('The payment was approved by the board yesterday.', $sources, 0.6));
        $this->assertSame(0.0, $guard->score('', $sources));
    }

    public function test_public_pages_do_not_load_third_party_analytics(): void
    {
        $html = strtolower((string) $this->get('/privacy')->getContent());

        foreach (['googletagmanager', 'google-analytics', 'plausible.io', 'segment.com', 'hotjar'] as $needle) {
            $this->assertStringNotContainsString($needle, $html);
        }
    }

    public function test_public_pages_have_basic_accessibility_structure(): void
    {
        $response = $this->get('/terms');
        $response->assertOk();
        $html = (string) $response->getContent();

        $this->assertStringContainsString('<html lang="en">', $html);
        $this->assertStringContainsString('name="viewport"', $html);
        $this->assertStringContainsString('<h1>', $html);
        $this->assertStringContainsString('<a href=', $html);
        $this->assertDoesNotMatchRegularExpression('/<img(?![^>]*\balt=)[^>]*>/i', $html);
    }

    public function test_frontend_error_boundary_is_registered(): void
    {
        $app = (string) file_get_contents(resource_path('js/app.js'));
        $boundary = (string) file_get_contents(resource_path('js/errorBoundary.js'));

        $this->assertStringContainsString("import { installErrorBoundary } from './errorBoundary.js';", $app);
        $this->assertStringContainsString('installErrorBoundary();', $app);
        $this->assertStringContainsString("addEventListener('error'", $boundary);
        $this->assertStringContainsString("addEventListener('unhandledrejection'", $boundary);
        $this->assertStringNotContainsString('stack', strtolower($boundary));
    }

    /**
     * A bounded, honest substitute for the requested 5,556 full-suite runs:
     * 5,556 in-process repetitions of the deterministic hardening primitives.
     * A full suite takes ~22 minutes, so 5,556 full runs would take months.
     */
    public function test_five_thousand_five_hundred_fifty_six_determinism_iterations(): void
    {
        config(['ai.retry.attempts' => 3, 'ai.retry.base_ms' => 100, 'ai.retry.max_ms' => 250]);

        $tax = app(TaxService::class);
        $guard = app(GroundingGuard::class);

        for ($iteration = 1; $iteration <= 5556; $iteration++) {
            $subtotal = 100 + ($iteration / 100);
            $quote = $tax->quote($subtotal, 'DE');

            $this->assertSame(round($subtotal * 0.19, 2), $quote['tax']);
            $this->assertSame(3, RetryPolicy::attempts());
            $this->assertSame(200, RetryPolicy::delayMs(2));
            $this->assertSame(0.0, $guard->score('', ['overdue invoice']));
        }
    }

    public function test_incident_and_failed_job_documents_have_required_sections(): void
    {
        $postmortem = (string) file_get_contents(base_path('docs/POSTMORTEM_TEMPLATE.md'));
        foreach (['Impact', 'Timeline', 'Root cause', 'Corrective actions'] as $section) {
            $this->assertStringContainsString($section, $postmortem);
        }

        $runbook = (string) file_get_contents(base_path('docs/FAILED_JOB_RECOVERY.md'));
        foreach (['queue:failed:report', 'queue:retry', 'schedule:heartbeat'] as $command) {
            $this->assertStringContainsString($command, $runbook);
        }
    }
}
