<?php

namespace Tests\Feature;

use App\Http\Middleware\AssignRequestId;
use App\Http\Middleware\CookieConsent;
use App\Http\Middleware\SeoMetadata;
use App\Models\Company;
use App\Models\User;
use App\Services\Ai\Adapters\OpenAiCompatibleAdapter;
use App\Services\Ai\AiException;
use App\Services\Ai\AiQuotaService;
use App\Services\Ai\SuperBrainShield;
use App\Services\Billing\TaxService;
use App\Support\Ai\RetryPolicy;
use Illuminate\Http\Request;
use Illuminate\Http\Response;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Cache;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Http;
use Tests\TestCase;

/**
 * Phase 5/7 hardening regressions: dependency-aware health probes, request
 * correlation IDs, CORS allowlisting, privacy/SEO responses, dead-letter
 * reporting, AI backoff/context/spend limits and tax calculation.
 */
class Phase5HardeningTest extends TestCase
{
    public function test_liveness_probe_is_dependency_free(): void
    {
        $response = $this->get('/healthz');

        $response->assertOk()->assertJsonPath('status', 'ok');
        $this->assertSame('ok', $response->json('status'));
    }

    public function test_readiness_probe_reports_each_dependency(): void
    {
        $response = $this->get('/health');

        $response->assertOk()
            ->assertJsonPath('status', 'ok')
            ->assertJsonPath('checks.database.ok', true)
            ->assertJsonPath('checks.cache.ok', true)
            ->assertJsonPath('checks.queue.ok', true);
    }

    public function test_request_id_is_generated_and_echoed(): void
    {
        $response = $this->get('/healthz');

        $generated = $response->headers->get('X-Request-ID');
        $this->assertNotNull($generated);
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9._:-]{1,64}$/', (string) $generated);

