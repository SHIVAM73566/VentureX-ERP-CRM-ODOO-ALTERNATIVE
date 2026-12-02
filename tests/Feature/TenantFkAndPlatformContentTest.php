<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureTwoFactor;
use App\Models\Account;
use App\Models\Company;
use App\Models\Customer;
use App\Models\ProductUpdate;
use App\Models\Supplier;
use App\Models\SystemAnnouncement;
use App\Models\User;
use App\Services\CompanyContext;
use Database\Seeders\CompanySeeder;
use Database\Seeders\MasterDataSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Regressions for the follow-up audit: global platform content must not be
 * mutable by tenant admins, and every foreign-key reference accepted by a
 * tenant-facing form or API must resolve inside the tenant.
 */
class TenantFkAndPlatformContentTest extends TestCase
{
    use RefreshDatabase;

    protected Company $companyA;

    protected Company $companyB;

    protected User $adminA;

    protected User $adminB;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(EnsureTwoFactor::class);
        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $this->seed([
            PermissionSeeder::class,
            RoleSeeder::class,
            MasterDataSeeder::class,
            CompanySeeder::class,
        ]);

        $this->companyA = Company::where('email', 'admin@example.com')->first()
            ?? Company::where('email', 'admin@jainmetal.example')->firstOrFail();

        $this->companyB = Company::create([
            'name' => 'Foreign Content Corp',
            'legal_name' => 'Foreign Content Corporation',
            'email' => 'admin@foreign-content.example',
            'currency_code' => 'USD',
            'is_active' => true,
        ]);

        $this->adminA = User::where('email', 'admin@example.com')->first()
            ?? User::where('email', 'admin@jainmetal.example')->firstOrFail();
        $this->adminA->update(['password' => Hash::make('password')]);

        $this->adminB = User::create([
            'name' => 'Foreign Admin',
            'email' => 'admin@foreign-content.example',
            'password' => Hash::make('password'),
            'company_id' => $this->companyB->id,
            'is_active' => true,
        ]);
        $this->adminB->assignRole('super_admin');

