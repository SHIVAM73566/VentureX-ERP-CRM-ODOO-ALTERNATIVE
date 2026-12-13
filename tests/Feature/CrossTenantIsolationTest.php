<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureTwoFactor;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\Invoice;
use App\Models\RagDocument;
use App\Models\RagPipeline;
use App\Models\User;
use App\Services\CompanyContext;
use App\Services\Rag\VectorStoreService;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\Sanctum;
use Spatie\Permission\Models\Permission;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

class CrossTenantIsolationTest extends TestCase
{
    protected Company $company;

    protected Company $otherCompany;

    protected User $user;

    protected function setUp(): void
    {
        parent::setUp();

        $this->withoutMiddleware(EnsureTwoFactor::class);

        app(PermissionRegistrar::class)->forgetCachedPermissions();

        $permissionNames = [
            'customers.view', 'customers.create', 'customers.edit', 'customers.delete',
            'leads.view', 'leads.create', 'leads.edit', 'leads.delete',
            'opportunities.view', 'opportunities.create', 'opportunities.edit', 'opportunities.delete',
            'sales.view', 'sales.edit', 'sales.delete', 'ai.view',
        ];

        foreach ($permissionNames as $permissionName) {
            Permission::firstOrCreate([
                'name' => $permissionName,
                'guard_name' => 'web',
            ]);
        }

        $role = Role::firstOrCreate([
            'name' => 'isolation_admin',
            'guard_name' => 'web',
        ]);
        $role->syncPermissions($permissionNames);

        $this->company = Company::create([
            'name' => 'Isolation Owner Corp',
            'is_active' => true,
            'currency_code' => 'USD',
        ]);

        $this->otherCompany = Company::create([
            'name' => 'Isolation Other Corp',
            'is_active' => true,
            'currency_code' => 'USD',
        ]);

        $this->user = User::create([
            'name' => 'Isolation Owner',
            'email' => 'isolation-owner@test.local',
            'password' => Hash::make('password'),
            'company_id' => $this->company->id,
            'is_active' => true,
        ]);
        $this->user->assignRole($role);

        CompanyContext::set($this->company->id);
    }

    protected function actingAsOwner(): self
    {
        CompanyContext::set($this->company->id);

        return $this->actingAs($this->user)
            ->withSession(['two_factor_verified_at' => now()->timestamp]);
    }

    protected function actingAsApiOwner(): self
    {
        CompanyContext::set($this->company->id);
        Sanctum::actingAs($this->user, ['*']);

        return $this;
    }

    protected function foreignCustomer(string $name = 'Foreign Customer'): Customer
    {
        return Customer::create([
            'company_id' => $this->otherCompany->id,
            'name' => $name,
            'status' => 'active',
        ]);
    }

    protected function foreignInvoice(): Invoice
    {
        return Invoice::create([
            'company_id' => $this->otherCompany->id,
            'invoice_number' => 'FOREIGN-INV-1',
            'status' => 'draft',
            'issue_date' => now()->toDateString(),
            'total' => 100,
        ]);
    }

    // =====================================================================
    // Web surface
    // =====================================================================

    public function test_web_customer_index_does_not_show_another_company_records(): void
    {
        $this->foreignCustomer();

        Customer::create([
            'company_id' => $this->company->id,
            'name' => 'Own Customer',
            'status' => 'active',
        ]);

        $this->actingAsOwner()
            ->get(route('customers.index'))
            ->assertOk()
            ->assertSee('Own Customer')
            ->assertDontSee('Foreign Customer');
    }

    public function test_web_user_cannot_view_update_or_delete_another_company_customer(): void
    {
        $foreignCustomer = $this->foreignCustomer();

        $this->actingAsOwner()
            ->get(route('customers.show', $foreignCustomer))
            ->assertForbidden();

        $this->actingAsOwner()
            ->put(route('customers.update', $foreignCustomer), ['name' => 'Hijacked Customer'])
            ->assertForbidden();

        $this->actingAsOwner()
            ->delete(route('customers.destroy', $foreignCustomer))
            ->assertForbidden();

        $this->assertDatabaseHas('customers', [
            'id' => $foreignCustomer->id,
            'name' => 'Foreign Customer',
            'deleted_at' => null,
        ]);
    }

    public function test_web_user_cannot_view_or_update_another_company_invoice(): void
    {
        $foreignInvoice = $this->foreignInvoice();

        $this->actingAsOwner()
            ->get(route('sales.invoices.show', $foreignInvoice))
            ->assertForbidden();

        $this->actingAsOwner()
            ->put(route('sales.invoices.update', $foreignInvoice), ['status' => 'paid'])
            ->assertForbidden();

        $this->assertDatabaseHas('invoices', [
            'id' => $foreignInvoice->id,
            'status' => 'draft',
            'deleted_at' => null,
        ]);
    }

    // =====================================================================
    // API surface
    // =====================================================================

    public function test_api_customer_index_does_not_leak_another_company_records(): void
    {
        $this->foreignCustomer();

        Customer::create([
            'company_id' => $this->company->id,
            'name' => 'Own Customer',
            'status' => 'active',
        ]);

        $this->actingAsApiOwner()
            ->getJson(route('api.customers.index'))
            ->assertOk()
            ->assertJsonCount(1, 'data')
            ->assertJsonFragment(['name' => 'Own Customer'])
            ->assertJsonMissing(['name' => 'Foreign Customer']);
    }