        $withId = $this->call('GET', '/healthz', [], [], [], ['HTTP_X_REQUEST_ID' => 'trace-phase5-001']);
        $this->assertSame('trace-phase5-001', $withId->headers->get('X-Request-ID'));
    }

    public function test_middleware_rejects_unsafe_request_id_values(): void
    {
        $request = Request::create('/healthz', 'GET', [], [], [], ['HTTP_X_REQUEST_ID' => "<script>alert(1)</script>\n"]);
        $response = (new AssignRequestId)->handle($request, fn () => new Response('ok'));

        $this->assertNotSame("<script>alert(1)</script>\n", $response->headers->get('X-Request-ID'));
        $this->assertMatchesRegularExpression('/^[A-Za-z0-9._:-]{1,64}$/', (string) $response->headers->get('X-Request-ID'));
    }

    public function test_cors_allows_only_configured_origins(): void
    {
        config(['cors.allowed_origins' => ['https://trusted.example', 'https://partner.example']]);

        $allowed = $this->call('OPTIONS', '/api/test', [], [], [], [
            'HTTP_ORIGIN' => 'https://trusted.example',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
        ]);
        $this->assertSame('https://trusted.example', $allowed->headers->get('Access-Control-Allow-Origin'));

        $blocked = $this->call('OPTIONS', '/api/test', [], [], [], [
            'HTTP_ORIGIN' => 'https://attacker.example',
            'HTTP_ACCESS_CONTROL_REQUEST_METHOD' => 'GET',
        ]);
        $this->assertNull($blocked->headers->get('Access-Control-Allow-Origin'));
    }

    public function test_cookie_consent_banner_is_injected_only_when_enabled(): void
    {
        $middleware = new CookieConsent;
        $request = Request::create('/about');
        $respond = fn () => new Response('<html><head></head><body>Hello</body></html>', 200, ['Content-Type' => 'text/html']);

        config(['privacy.cookie_consent.enabled' => true]);
        $enabled = $middleware->handle($request, $respond);
        $this->assertStringContainsString('data-cookie-consent="1"', (string) $enabled->getContent());
        $this->assertStringContainsString('/privacy', (string) $enabled->getContent());

        config(['privacy.cookie_consent.enabled' => false]);
        $disabled = $middleware->handle($request, $respond);
        $this->assertStringNotContainsString('data-cookie-consent', (string) $disabled->getContent());
    }

    public function test_seo_metadata_is_added_without_reflecting_query_strings(): void
    {
        $middleware = new SeoMetadata;
        $request = Request::create('/about?token=secret-value', 'GET');
        $response = $middleware->handle($request, fn () => new Response(
            '<html><head><title>About</title></head><body>Hello</body></html>',
            200,
            ['Content-Type' => 'text/html']
        ));

        $html = (string) $response->getContent();
        $this->assertStringContainsString('name="description"', $html);
        $this->assertStringContainsString('property="og:title"', $html);
        $this->assertStringNotContainsString('secret-value', $html);
    }

    public function test_legal_pages_and_sitemap_are_public(): void
    {
        $this->get('/privacy')->assertOk()->assertSee('Privacy Policy');
        $this->get('/terms')->assertOk()->assertSee('Terms of Service');

        $sitemap = $this->get('/sitemap.xml');
        $sitemap->assertOk()->assertHeader('Content-Type', 'application/xml');
        $sitemap->assertSee('<urlset', false)->assertSee('<loc>', false);
    }

    public function test_failed_job_report_lists_dead_letters_without_payloads(): void
    {
        DB::table('failed_jobs')->insert([
            'uuid' => 'phase5-dead-letter-1',
            'connection' => 'database',
            'queue' => 'default',
            'payload' => '{"displayName":"SecretJob","job":"secret payload"}',
            'exception' => 'RuntimeException: upstream unavailable',
            'failed_at' => now(),
        ]);

        $exitCode = Artisan::call('queue:failed:report', ['--json' => true]);
        $this->assertSame(0, $exitCode);

        $output = Artisan::output();
        $this->assertStringContainsString('phase5-dead-letter-1', $output);
        $this->assertStringNotContainsString('secret payload', $output);
    }

    public function test_scheduler_heartbeat_records_a_marker(): void
    {
        Cache::forget('schedule:heartbeat');

        $this->artisan('schedule:heartbeat')->assertSuccessful();

        $this->assertNotNull(Cache::get('schedule:heartbeat'));
    }

    public function test_ai_context_is_trimmed_to_the_configured_limit(): void
    {
        config([
            'security.ai.shield.enabled' => true,
            'ai.context.max_chars' => 160,
        ]);

        $result = app(SuperBrainShield::class)->sanitizePrompt('system', str_repeat('Overdue invoice summary. ', 40));

        $this->assertTrue($result['trimmed']);
        $this->assertLessThanOrEqual(160, strlen($result['user']));
        $this->assertStringContainsString('CONTEXT TRIMMED', $result['user']);
        $this->assertGreaterThan($result['kept_chars'], $result['original_chars']);
    }

    public function test_versioned_ai_eval_dataset_is_deterministic(): void
    {
        config([
            'security.ai.shield.enabled' => true,
            'security.ai.shield.redact_pii' => true,
        ]);
        $path = __DIR__.'/../Fixtures/ai_eval_dataset_v1.json';
        $dataset = json_decode((string) file_get_contents($path), true, 512, JSON_THROW_ON_ERROR);

        $this->assertSame('1.0.0', $dataset['version']);
        $this->assertNotEmpty($dataset['cases']);

        $shield = app(SuperBrainShield::class);
        foreach ($dataset['cases'] as $case) {
            $result = $shield->sanitize($case['input']);

            if (isset($case['expect']['forbidden_strings'])) {
                foreach ($case['expect']['forbidden_strings'] as $forbidden) {
                    $this->assertStringNotContainsString($forbidden, $result['text'], $case['id']);
                }
            }
            if (isset($case['expect']['redactions_min'])) {
                $this->assertGreaterThanOrEqual($case['expect']['redactions_min'], $result['redactions'], $case['id']);
            }
            if (isset($case['expect']['redactions_max'])) {
                $this->assertLessThanOrEqual($case['expect']['redactions_max'], $result['redactions'], $case['id']);
            }
            if (isset($case['expect']['injection_min'])) {
                $this->assertGreaterThanOrEqual($case['expect']['injection_min'], $result['injections'], $case['id']);
            }
            if (isset($case['expect']['injection_max'])) {
                $this->assertLessThanOrEqual($case['expect']['injection_max'], $result['injections'], $case['id']);
            }
        }
    }

    public function test_daily_spend_cap_blocks_further_ai_requests(): void
    {
        $company = Company::create(['name' => 'Spend Cap Corp', 'is_active' => true, 'currency_code' => 'USD']);
        $user = User::create([
            'name' => 'Spend User',
            'email' => 'spend-user@test.com',
            'password' => Hash::make('password'),
            'company_id' => $company->id,
            'is_active' => true,
        ]);
        $this->actingAs($user);

        config(['ai.spend.daily_usd_cap' => 0.01]);
        $quota = app(AiQuotaService::class);
        $quota->recordSpend($user->id, 0.02);

        $result = $quota->check();

        $this->assertFalse($result['allowed']);
        $this->assertSame(0.01, $result['spend_cap_usd']);
        $this->assertSame(0.02, $result['spend_used_usd']);
    }

    public function test_retry_policy_is_bounded_exponential_and_status_aware(): void
    {
        config(['ai.retry.attempts' => 3, 'ai.retry.base_ms' => 100, 'ai.retry.max_ms' => 250]);

        $this->assertSame(3, RetryPolicy::attempts());
        $this->assertSame(100, RetryPolicy::delayMs(1));
        $this->assertSame(200, RetryPolicy::delayMs(2));
        $this->assertSame(250, RetryPolicy::delayMs(3));
        $this->assertTrue(RetryPolicy::shouldRetry(429));
        $this->assertTrue(RetryPolicy::shouldRetry(503));
        $this->assertFalse(RetryPolicy::shouldRetry(400));
    }

    public function test_provider_adapter_retries_transient_429_then_succeeds(): void
    {
        config([
            'ai.providers.phase5' => [
                'api_key' => 'test-key',
                'base_url' => 'https://api.example.test',
                'path' => '/chat/completions',
                'auth_mode' => 'bearer',
            ],
            'ai.retry.attempts' => 3,
            'ai.retry.base_ms' => 0,
        ]);

        Http::fake([
            'api.example.test/*' => Http::sequence()
                ->push(['error' => 'rate limited'], 429)
                ->push(['error' => 'rate limited'], 429)
                ->push(['model' => 'test-model', 'choices' => [['message' => ['content' => 'recovered']]]], 200),
        ]);

        $result = app(OpenAiCompatibleAdapter::class)->generate('phase5', [
            'model' => 'test-model',
            'temperature' => 0.4,
            'max_tokens' => 16,
            'system' => 'system',
            'user' => 'hello',
        ]);

        $this->assertSame('recovered', $result['content']);
        Http::assertSentCount(3);
    }

    public function test_provider_adapter_stops_after_bounded_attempts(): void
    {
        config([
            'ai.providers.phase5' => [
                'api_key' => 'test-key',
                'base_url' => 'https://api.example.test',
                'path' => '/chat/completions',
                'auth_mode' => 'bearer',
            ],
            'ai.retry.attempts' => 3,
            'ai.retry.base_ms' => 0,
        ]);

        Http::fake(['api.example.test/*' => Http::response(['error' => 'rate limited'], 429)]);

        try {
            app(OpenAiCompatibleAdapter::class)->generate('phase5', [
                'model' => 'test-model',
                'temperature' => 0.4,
                'max_tokens' => 16,
                'system' => 'system',
                'user' => 'hello',
            ]);
            $this->fail('Expected AiException after bounded retries.');
        } catch (AiException) {
            Http::assertSentCount(3);
        }
    }

    public function test_tax_quotes_apply_rates_and_reverse_charge(): void
    {
        $tax = app(TaxService::class);

        $standard = $tax->quote(100.0, 'DE');
        $this->assertSame(19.0, $standard['tax']);
        $this->assertSame(119.0, $standard['total']);

        $reverse = $tax->quote(100.0, 'DE', 'FR12345678901');
        $this->assertTrue($reverse['reverse_charge']);
        $this->assertSame(0.0, $reverse['tax']);

        $zero = $tax->quote(100.0, 'ZZ');
        $this->assertSame(0.0, $zero['tax']);
    }
}