        CompanyContext::set($this->companyA->id);
    }

    protected function tearDown(): void
    {
        CompanyContext::clear();

        parent::tearDown();
    }

    // -----------------------------------------------------------------
    // Global platform content
    // -----------------------------------------------------------------

    public function test_tenant_admin_cannot_publish_a_global_product_update(): void
    {
        $this->actingAs($this->adminA)
            ->post(route('admin.control-center.updates'), [
                'version' => '99.0.0',
                'title' => 'Foreign Update Marker',
                'description' => 'Must not be publishable by a tenant admin.',
                'type' => 'major',
            ])
            ->assertForbidden();

        $this->assertDatabaseMissing('product_updates', ['title' => 'Foreign Update Marker']);
    }

    public function test_tenant_admin_cannot_delete_a_global_announcement(): void
    {
        $announcement = SystemAnnouncement::create([
            'title' => 'Global announcement',
            'message' => 'Platform content.',
            'type' => 'info',
            'target' => 'all',
            'is_active' => true,
            'published_at' => now()->subDay(),
            'created_by' => $this->adminB->id,
        ]);

        $this->actingAs($this->adminA)
            ->delete(route('admin.control-center.announcements.destroy', $announcement))
            ->assertForbidden();

        $this->assertDatabaseHas('system_announcements', ['id' => $announcement->id]);
    }

    public function test_tenant_admin_cannot_delete_a_global_product_update(): void
    {
        $update = ProductUpdate::create([
            'version' => '1.0.0',
            'title' => 'Existing global update',
            'description' => 'Platform content.',
            'type' => 'minor',
            'released_at' => now(),
            'created_by' => $this->adminB->id,
        ]);

        $this->actingAs($this->adminA)
            ->delete(route('admin.control-center.updates.destroy', $update))
            ->assertForbidden();

        $this->assertDatabaseHas('product_updates', ['id' => $update->id]);
    }

    // -----------------------------------------------------------------
    // Web CRM foreign keys
    // -----------------------------------------------------------------

    public function test_web_lead_rejects_a_foreign_assignee(): void
    {
        $this->actingAs($this->adminA)
            ->post(route('leads.store'), [
                'company_name' => 'Lead Co',
                'contact_name' => 'Contact',
                'assigned_to' => $this->adminB->id,
            ])
            ->assertSessionHasErrors('assigned_to');
    }

    public function test_web_opportunity_rejects_foreign_customer_and_assignee(): void
    {
        $customer = Customer::create([
            'company_id' => $this->companyB->id,
            'name' => 'Foreign Opportunity Customer',
            'status' => 'active',
            'created_by' => $this->adminB->id,
        ]);

        $this->actingAs($this->adminA)
            ->post(route('opportunities.store'), [
                'name' => 'Cross tenant opportunity',
                'customer_id' => $customer->id,
                'assigned_to' => $this->adminB->id,
            ])
            ->assertSessionHasErrors(['customer_id', 'assigned_to']);
    }

    public function test_web_activity_rejects_a_foreign_assignee(): void
    {
        $this->actingAs($this->adminA)
            ->post(route('crm.activities.store'), [
                'title' => 'Cross tenant activity',
                'assigned_to' => $this->adminB->id,
            ])
            ->assertSessionHasErrors('assigned_to');
    }

    // -----------------------------------------------------------------
    // Web inventory and finance foreign keys
    // -----------------------------------------------------------------

    public function test_web_product_rejects_a_foreign_supplier(): void
    {
        $supplier = Supplier::create([
            'company_id' => $this->companyB->id,
            'name' => 'Foreign Supplier',
            'status' => 'approved',
            'created_by' => $this->adminB->id,
        ]);

        $this->actingAs($this->adminA)
            ->post(route('inventory.products.store'), [
                'name' => 'Product With Foreign Supplier',
                'status' => 'active',
                'supplier_id' => $supplier->id,
            ])
            ->assertSessionHasErrors('supplier_id');
    }

    public function test_web_warehouse_rejects_a_foreign_manager(): void
    {
        $this->actingAs($this->adminA)
            ->post(route('inventory.warehouses.store'), [
                'code' => 'WHS-FOREIGN-MGR',
                'name' => 'Warehouse With Foreign Manager',
                'status' => 'active',
                'manager_id' => $this->adminB->id,
            ])
            ->assertSessionHasErrors('manager_id');
    }

    public function test_web_journal_rejects_a_foreign_account(): void
    {
        $foreignAccount = Account::create([
            'company_id' => $this->companyB->id,
            'code' => '9001',
            'name' => 'Foreign Account',
            'type' => 'asset',
            'is_active' => true,
        ]);

        $this->actingAs($this->adminA)
            ->post(route('finance.journals.store'), [
                'date' => now()->toDateString(),
                'description' => 'Cross tenant journal',
                'lines' => [
                    ['account_id' => $foreignAccount->id, 'debit' => 10, 'credit' => 0],
                    ['account_id' => $foreignAccount->id, 'debit' => 0, 'credit' => 10],
                ],
            ])
            ->assertSessionHasErrors('lines.0.account_id');
    }

    public function test_web_account_rejects_a_foreign_parent(): void
    {
        $foreignParent = Account::create([
            'company_id' => $this->companyB->id,
            'code' => '9002',
            'name' => 'Foreign Parent',
            'type' => 'asset',
            'is_active' => true,
        ]);

        $this->actingAs($this->adminA)
            ->post(route('finance.accounts.store'), [
                'code' => '9100',
                'name' => 'Child Account',
                'type' => 'asset',
                'parent_id' => $foreignParent->id,
            ])
            ->assertSessionHasErrors('parent_id');
    }

    // -----------------------------------------------------------------
    // API foreign keys
    // -----------------------------------------------------------------

    public function test_api_lead_rejects_a_foreign_assignee(): void
    {
        Sanctum::actingAs($this->adminA, ['*']);

        $this->postJson(route('api.leads.store'), [
            'company_name' => 'API Lead Co',
            'assigned_to' => $this->adminB->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('assigned_to');
    }

    public function test_api_opportunity_rejects_a_foreign_assignee(): void
    {
        $customer = Customer::create([
            'company_id' => $this->companyA->id,
            'name' => 'Local Opportunity Customer',
            'status' => 'active',
            'created_by' => $this->adminA->id,
        ]);

        Sanctum::actingAs($this->adminA, ['*']);

        $this->postJson(route('api.opportunities.store'), [
            'name' => 'API opportunity',
            'customer_id' => $customer->id,
            'assigned_to' => $this->adminB->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('assigned_to');
    }

    public function test_api_warehouse_rejects_a_foreign_manager(): void
    {
        Sanctum::actingAs($this->adminA, ['*']);

        $this->postJson(route('api.warehouses.store'), [
            'code' => 'WHS-API-FOREIGN',
            'name' => 'API warehouse with foreign manager',
            'manager_id' => $this->adminB->id,
        ])->assertUnprocessable()->assertJsonValidationErrors('manager_id');
    }
}
