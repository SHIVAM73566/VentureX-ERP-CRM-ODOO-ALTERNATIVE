<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureTwoFactor;
use App\Models\Account;
use App\Models\ApprovalRequest;
use App\Models\Branch;
use App\Models\Company;
use App\Models\Customer;
use App\Models\ErrorReport;
use App\Models\JournalEntry;
use App\Models\Payment;
use App\Models\Product;
use App\Models\Quotation;
use App\Models\QuotationItem;
use App\Models\SalesOrder;
use App\Models\StockMovement;
use App\Models\SupportTicket;
use App\Models\SystemAnnouncement;
use App\Models\User;
use App\Models\Warehouse;
use App\Services\Ai\AiQuotaService;
use App\Services\AutoJournalService;
use App\Services\CompanyContext;
use App\Services\SecurityStateService;
use App\Services\StockService;
use Database\Seeders\CompanySeeder;
use Database\Seeders\MasterDataSeeder;
use Database\Seeders\PermissionSeeder;
use Database\Seeders\RoleSeeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Spatie\Permission\Models\Role;
use Spatie\Permission\PermissionRegistrar;
use Tests\TestCase;

/**
 * Regression coverage for the tenant-admin control-plane audit.
 *
 * Each test reproduces a confirmed cross-tenant bypass or an integrity gap
 * and asserts that the deterministic fix holds. No secrets, customer data,
 * or production configuration are used.
 */
