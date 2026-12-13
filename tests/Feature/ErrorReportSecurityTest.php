<?php

namespace Tests\Feature;

use App\Models\Company;
use App\Models\ErrorReport;
use App\Models\User;
use App\Services\CompanyContext;
use Illuminate\Support\Facades\Hash;
use Tests\TestCase;

/**
 * Regression coverage for the error-report ingestion endpoint.
 *
 * Confirms that client-supplied telemetry is recursively redacted before it
 * reaches the database, and that the endpoint is rate limited.
 */
class ErrorReportSecurityTest extends TestCase
{
    protected Company $company;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->company = Company::create([
            'name' => 'Error Report Security Co',
            'legal_name' => 'Error Report Security Co Limited',
            'email' => 'security@error-report.example',
            'currency_code' => 'USD',
            'is_active' => true,
        ]);

        $this->user = User::create([
            'name' => 'Security Reporter',
            'email' => 'reporter@error-report.example',
            'password' => Hash::make('password'),
            'company_id' => $this->company->id,
            'is_active' => true,
        ]);

        CompanyContext::clear();
    }

    protected function tearDown(): void
    {
        CompanyContext::clear();

        parent::tearDown();
    }

    public function test_nested_request_data_secrets_are_redacted_before_storage(): void
    {
        $message = 'Client telemetry redaction '.uniqid();

        $this->actingAs($this->user)
            ->postJson(route('support.errors.report'), [
                'error_type' => 'error',
                'error_message' => $message,
                'request_data' => [
                    'email' => 'owner@example.test',
                    'password' => 'SuperSecret123!',
                    'api_key' => 'sk-live-should-not-be-stored',
                    'nested' => [
                        'license_token' => 'license-secret-value',
                        'webhook_secret' => 'whsec_fake_secret_123',
                        'note' => 'Bearer abc.def.ghi',
                    ],
                    'deeper' => [
                        'level2' => [
                            'level3' => [
                                'client_secret' => 'deep-secret',
                            ],
                        ],
                    ],
                ],
            ])
            ->assertCreated();

        $report = ErrorReport::query()->where('error_message', $message)->firstOrFail();
        $data = $report->request_data ?? [];

        $this->assertSame('owner@example.test', $data['email'] ?? null);
        $this->assertSame('[REDACTED]', $data['password'] ?? null);
        $this->assertSame('[REDACTED]', $data['api_key'] ?? null);
        $this->assertSame('[REDACTED]', $data['nested']['license_token'] ?? null);
        $this->assertSame('[REDACTED]', $data['nested']['webhook_secret'] ?? null);
        $this->assertSame('[REDACTED]', $data['deeper']['level2']['level3']['client_secret'] ?? null);

        $serialized = (string) json_encode($data);
        $this->assertStringNotContainsString('SuperSecret123!', $serialized);
        $this->assertStringNotContainsString('sk-live-should-not-be-stored', $serialized);
        $this->assertStringNotContainsString('abc.def.ghi', $serialized);
        $this->assertStringNotContainsString('license-secret-value', $serialized);
        $this->assertStringNotContainsString('deep-secret', $serialized);
    }

    public function test_error_report_endpoint_is_rate_limited(): void
    {
        for ($i = 0; $i < 10; $i++) {
            $this->actingAs($this->user)
                ->postJson(route('support.errors.report'), [
                    'error_type' => 'error',
                    'error_message' => 'Rate limit probe '.$i.' '.uniqid(),
                ])
                ->assertCreated();
        }

        $this->actingAs($this->user)
            ->postJson(route('support.errors.report'), [
                'error_type' => 'error',
                'error_message' => 'Rate limit probe overflow '.uniqid(),
            ])
            ->assertStatus(429);
    }
}
