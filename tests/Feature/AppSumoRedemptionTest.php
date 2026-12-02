<?php

namespace Tests\Feature;

use App\Console\Commands\ImportAppSumoCodes;
use App\Http\Middleware\EnsureTwoFactor;
use App\Http\Middleware\StepUpAuth;
use App\Models\AppSumoCode;
use App\Models\Company;
use App\Models\User;
use App\Services\AppSumoRedemptionService;
use App\Services\CompanyContext;
use Database\Seeders\CompanySeeder;
use Database\Seeders\MasterDataSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class AppSumoRedemptionTest extends TestCase
{
    use RefreshDatabase;

    protected Company $company;

    protected Company $foreignCompany;

    protected User $admin;

    protected AppSumoRedemptionService $service;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware([EnsureTwoFactor::class, StepUpAuth::class]);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->seed([
            PermissionSeeder::class,
            RoleSeeder::class,
            MasterDataSeeder::class,
            CompanySeeder::class,
        ]);

        config(['appsumo.pepper' => 'test-appsumo-pepper-not-a-secret']);

        $this->company = Company::where('email', 'admin@example.com')->first()
            ?? Company::where('email', 'admin@jainmetal.example')->firstOrFail();
        $this->foreignCompany = Company::create([
            'name' => 'Other AppSumo Buyer',
            'email' => 'admin@other-appsumo.example',
            'currency_code' => 'USD',
            'is_active' => true,
        ]);

        $this->admin = User::where('email', 'admin@example.com')->first()
            ?? User::where('email', 'admin@jainmetal.example')->firstOrFail();
        $this->admin->update(['password' => Hash::make('password')]);
        $this->admin->assignRole('super_admin');

        CompanyContext::set($this->company->id);
        $this->service = app(AppSumoRedemptionService::class);
    }

    protected function tearDown(): void
    {
        CompanyContext::clear();

        parent::tearDown();
    }

    protected function addCode(string $code): AppSumoCode
    {
        return AppSumoCode::create(['code_hash' => $this->service->hash($code)]);
    }

    public function test_first_code_activates_one_code_tier_without_storing_the_raw_code(): void
    {
        $code = 'APPSUMO-ONE-123';
        $this->addCode($code);

        $result = $this->service->redeem($this->company->id, strtolower($code));

        $this->assertTrue($result['ok']);
        $this->assertSame(1, $result['tier']);
        $this->assertSame(1, $this->service->status($this->company->id)['count']);
        $this->assertDatabaseMissing('appsumo_codes', ['code_hash' => $code]);
        $this->assertDatabaseHas('settings', [
            'company_id' => $this->company->id,
            'key' => 'appsumo.code_count',
            'value' => '1',
        ]);
    }

    public function test_second_code_stacks_to_two_code_tier(): void
    {
        $this->addCode('APPSUMO-ONE-123');
        $this->addCode('APPSUMO-TWO-456');

        $this->service->redeem($this->company->id, 'APPSUMO-ONE-123');
        $result = $this->service->redeem($this->company->id, 'APPSUMO-TWO-456');

        $this->assertTrue($result['ok']);
        $this->assertSame(2, $result['tier']);
        $this->assertSame(2, $this->service->status($this->company->id)['count']);
    }

    public function test_third_code_is_rejected_and_does_not_change_the_tier(): void
    {
        $this->addCode('APPSUMO-ONE-123');
        $this->addCode('APPSUMO-TWO-456');
        $this->addCode('APPSUMO-THREE-789');

        $this->service->redeem($this->company->id, 'APPSUMO-ONE-123');
        $this->service->redeem($this->company->id, 'APPSUMO-TWO-456');
        $result = $this->service->redeem($this->company->id, 'APPSUMO-THREE-789');

        $this->assertFalse($result['ok']);
        $this->assertSame(2, $this->service->status($this->company->id)['count']);
        $this->assertNull(AppSumoCode::query()->where('code_hash', $this->service->hash('APPSUMO-THREE-789'))->value('company_id'));
    }

    public function test_code_redeemed_by_another_company_is_rejected(): void
    {
        $this->addCode('APPSUMO-FOREIGN-000');

        $first = $this->service->redeem($this->foreignCompany->id, 'APPSUMO-FOREIGN-000');
        $second = $this->service->redeem($this->company->id, 'APPSUMO-FOREIGN-000');

        $this->assertTrue($first['ok']);
        $this->assertFalse($second['ok']);
        $this->assertSame(0, $this->service->status($this->company->id)['count']);
    }

    public function test_unknown_code_is_rejected(): void
    {
        $result = $this->service->redeem($this->company->id, 'NOT-IMPORTED');

        $this->assertFalse($result['ok']);
        $this->assertSame(0, $this->service->status($this->company->id)['count']);
    }

    public function test_settings_page_accepts_a_code_without_any_card_field(): void
    {
        $this->addCode('APPSUMO-FORM-111');

        $this->actingAs($this->admin)
            ->post(route('admin.settings.appsumo.redeem'), [
                'appsumo_code' => 'APPSUMO-FORM-111',
            ])
            ->assertRedirect();

        $this->assertSame(1, $this->service->status($this->company->id)['count']);
    }

    public function test_import_command_never_prints_raw_codes(): void
    {
        $path = tempnam(sys_get_temp_dir(), 'appsumo-codes-');
        file_put_contents($path, "code\nAPPSUMO-IMPORTED-222\n");

        $this->artisan(ImportAppSumoCodes::class, ['file' => $path])
            ->expectsOutputToContain('Imported codes: 1')
            ->assertSuccessful();

        @unlink($path);

        $this->assertDatabaseHas('appsumo_codes', [
            'code_hash' => $this->service->hash('APPSUMO-IMPORTED-222'),
        ]);
        $this->assertDatabaseMissing('appsumo_codes', ['code_hash' => 'APPSUMO-IMPORTED-222']);
    }

    public function test_dashboard_shows_a_code_field_to_a_non_super_admin_buyer(): void
    {
        $this->admin->removeRole('super_admin');
        $this->admin->givePermissionTo('customers.view');

        $this->actingAs($this->admin)
            ->get(route('dashboard'))
            ->assertOk()
            ->assertSee('Apply an AppSumo code')
            ->assertSee('name="appsumo_code"', false)
            ->assertSee(route('appsumo.redeem'), false);
    }

    public function test_dashboard_form_redeems_without_configure_permission(): void
    {
        $this->addCode('APPSUMO-DASH-333');
        $this->admin->removeRole('super_admin');
        $this->admin->givePermissionTo('customers.view');

        $this->actingAs($this->admin)
            ->post(route('appsumo.redeem'), ['appsumo_code' => 'APPSUMO-DASH-333'])
            ->assertRedirect(route('dashboard'));

        $this->assertSame(1, $this->service->status($this->company->id)['count']);
    }

    public function test_headerless_appsumo_csv_imports_every_code_without_printing_codes(): void
    {
        $first = 'APPSUMO-HEADLESS-ONE';
        $second = 'APPSUMO-HEADLESS-TWO';
        $path = tempnam(sys_get_temp_dir(), 'appsumo-headless-');
        file_put_contents($path, $first."\n".$second."\n");

        Artisan::call(ImportAppSumoCodes::class, ['file' => $path]);
        $output = Artisan::output();
        @unlink($path);

        $this->assertStringContainsString('Imported codes: 2', $output);
        $this->assertStringNotContainsString($first, $output);
        $this->assertStringNotContainsString($second, $output);
        $this->assertDatabaseHas('appsumo_codes', ['code_hash' => $this->service->hash($first)]);
        $this->assertDatabaseHas('appsumo_codes', ['code_hash' => $this->service->hash($second)]);
    }
}