class AdminTenantIsolationFixTest extends TestCase
{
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
            'name' => 'Rival Industries',
            'legal_name' => 'Rival Industries Limited',
            'email' => 'admin@rival.example',
            'currency_code' => 'USD',
            'is_active' => true,
        ]);

        $this->adminA = User::where('email', 'admin@example.com')->first()
            ?? User::where('email', 'admin@jainmetal.example')->firstOrFail();
        $this->adminA->update(['password' => Hash::make('password')]);

        $this->adminB = User::create([
            'name' => 'Rival Admin',
            'email' => 'admin@rival.example',
            'password' => Hash::make('password'),
            'company_id' => $this->companyB->id,
            'is_active' => true,
        ]);
        $this->adminB->assignRole('super_admin');

        CompanyContext::clear();
    }

    protected function tearDown(): void
    {
        CompanyContext::clear();

        parent::tearDown();
    }

    protected function privilegedSession(): array
    {
        return [
            'two_factor_verified_at' => now()->timestamp,
            'step_up_verified_at' => now()->timestamp,
        ];
    }

    // -----------------------------------------------------------------
    // Finding 1: user management cross-tenant writes
    // -----------------------------------------------------------------

    public function test_tenant_admin_cannot_list_users_from_another_tenant(): void
    {
        $rival = User::create([
            'name' => 'Rival Ranger',
            'email' => 'rival-ranger@isolation.example',
            'password' => Hash::make('password'),
            'company_id' => $this->companyB->id,
            'is_active' => true,
        ]);

        $this->actingAs($this->adminA)
            ->get(route('admin.users.index'))
            ->assertOk()
            ->assertDontSee($rival->email);
    }

    public function test_tenant_admin_cannot_create_user_in_another_tenant(): void
    {
        $viewer = Role::where('name', 'viewer')->firstOrFail();

        $this->actingAs($this->adminA)->post(route('admin.users.store'), [
            'name' => 'Cross Tenant User',
            'email' => 'cross-tenant-user@isolation.example',
            'password' => 'StrongPass123!',
            'password_confirmation' => 'StrongPass123!',
            'company_id' => $this->companyB->id,
            'roles' => [$viewer->id],
        ])->assertRedirect(route('admin.users.index'));

        $this->assertDatabaseHas('users', [
            'email' => 'cross-tenant-user@isolation.example',
            'company_id' => $this->companyA->id,
        ]);
        $this->assertDatabaseMissing('users', [
            'email' => 'cross-tenant-user@isolation.example',
            'company_id' => $this->companyB->id,
        ]);
    }

    public function test_tenant_admin_cannot_move_own_user_to_another_tenant(): void
    {
        $viewer = Role::where('name', 'viewer')->firstOrFail();
        $target = User::create([
            'name' => 'Local User',
            'email' => 'local-user@isolation.example',
            'password' => Hash::make('password'),
            'company_id' => $this->companyA->id,
            'is_active' => true,
        ]);

        $this->actingAs($this->adminA)->put(route('admin.users.update', $target), [
            'name' => 'Local User',
            'email' => 'local-user@isolation.example',
            'company_id' => $this->companyB->id,
            'roles' => [$viewer->id],
        ])->assertRedirect(route('admin.users.index'));

        $this->assertSame($this->companyA->id, (int) $target->fresh()->company_id);
    }

    public function test_tenant_admin_can_assign_own_company_branch_when_updating_user(): void
    {
        $viewer = Role::where('name', 'viewer')->firstOrFail();
        $branch = Branch::create([
            'company_id' => $this->companyA->id,
            'name' => 'Company A Branch',
            'is_active' => true,
        ]);
        $target = User::create([
            'name' => 'Branch Assignee',
            'email' => 'branch-assignee@isolation.example',
            'password' => Hash::make('password'),
            'company_id' => $this->companyA->id,
            'is_active' => true,
        ]);

        $this->actingAs($this->adminA)->put(route('admin.users.update', $target), [
            'name' => 'Branch Assignee',
            'email' => 'branch-assignee@isolation.example',
            'branch_id' => $branch->id,
            'roles' => [$viewer->id],
        ])->assertRedirect(route('admin.users.index'));

        $this->assertSame($branch->id, (int) $target->fresh()->branch_id);
    }

    // -----------------------------------------------------------------
    // Finding 2: global role rewriting
    // -----------------------------------------------------------------

    public function test_tenant_admin_cannot_rewrite_global_super_admin_role(): void
    {
        $superAdminRole = Role::where('name', 'super_admin')->firstOrFail();
        $permissionIds = Role::where('name', 'company_admin')->firstOrFail()->permissions->pluck('id')->all();
        // Never include the full permission set held by the super_admin role.
        $permissionIds = array_slice($permissionIds, 0, 3);

        $this->actingAs($this->adminA)->put(route('admin.roles.update', $superAdminRole), [
            'name' => 'super_admin',
            'permissions' => $permissionIds,
        ])->assertForbidden();

        $this->assertCount(
            $superAdminRole->permissions()->count(),
            $superAdminRole->fresh()->permissions
        );
    }

    // -----------------------------------------------------------------
    // Finding 3: company management
    // -----------------------------------------------------------------

    public function test_tenant_admin_cannot_view_or_modify_another_company(): void
    {
        $this->actingAs($this->adminA)
            ->get(route('admin.companies.edit', $this->companyB))
            ->assertForbidden();

        $this->actingAs($this->adminA)
            ->put(route('admin.companies.update', $this->companyB), [
                'name' => 'Hijacked Company',
                'email' => 'admin@rival.example',
                'currency_code' => 'USD',
                'is_active' => false,
            ])
            ->assertForbidden();

        $this->assertDatabaseHas('companies', [
            'id' => $this->companyB->id,
            'name' => 'Rival Industries',
            'is_active' => true,
        ]);
    }

    // -----------------------------------------------------------------
    // Finding 4: support/error/approval bypasses
    // -----------------------------------------------------------------

    public function test_tenant_admin_cannot_access_another_tenants_support_ticket(): void
    {
        $ticket = SupportTicket::create([
            'company_id' => $this->companyB->id,
            'user_id' => $this->adminB->id,
            'ticket_number' => 'TKT-RIVAL-9001',
            'subject' => 'Rival only ticket',
            'description' => 'Should never be visible to company A.',
            'status' => 'open',
            'priority' => 'medium',
            'category' => 'bug',
        ]);

        $this->actingAs($this->adminA)
            ->get(route('admin.support.tickets.show', $ticket))
            ->assertForbidden();
    }

    public function test_tenant_admin_cannot_access_another_tenants_error_report(): void
    {
        $error = ErrorReport::create([
            'company_id' => $this->companyB->id,
            'user_id' => $this->adminB->id,
            'error_hash' => 'rival-only-error-hash',
            'error_type' => 'exception',
            'error_message' => 'Rival only error',
            'status' => 'new',
            'module' => 'sales',
        ]);

        $this->actingAs($this->adminA)
            ->get(route('admin.errors.show', $error))
            ->assertForbidden();
    }

    public function test_tenant_admin_cannot_access_another_tenants_approval_request(): void
    {
        $approval = ApprovalRequest::create([
            'company_id' => $this->companyB->id,
            'requester_id' => $this->adminB->id,
            'request_type' => 'payment',
            'title' => 'Rival only approval',
            'risk_level' => 'low',
            'required_approvals' => 1,
        ]);

        $this->actingAs($this->adminA)
            ->get(route('admin.approvals.show', $approval))
            ->assertNotFound();
    }

    // -----------------------------------------------------------------
    // Finding 5: tenant-scoped emergency lockdown
    // -----------------------------------------------------------------

    public function test_emergency_lockdown_is_tenant_scoped(): void
    {
        $this->actingAs($this->adminA)
            ->withSession($this->privilegedSession())
            ->post(route('security.lockdown'), ['active' => true])
            ->assertRedirect();

        $this->assertTrue(SecurityStateService::lockdownEnabled($this->companyA->id));
        $this->assertFalse(SecurityStateService::lockdownEnabled($this->companyB->id));
    }

    // -----------------------------------------------------------------
    // Finding 6: tenant-scoped AI quota overrides
    // -----------------------------------------------------------------

    public function test_ai_quota_overrides_are_tenant_scoped(): void
    {
        $this->actingAs($this->adminA)->put(route('admin.ai-quotas.update'), [
            'quotas' => [
                'viewer' => ['daily' => 1, 'weekly' => 2],
            ],
        ])->assertRedirect();

        $this->assertDatabaseHas('settings', [
            'company_id' => $this->companyA->id,
            'key' => 'ai.quota.overrides',
        ]);
        $this->assertDatabaseMissing('settings', [
            'company_id' => $this->companyB->id,
            'key' => 'ai.quota.overrides',
        ]);

        CompanyContext::set($this->companyB->id);
        $this->assertSame([], app(AiQuotaService::class)->getOverrides());
    }

    // -----------------------------------------------------------------
    // Finding 7: session revocation
    // -----------------------------------------------------------------

    public function test_user_cannot_revoke_another_users_session(): void
    {
        $sessionId = 'rival-session-id';
        DB::table('sessions')->insert([
            'id' => $sessionId,
            'user_id' => $this->adminB->id,
            'ip_address' => '127.0.0.1',
            'user_agent' => 'test',
            'payload' => 'payload',
            'last_activity' => now()->timestamp,
        ]);

        $this->actingAs($this->adminA)
            ->delete(route('sessions.destroy', $sessionId))
            ->assertForbidden();

        $this->assertDatabaseHas('sessions', ['id' => $sessionId]);
    }

    // -----------------------------------------------------------------
    // Feature integrity fixes
    // -----------------------------------------------------------------

    public function test_quotation_conversion_is_idempotent(): void
    {
        $customer = Customer::create([
            'company_id' => $this->companyA->id,
            'name' => 'Idempotent Customer',
            'status' => 'active',
            'created_by' => $this->adminA->id,
        ]);

        $quotation = Quotation::create([
            'company_id' => $this->companyA->id,
            'customer_id' => $customer->id,
            'quotation_number' => 'QUOT-IDEMP-001',
            'status' => 'accepted',
            'subtotal' => 500,
            'discount' => 0,
            'tax' => 0,
            'total' => 500,
            'created_by' => $this->adminA->id,
        ]);

        QuotationItem::create([
            'quotation_id' => $quotation->id,
            'description' => 'Item',
            'quantity' => 1,
            'unit_price' => 500,
            'discount' => 0,
            'tax_rate' => 0,
            'line_total' => 500,
            'sort' => 1,
        ]);

        $this->actingAs($this->adminA)
            ->post(route('sales.quotations.convert', $quotation))
            ->assertRedirect();

        $this->actingAs($this->adminA)
            ->post(route('sales.quotations.convert', $quotation))
            ->assertRedirect();

        $this->assertSame(1, SalesOrder::where('quotation_id', $quotation->id)->count());
        $this->assertSame('converted', $quotation->fresh()->status);
    }

    public function test_payment_journal_is_reversed_with_a_compensating_entry(): void
    {
        CompanyContext::set($this->companyA->id);

        Account::create([
            'company_id' => $this->companyA->id,
            'code' => '1100',
            'name' => 'Cash',
            'type' => 'asset',
            'is_active' => true,
        ]);
        Account::create([
            'company_id' => $this->companyA->id,
            'code' => '1200',
            'name' => 'Accounts Receivable',
            'type' => 'asset',
            'is_active' => true,
        ]);

        $payment = Payment::create([
            'company_id' => $this->companyA->id,
            'payment_number' => 'PAY-REV-001',
            'amount' => 250,
            'status' => 'completed',
            'payment_date' => now()->toDateString(),
            'created_by' => $this->adminA->id,
        ]);

        AutoJournalService::recordPayment($payment);
        $this->assertSame(1, JournalEntry::ofCompany($this->companyA->id)
            ->where('reference_type', Payment::class)
            ->where('reference_id', $payment->id)
            ->count());

        AutoJournalService::reversePayment($payment);

        $entries = JournalEntry::ofCompany($this->companyA->id)
            ->where('reference_type', Payment::class)
            ->where('reference_id', $payment->id)
            ->with('lines')
            ->get();

        $this->assertSame(2, $entries->count());

        $debit = 0.0;
        $credit = 0.0;
        foreach ($entries as $entry) {
            foreach ($entry->lines as $line) {
                $debit += (float) $line->debit;
                $credit += (float) $line->credit;
            }
        }

        // A compensating entry does not erase history: both entries remain,
        // debits still equal credits, and the reversal has the same magnitude.
        $this->assertEqualsWithDelta(0.0, $debit - $credit, 0.00001);
        $this->assertEqualsWithDelta(250.0 * 2, $debit, 0.00001);
        $this->assertSame(
            'Reversal of Payment PAY-REV-001',
            $entries->last()->description
        );
    }

    public function test_support_ticket_assignment_rejects_user_from_another_tenant(): void
    {
        $ticket = SupportTicket::create([
            'company_id' => $this->companyA->id,
            'user_id' => $this->adminA->id,
            'ticket_number' => 'TKT-ASSIGN-9001',
            'subject' => 'Assignment guard',
            'description' => 'Assignment must stay inside the tenant.',
            'status' => 'open',
            'priority' => 'medium',
            'category' => 'bug',
        ]);

        $this->actingAs($this->adminA)
            ->post(route('admin.support.tickets.assign', $ticket), [
                'assigned_to' => $this->adminB->id,
            ])
            ->assertSessionHasErrors('assigned_to');

        $this->assertNull($ticket->fresh()->assigned_to);
    }

    public function test_help_center_hides_announcements_targeted_to_other_companies(): void
    {
        SystemAnnouncement::create([
            'title' => 'FOREIGN-ANNOUNCEMENT-MARKER-9921',
            'message' => 'Visible only to the rival company.',
            'type' => 'info',
            'target' => 'specific_companies',
            'target_companies' => [$this->companyB->id],
            'is_active' => true,
            'published_at' => now()->subDay(),
            'created_by' => $this->adminB->id,
        ]);

        SystemAnnouncement::create([
            'title' => 'LOCAL-ANNOUNCEMENT-MARKER-9922',
            'message' => 'Visible only to company A.',
            'type' => 'info',
            'target' => 'specific_companies',
            'target_companies' => [$this->companyA->id],
            'is_active' => true,
            'published_at' => now()->subDay(),
            'created_by' => $this->adminA->id,
        ]);

        $this->actingAs($this->adminA)
            ->get(route('support.index'))
            ->assertOk()
            ->assertDontSee('FOREIGN-ANNOUNCEMENT-MARKER-9921')
            ->assertSee('LOCAL-ANNOUNCEMENT-MARKER-9922');
    }

    public function test_stock_transfer_creates_balanced_in_and_out_movements(): void
    {
        $warehouseA = Warehouse::create([
            'company_id' => $this->companyA->id,
            'name' => 'Transfer Source',
            'code' => 'WHS-TS',
            'status' => 'active',
            'is_default' => true,
        ]);
        $warehouseB = Warehouse::create([
            'company_id' => $this->companyA->id,
            'name' => 'Transfer Destination',
            'code' => 'WHS-TD',
            'status' => 'active',
            'is_default' => false,
        ]);
        $product = Product::create([
            'company_id' => $this->companyA->id,
            'name' => 'Transfer Product',
            'sku' => 'SKU-TRANSFER-1',
            'status' => 'active',
        ]);

        StockMovement::create([
            'company_id' => $this->companyA->id,
            'product_id' => $product->id,
            'warehouse_id' => $warehouseA->id,
            'type' => 'in',
            'quantity' => 10,
            'created_by' => $this->adminA->id,
        ]);

        $this->actingAs($this->adminA)->post(route('inventory.stock.store'), [
            'product_id' => $product->id,
            'warehouse_id' => $warehouseA->id,
            'to_warehouse_id' => $warehouseB->id,
            'type' => 'transfer',
            'quantity' => 10,
        ])->assertRedirect(route('inventory.stock.index'));

        StockService::flush();

        $this->assertSame(1, StockMovement::ofCompany($this->companyA->id)
            ->where('product_id', $product->id)
            ->where('type', 'out')
            ->where('warehouse_id', $warehouseA->id)
            ->count());
        $this->assertSame(1, StockMovement::ofCompany($this->companyA->id)
            ->where('product_id', $product->id)
            ->where('type', 'in')
            ->where('warehouse_id', $warehouseB->id)
            ->count());

        $this->assertEqualsWithDelta(0.0, StockService::balance($product->id, $this->companyA->id, $warehouseA->id), 0.00001);
        $this->assertEqualsWithDelta(10.0, StockService::balance($product->id, $this->companyA->id, $warehouseB->id), 0.00001);
        $this->assertEqualsWithDelta(10.0, StockService::balance($product->id, $this->companyA->id), 0.00001);
    }
}
