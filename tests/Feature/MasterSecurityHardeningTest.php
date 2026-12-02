<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureTwoFactor;
use App\Models\AuditLog;
use App\Models\Company;
use App\Models\Document;
use App\Models\User;
use App\Services\CompanyContext;
use App\Services\LoginThrottle;
use App\Support\AiEndpointGuard;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use InvalidArgumentException;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class MasterSecurityHardeningTest extends TestCase
{
    protected Company $company;

    protected Company $otherCompany;

    protected User $admin;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(EnsureTwoFactor::class);

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        foreach (['audit_logs.view', 'settings.configure', 'users.view', 'ai.view'] as $permission) {
            Permission::firstOrCreate(['name' => $permission, 'guard_name' => 'web']);
        }

        $role = Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
        $role->syncPermissions(['audit_logs.view', 'settings.configure', 'users.view', 'ai.view']);

        $this->company = Company::create([
            'name' => 'Hardening Own Corp',
            'is_active' => true,
            'currency_code' => 'USD',
        ]);

        $this->otherCompany = Company::create([
            'name' => 'Hardening Other Corp',
            'is_active' => true,
            'currency_code' => 'USD',
        ]);

        $this->admin = User::create([
            'name' => 'Own Security Admin',
            'email' => 'security-admin@test.local',
            'password' => Hash::make('password'),
            'company_id' => $this->company->id,
            'is_active' => true,
        ]);
        $this->admin->assignRole($role);

        CompanyContext::set($this->company->id);
    }

    protected function actingAdmin(): self
    {
        CompanyContext::set($this->company->id);

        return $this->actingAs($this->admin)
            ->withSession([
                'two_factor_verified_at' => now()->timestamp,
                'step_up_verified_at' => now()->timestamp,
            ]);
    }

    public function test_admin_audit_surfaces_are_company_scoped(): void
    {
        CompanyContext::set($this->company->id);
        AuditLog::create([
            'company_id' => $this->company->id,
            'user_id' => $this->admin->id,
            'event' => 'own_ai_audit_marker',
            'module' => 'ai_providers',
            'record_type' => 'AiProvider',
            'record_id' => 1,
        ]);

        $foreignUser = User::create([
            'name' => 'Foreign Audit User',
            'email' => 'foreign-audit@test.local',
            'password' => Hash::make('password'),
            'company_id' => $this->otherCompany->id,
            'is_active' => true,
        ]);

        CompanyContext::set($this->otherCompany->id);
        $foreignLog = AuditLog::create([
            'company_id' => $this->otherCompany->id,
            'user_id' => $foreignUser->id,
            'event' => 'foreign_ai_audit_marker',
            'module' => 'ai_providers',
            'record_type' => 'AiProvider',
            'record_id' => 2,
        ]);

        $this->actingAdmin()
            ->get(route('admin.ai-providers.security'))
            ->assertOk()
            ->assertSee('own_ai_audit_marker')
            ->assertDontSee('foreign_ai_audit_marker');

        $this->actingAdmin()
            ->get(route('admin.audit-logs.index'))
            ->assertOk()
            ->assertDontSee('Foreign Audit User');

        $this->actingAdmin()
            ->get(route('admin.audit-logs.show', $foreignLog))
            ->assertNotFound();
    }

    public function test_ai_provider_endpoint_validation_blocks_private_and_non_https_urls(): void
    {
        $this->actingAdmin()
            ->post(route('admin.ai-providers.store'), [
                'provider' => 'nvidia',
                'api_key' => 'placeholder-key',
                'base_url' => 'https://169.254.169.254/latest',
                'path' => '/meta-data',
            ])
            ->assertSessionHasErrors('base_url');

        $this->assertDatabaseMissing('ai_providers', ['provider' => 'nvidia']);

        try {
            AiEndpointGuard::validateConfiguredUrl('http://127.0.0.1:8080');
            $this->fail('HTTP private endpoint should have been rejected.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_password_reset_returns_identical_status_for_known_and_unknown_emails(): void
    {
        $known = $this->post('/forgot-password', ['email' => $this->admin->email]);
        $unknown = $this->post('/forgot-password', ['email' => 'missing-user@test.local']);

        $known->assertRedirect();
        $unknown->assertRedirect();
        $known->assertSessionHas('status');
        $unknown->assertSessionHas('status');

        $this->assertSame(
            $known->baseResponse->getSession()->get('status'),
            $unknown->baseResponse->getSession()->get('status')
        );
    }

    public function test_login_attempt_key_is_global_per_account_not_per_source_ip(): void
    {
        request()->server->set('REMOTE_ADDR', '203.0.113.10');
        $first = LoginThrottle::attemptKey('Global.User@Test.local');

        request()->server->set('REMOTE_ADDR', '198.51.100.20');
        $second = LoginThrottle::attemptKey('global.user@test.local');

        $this->assertSame($first, $second);
    }

    public function test_upload_without_scanner_is_quarantined_and_not_downloadable(): void
    {
        config(['security.upload.scan_commands' => []]);

        $file = UploadedFile::fake()->createWithContent('notes.txt', 'plain text content');

        $this->actingAdmin()
            ->post(route('admin.documents.store'), [
                'title' => 'Unscanned Test Document',
                'file' => $file,
            ])
            ->assertRedirect();

        $document = Document::query()->where('title', 'Unscanned Test Document')->firstOrFail();

        try {
            $this->assertSame('error', $document->scan_status);
            $this->assertTrue((bool) $document->is_quarantined);

            $this->actingAdmin()
                ->get(route('admin.documents.download', $document))
                ->assertForbidden();
        } finally {
            Storage::disk('local')->delete($document->storage_path);
            $document->delete();
        }
    }
}