    public function test_api_user_cannot_show_update_or_delete_another_company_customer(): void
    {
        $foreignCustomer = $this->foreignCustomer();

        $this->actingAsApiOwner()
            ->getJson(route('api.customers.show', $foreignCustomer))
            ->assertForbidden();

        $this->actingAsApiOwner()
            ->putJson(route('api.customers.update', $foreignCustomer), ['name' => 'Hijacked Customer'])
            ->assertForbidden();

        $this->actingAsApiOwner()
            ->deleteJson(route('api.customers.destroy', $foreignCustomer))
            ->assertForbidden();

        $this->assertDatabaseHas('customers', [
            'id' => $foreignCustomer->id,
            'name' => 'Foreign Customer',
            'deleted_at' => null,
        ]);
    }

    public function test_api_user_cannot_show_or_update_another_company_invoice(): void
    {
        $foreignInvoice = $this->foreignInvoice();

        $this->actingAsApiOwner()
            ->getJson(route('api.invoices.show', $foreignInvoice))
            ->assertForbidden();

        $this->actingAsApiOwner()
            ->putJson(route('api.invoices.update', $foreignInvoice), ['status' => 'paid'])
            ->assertForbidden();

        $this->assertDatabaseHas('invoices', [
            'id' => $foreignInvoice->id,
            'status' => 'draft',
            'deleted_at' => null,
        ]);
    }

    public function test_api_rejects_branch_ids_from_another_company(): void
    {
        $ownBranch = Branch::create([
            'company_id' => $this->company->id,
            'name' => 'Own API Branch',
            'is_active' => true,
        ]);

        $foreignBranch = Branch::create([
            'company_id' => $this->otherCompany->id,
            'name' => 'Foreign API Branch',
            'is_active' => true,
        ]);

        $ownCustomer = Customer::create([
            'company_id' => $this->company->id,
            'name' => 'Own API Customer',
            'status' => 'active',
        ]);

        // Cross-tenant branch references must be rejected by validation.
        $this->actingAsApiOwner()
            ->postJson(route('api.customers.store'), [
                'name' => 'Customer With Foreign Branch',
                'branch_id' => $foreignBranch->id,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('branch_id');

        $this->actingAsApiOwner()
            ->postJson(route('api.leads.store'), [
                'company_name' => 'Lead With Foreign Branch',
                'branch_id' => $foreignBranch->id,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('branch_id');

        $this->actingAsApiOwner()
            ->postJson(route('api.opportunities.store'), [
                'name' => 'Opportunity With Foreign Branch',
                'customer_id' => $ownCustomer->id,
                'branch_id' => $foreignBranch->id,
            ])
            ->assertStatus(422)
            ->assertJsonValidationErrors('branch_id');

        // An own-company branch is accepted and persisted.
        $this->actingAsApiOwner()
            ->postJson(route('api.customers.store'), [
                'name' => 'Customer With Own Branch',
                'branch_id' => $ownBranch->id,
            ])
            ->assertCreated();

        $this->assertDatabaseHas('customers', [
            'company_id' => $this->company->id,
            'name' => 'Customer With Own Branch',
            'branch_id' => $ownBranch->id,
        ]);
    }

    // =====================================================================
    // Tenant-owned reference data and RAG counts
    // =====================================================================

    public function test_customer_forms_only_offer_branches_from_the_current_company(): void
    {
        Branch::create([
            'company_id' => $this->company->id,
            'name' => 'Own Branch',
            'is_active' => true,
        ]);

        Branch::create([
            'company_id' => $this->otherCompany->id,
            'name' => 'Foreign Branch',
            'is_active' => true,
        ]);

        $this->actingAsOwner()
            ->get(route('customers.create'))
            ->assertOk()
            ->assertSee('Own Branch')
            ->assertDontSee('Foreign Branch');

        $ownCustomer = Customer::create([
            'company_id' => $this->company->id,
            'name' => 'Own Customer',
            'status' => 'active',
        ]);

        $this->actingAsOwner()
            ->get(route('customers.edit', $ownCustomer))
            ->assertOk()
            ->assertSee('Own Branch')
            ->assertDontSee('Foreign Branch');
    }

    public function test_rag_pipeline_document_count_excludes_another_company(): void
    {
        app(VectorStoreService::class)->ensurePipelines();

        $pipeline = RagPipeline::query()->where('domain', 'crm')->firstOrFail();

        RagDocument::create([
            'company_id' => $this->company->id,
            'pipeline_id' => $pipeline->id,
            'source_type' => Customer::class,
            'source_id' => 1,
            'title' => 'Own RAG Document',
            'content' => 'Own company document body',
        ]);

        RagDocument::create([
            'company_id' => $this->otherCompany->id,
            'pipeline_id' => $pipeline->id,
            'source_type' => Customer::class,
            'source_id' => 2,
            'title' => 'Foreign RAG Document',
            'content' => 'Foreign company document body',
        ]);

        $this->actingAsOwner()
            ->get(route('ai.rag.pipeline', $pipeline))
            ->assertOk()
            ->assertJsonPath('pipeline.documents', 1);
    }
}
