<?php

namespace Tests\Feature;

use App\Models\User;
use App\Services\CompanyContext;
use App\Services\Installer\InstallerService;
use App\Services\Installer\InstallState;
use Database\Seeders\MasterDataSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Storage;
use Spatie\Permission\Models\Role;
use Tests\TestCase;

class InstallerIndustryTest extends TestCase
{
    use RefreshDatabase;

    private string $flagPath = '';

    public function createApplication()
    {
        $app = parent::createApplication();

        $directory = sys_get_temp_dir().DIRECTORY_SEPARATOR.'venturex-industry-test';
        if (! is_dir($directory)) {
            mkdir($directory, 0777, true);
        }

        $this->flagPath = $directory.DIRECTORY_SEPARATOR.'installed-'.uniqid('', true).'.flag';
        $app['config']->set('installer.flag_path', $this->flagPath);

        return $app;
    }

    protected function setUp(): void
    {
        parent::setUp();

        if (file_exists($this->flagPath)) {
            @unlink($this->flagPath);
        }
        app(InstallState::class)->reset();

        Storage::fake('local');

        $this->seed([
            PermissionSeeder::class,
            RoleSeeder::class,
            MasterDataSeeder::class,
        ]);
        Role::firstOrCreate(['name' => 'super_admin', 'guard_name' => 'web']);
    }

    protected function tearDown(): void
    {
        CompanyContext::clear();

        if (file_exists($this->flagPath)) {
            @unlink($this->flagPath);
        }

        parent::tearDown();
    }

    public function test_installer_saves_the_industry_selected_by_a_new_company(): void
    {
        $this->post(route('installer.company.store'), [
            'company_name' => 'New SME Works',
            'currency_code' => 'USD',
            'industry' => 'Retail and distribution',
            'admin_name' => 'Owner Person',
            'admin_email' => 'owner@new-sme.example',
            'admin_password' => 'StrongPass123!',
            'admin_password_confirmation' => 'StrongPass123!',
        ])->assertRedirect(route('installer.run'));

        $this->assertSame(
            'Retail and distribution',
            session('installer_company.industry')
        );

        $company = app(InstallerService::class)->createCompanyAndSuperAdmin(
            session('installer_company'),
            [...session('installer_admin'), 'admin_password' => 'StrongPass123!']
        );

        $this->assertSame('Retail and distribution', $company->industry);
        $this->assertDatabaseHas('companies', [
            'id' => $company->id,
            'industry' => 'Retail and distribution',
        ]);
        $this->assertNotNull(User::where('email', 'owner@new-sme.example')->first());
    }
}
