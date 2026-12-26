<?php

namespace Tests\Feature;

use App\Http\Middleware\EnsureTwoFactor;
use App\Models\Billing\Referral;
use App\Models\Billing\TrialCreditRebate;
use App\Models\Billing\TrialCycle;
use App\Models\Billing\VendorPortalInvite;
use App\Models\BillingEvent;
use App\Models\Company;
use App\Models\Customer;
use App\Models\User;
use App\Models\Warehouse\FifoCostLayer;
use App\Models\Warehouse\GoodsReceiptNote;
use App\Models\Warehouse\StockLedgerEntry;
use App\Models\Warehouse\WarehouseBin;
use App\Models\Workspace\ActivityFeedItem;
use App\Models\Workspace\CopilotDocument;
use App\Models\Workspace\SpaDefinition;
use App\Models\Workspace\SpaEntity;
use App\Models\Workspace\WorkspaceRobot;
use App\Models\Workspace\WorkspaceTask;
use App\Services\Billing\TrialEntitlementService;
use App\Services\CompanyContext;
use App\Services\Warehouse\FifoWarehouseService;
use App\Services\Workspace\WorkspaceSuiteService;
use Illuminate\Validation\ValidationException;
use Tests\TestCase;

class VenturexPhases234Test extends TestCase
{
    private Company $company;

    private User $user;

    protected function setUp(): void
    {
        parent::setUp();
        $this->withoutMiddleware(EnsureTwoFactor::class);
        $this->company = Company::create(['name' => 'VentureX Test A', 'email' => 'a@example.test', 'is_active' => true]);
        $this->user = User::create([
            'name' => 'Owner A',
            'email' => 'owner-a@example.test',
            'password' => 'password',
            'company_id' => $this->company->id,
            'is_active' => true,
        ]);
        CompanyContext::set($this->company->id);
        $this->actingAs($this->user);
    }

    private function warehouse(): FifoWarehouseService
    {
        return app(FifoWarehouseService::class);
    }

    private function workspace(): WorkspaceSuiteService
    {
        return app(WorkspaceSuiteService::class);
    }

    private function billing(): TrialEntitlementService
    {
        return app(TrialEntitlementService::class);
    }

    public function test_phase4_grn_qc_fifo_pick_return_cycle_count_and_5s_ppe(): void
    {
        $service = $this->warehouse();
        $bin = $service->createBin([
            'warehouse_id' => 1, 'zone' => 'A', 'rack' => '01', 'bin' => '01',
            'grade' => 'A', 'category' => 'Billet', 'spec' => '12m', 'capacity_units' => 100,
        ]);
        $this->assertSame('A > 01 > 01', $bin->label());

        $checklist = ['ppe' => true, 'vehicle_check' => true, 'seal_check' => true, 'count_confirmed' => true];
        $grn1 = $service->receiveGrn([
            'warehouse_id' => 1, 'grn_number' => 'GRN-001', 'received_date' => '2026-12-01',
            'unloading_checklist' => $checklist,
        ], [
            ['item_name' => 'Steel Billet', 'product_id' => 10, 'received_qty' => 22, 'unit_cost' => 400,
                'grade' => 'A', 'category' => 'Billet', 'spec' => '12m'],
        ]);
        $grn2 = $service->receiveGrn([
            'warehouse_id' => 1, 'grn_number' => 'GRN-002', 'received_date' => '2026-12-25',
            'unloading_checklist' => $checklist,
        ], [
            ['item_name' => 'Steel Billet', 'product_id' => 10, 'received_qty' => 10, 'unit_cost' => 412,
                'grade' => 'A', 'category' => 'Billet', 'spec' => '12m'],
        ]);

        // QC with quarantine routing: 20 + 2 = 22, and 10 + 0 = 10.
        $i1 = $grn1->inspectionItems->first()->id;
        $i2 = $grn2->inspectionItems->first()->id;
        $r1 = $service->inspectGrn($grn1, [$i1 => ['accepted_qty' => 20, 'quarantined_qty' => 2, 'defect_notes' => 'rain rust']]);
        $service->inspectGrn($grn2, [$i2 => ['accepted_qty' => 10, 'quarantined_qty' => 0]]);
        $this->assertSame('partial', $r1['grn']->status);
        $this->assertCount(2, $r1['layers']);

        $acceptedOld = FifoCostLayer::ofCompany()->where('grn_id', $grn1->id)->where('status', 'active')->firstOrFail();
        $service->putAway($acceptedOld, $bin);

        // Pick 30 -> 20 from oldest ($400) + 10 from newer ($412) = $12,120.
        $pick = $service->createPickList([
            'warehouse_id' => 1, 'product_id' => 10, 'quantity' => 30, 'pick_number' => 'PICK-001',
        ]);
        $this->assertSame('12120.0000', (string) $pick->fifo_cost_total);
        $this->assertSame(2, $pick->lines()->count());
        $this->assertSame('2026-12-01', $pick->lines()->orderBy('original_receipt_date')->first()->original_receipt_date->toDateString());

        // Return 5 -> restores original receipt date and cost layer, never deletes history.
        $ledgerBefore = StockLedgerEntry::ofCompany()->count();
        $returned = $service->recordReturn($pick, 5);
        $this->assertSame('2026-12-01', $returned->original_receipt_date->toDateString());
        $this->assertSame('5.0000', (string) $returned->quantity_remaining);
        $this->assertGreaterThan($ledgerBefore, StockLedgerEntry::ofCompany()->count());

        // Cycle count reconciliation with negative variance and append-only ledger.
        $reconciliation = $service->reconcileCycleCount([
            'warehouse_id' => 1, 'product_id' => 10, 'bin_id' => $bin->id,
            'system_qty' => 5, 'counted_qty' => 4, 'notes' => 'short count',
        ]);
        $this->assertSame('-1.0000', (string) $reconciliation->variance);
        $this->assertSame('reconciled', $reconciliation->status);

        // 5S/PPE scoring.
        $check = $service->recordSafetyChecklist([
            'warehouse_id' => 1, 'checklist_type' => 'PPE',
            'items' => [['label' => 'Helmet', 'passed' => true], ['label' => 'Boots', 'passed' => false]],
        ]);
        $this->assertSame(5, $check->score);
        $this->assertSame('review_required', $check->status);
    }

    public function test_phase4_validation_and_tenant_isolation(): void
    {
        $service = $this->warehouse();
        $checklist = ['ppe' => true, 'vehicle_check' => true, 'seal_check' => true, 'count_confirmed' => true];
        $grn = $service->receiveGrn([
            'warehouse_id' => 1, 'grn_number' => 'GRN-ISO', 'received_date' => '2026-12-01',
            'unloading_checklist' => $checklist,
        ], [['item_name' => 'Billet', 'received_qty' => 5, 'unit_cost' => 100]]);

        $this->expectException(ValidationException::class);
        $service->inspectGrn($grn, [$grn->inspectionItems->first()->id => [
            'accepted_qty' => 4, 'quarantined_qty' => 2, 'defect_notes' => 'bad math',
        ]]);
    }

    public function test_phase4_cross_tenant_grn_and_bin_are_blocked(): void
    {
        $other = Company::create(['name' => 'VentureX Test B', 'email' => 'b@example.test', 'is_active' => true]);
        $service = $this->warehouse();
        $checklist = ['ppe' => true, 'vehicle_check' => true, 'seal_check' => true, 'count_confirmed' => true];
        $grn = $service->receiveGrn([
            'warehouse_id' => 1, 'grn_number' => 'GRN-TENANT-A', 'received_date' => '2026-12-01',
            'unloading_checklist' => $checklist,
        ], [['item_name' => 'Billet', 'received_qty' => 5, 'unit_cost' => 100]]);

        CompanyContext::set($other->id);
        $this->assertSame(0, GoodsReceiptNote::ofCompany()->count());
        $this->assertSame(0, StockLedgerEntry::ofCompany()->count());

        $this->expectException(ValidationException::class);
        $service->inspectGrn($grn, [$grn->inspectionItems->first()->id => ['accepted_qty' => 5, 'quarantined_qty' => 0]]);
    }

    public function test_phase3_micro_trial_30_day_cap_rebate_and_non_destructive_upscale(): void
    {
        $billing = $this->billing();
        $sub = $billing->activateActivationPass(['payment_reference' => 'pay_1']);
        $this->assertSame('trial_0a', $sub->plan_key);
        $this->assertSame(5, $billing->cumulativeTrialDays());
        $this->assertSame('1.00', (string) TrialCreditRebate::ofCompany()->first()->credited_usd);
        $this->assertTrue($billing->isFeatureLocked('multi_warehouse_erp'));

        $billing->extendTrialPass(['payment_reference' => 'pay_199_1']); // 12
        $billing->extendTrialPass(['payment_reference' => 'pay_199_2']); // 19
        $billing->extendTrialPass(['payment_reference' => 'pay_199_3']); // 26
        $last = $billing->extendTrialPass(['payment_reference' => 'pay_199_4']); // 30 (capped 4 days)
        $this->assertSame(4, $last->days_granted);
        $this->assertSame(30, $billing->cumulativeTrialDays());
        $this->assertTrue($billing->shouldPromptUpscale());
        $this->assertSame('8.96', (string) TrialCreditRebate::ofCompany()->first()->credited_usd);

        // Customer data exists before Day 30; it must survive cap + downgrade + upscale.
        $customer = Customer::create([
            'company_id' => $this->company->id, 'name' => 'Important Buyer', 'status' => 'active',
        ]);

        try {
            $billing->extendTrialPass(['payment_reference' => 'pay_199_5']);
            $this->fail('30-day cap must reject further trial extension.');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('30-day trial cap', implode(' ', $e->errors()['trial']));
        }

        $paid = $billing->activatePaidPlan('growth', ['billing_provider' => 'stripe', 'provider_subscription_id' => 'sub_growth']);
        $this->assertSame('growth', $paid->plan_key);
        $this->assertSame('applied', TrialCreditRebate::ofCompany()->first()->status);
        $this->assertSame('8.96', (string) TrialCreditRebate::ofCompany()->first()->applied_usd);
        $this->assertFalse($billing->isFeatureLocked('multi_warehouse_erp'));
        $this->assertFalse($billing->isFeatureLocked('gantt'));
        $this->assertTrue($billing->isFeatureLocked('unlimited_robots'));
        $this->assertSame(1, Customer::ofCompany()->where('name', 'Important Buyer')->count());
        $this->assertSame(5, TrialCycle::ofCompany()->count());
    }

    public function test_phase3_referrals_templates_vendor_invites_and_razorpay_webhook(): void
    {
        $billing = $this->billing();
        $ref = $billing->recordReferral(['referred_email' => 'friend@example.test']);
        $this->assertTrue(Referral::ofCompany()->where('referral_code', $ref->referral_code)->exists());

        $tpl = $billing->createTemplateListing([
            'slug' => 'steel-trading', 'title' => 'Steel Trading Template', 'referral_code' => $ref->referral_code,
        ]);
        $this->assertSame('steel-trading', $tpl->slug);

        $invite = $billing->issueVendorPortalInvite([
            'vendor_email' => 'Vendor@Example.Test', 'document_type' => 'invoice', 'document_id' => 7,
        ]);
        $this->assertSame(64, strlen($invite->token_hash));
        $this->assertSame(0, VendorPortalInvite::ofCompany()->where('token_hash', 'like', '%@%')->count());

        // Invalid webhook signature rejected.
        config(['app.key' => 'base64:'.base64_encode(random_bytes(32))]);
        $bad = $this->post('/billing/razorpay/webhook', ['event' => 'payment.captured'], [
            'X-Razorpay-Signature' => 'invalid',
            'X-Razorpay-Timestamp' => (string) time(),
        ]);
        $bad->assertStatus(400);

        // Valid signed webhook is idempotent via billing_events.
        $secret = 'local_test_only_webhook_secret';
        config(['plans.webhooks.razorpay_secret' => $secret]);
        $payload = json_encode([
            'event' => 'payment.captured',
            'event_id' => 'evt_test_123',
            'payload' => ['payment' => ['entity' => ['notes' => ['company_id' => $this->company->id, 'plan_key' => 'trial_0a']]]],
        ]);
        $ts = (string) time();
        $sig = hash_hmac('sha256', $ts.'|'.$payload, $secret);
        $headers = ['HTTP_X_RAZORPAY_SIGNATURE' => $sig, 'HTTP_X_RAZORPAY_TIMESTAMP' => $ts];

        $resp = $this->call('POST', '/billing/razorpay/webhook', [], [], [], $headers, $payload);
        $this->assertSame(200, $resp->getStatusCode(), $resp->getContent());
        $this->call('POST', '/billing/razorpay/webhook', [], [], [], $headers, $payload)->assertStatus(200);
        $this->assertSame(5, TrialCycle::ofCompany()->sum('days_granted'));
        $this->assertSame(1, BillingEvent::where('event_id', 'rzp_evt_test_123')->count());
    }

    public function test_phase2_omnichannel_robots_spa_tasks_collaboration_hr_and_copilot(): void
    {
        $ws = $this->workspace();
        $customer = Customer::create([
            'company_id' => $this->company->id, 'name' => 'Acme Traders',
            'email' => 'buyer@acme.test', 'status' => 'active',
        ]);

        // 1. Omnichannel + duplicate detection + non-destructive merge.
        $ingest = $ws->ingestMessage([
            'channel' => 'whatsapp', 'body' => 'Need 50 billets', 'contact_email' => 'buyer@acme.test',
        ]);
        $this->assertSame($customer->id, $ingest['duplicate_suggestions'][0]['id']);
        $merge = $ws->mergeDuplicate([
            'source_type' => 'lead', 'source_id' => 99, 'target_type' => 'customer',
            'target_id' => $customer->id, 'reason' => 'same email',
        ]);
        $this->assertSame(1, Customer::ofCompany()->count());

        // 2. IFTTT robots.
        $robot = $ws->createRobot([
            'name' => 'Qualified deal follow-up',
            'trigger_event' => 'deal_stage_changed',
            'trigger_stage' => 'qualified',
            'actions' => ['whatsapp_template', 'follow_up_task', 'auto_quote_draft', 'manager_approval'],
        ]);
        $runs = $ws->fireEvent('deal_stage_changed', 'qualified', ['type' => 'deal', 'id' => 12, 'label' => 'Acme 50t']);
        $this->assertCount(1, $runs);
        $this->assertCount(4, $runs[0]->actions_taken);
        $this->assertSame(1, WorkspaceTask::ofCompany()->count());

        // 3. SPA presets + entity advancement.
        $defs = $ws->seedDefaultSpaDefinitions();
        $this->assertCount(3, $defs);
        $this->assertSame(['vendor_onboarding', 'warranty_claims', 'customs_clearance'], array_column($defs, 'key'));
        $entity = $ws->createSpaEntity(['definition_id' => $defs[0]->id, 'title' => 'New steel vendor']);
        $this->assertSame('Application', $entity->stage);
        $this->assertSame('Approved', $ws->advanceSpaEntity($entity, 'Approved')->stage);
        $this->assertSame(3, SpaDefinition::ofCompany()->count());
        $this->assertSame(1, SpaEntity::ofCompany()->count());

        // 4. 5 synchronized task views with dependencies.
        $parent = WorkspaceTask::ofCompany()->first();
        $child = $ws->createTask([
            'title' => 'Prepare quote', 'start_date' => '2026-12-28',
            'depends_on_task_id' => $parent->id, 'assignee_id' => $this->user->id,
            'estimate_minutes' => 45, 'linked_type' => 'deal', 'linked_id' => 12,
        ]);
        $this->assertSame($parent->id, $child->depends_on_task_id);
        foreach (['list', 'kanban', 'gantt', 'scrum', 'workload'] as $view) {
            $this->assertSame($view, $ws->tasksForView($view)['view']);
        }
        $workload = collect($ws->tasksForView('workload')['by_assignee'])
            ->firstWhere('assignee_id', $this->user->id);
        $this->assertSame(45, $workload['minutes']);

        // 5. Activity Feed, polls, chat, calendar, versioned Drive.
        $poll = $ws->postFeed(['type' => 'poll', 'title' => 'Shift timing', 'options' => ['Morning', 'Evening']]);
        $this->assertSame(1, $ws->votePoll($poll, 'Morning')->votes['Morning']);
        $room = $ws->createChatRoom(['kind' => 'direct', 'participant_ids' => [1, 2]]);
        $this->assertTrue($room->webrtc_enabled);
        $this->assertSame('Hello team', $ws->postChatMessage($room, 'Hello team')->body);
        $event = $ws->scheduleCalendarEvent([
            'title' => 'QC review', 'starts_at' => '2026-12-26 10:00:00', 'ends_at' => '2026-12-26 11:00:00',
            'webrtc_room' => true,
        ]);
        $this->assertTrue($event->webrtc_room);
        $v1 = $ws->uploadDriveFile(['name' => 'QC-Manual.pdf', 'content' => 'revision one']);
        $v2 = $ws->uploadDriveFile(['name' => 'QC-Manual.pdf', 'content' => 'revision two']);
        $this->assertSame(1, $v1->version);
        $this->assertSame(2, $v2->version);
        $this->assertSame($v1->id, $v2->parent_file_id);

        // 6. HR clock-in/out, time logs, reports, expense approvals, org chart.
        $shift = $ws->clockIn(['employee_id' => 5, 'clock_in' => '2026-12-26 09:00:00']);
        $closed = $ws->clockOut($shift, ['clock_out' => '2026-12-26 17:30:00']);
        $this->assertSame(510, $closed->minutes);
        $ws->logTaskTime(['task_id' => $child->id, 'employee_id' => 5, 'minutes' => 30, 'log_date' => '2026-12-26']);
        $this->assertSame(540, $ws->timeReport('daily', '2026-12-26')['total_minutes']);
        $claim = $ws->submitExpenseClaim(['employee_id' => 5, 'amount_usd' => 42.50, 'description' => 'Forklift repair']);
        $this->assertSame('approved', $ws->approveExpenseClaim($claim, 'approved')->status);
        $this->assertIsArray($ws->orgChart());

        // 7. AI CoPilot deterministic offline drafts.
        $summary = $ws->summarizeTranscript('Customer confirmed price. We will send the quote today. I will follow up on Friday.');
        $this->assertStringContainsString('Action items:', $summary->output_text);
        $autofill = $ws->autoFillCrm('Email buyer@acme.test, phone +91 98765 43210, budget USD 12,500');
        $this->assertStringContainsString('buyer@acme.test', $autofill->output_text);
        $proposal = $ws->draftProposal(['customer_name' => 'Acme', 'amount_usd' => 12500]);
        $this->assertStringContainsString('12,500.00', $proposal->output_text);
        $newRobot = $ws->draftWorkflowRule('When deal reaches qualified, send WhatsApp template and create a follow-up task');
        $this->assertSame('deal_stage_changed', $newRobot->trigger_event);
        $this->assertCount(2, $newRobot->actions);
        $this->assertSame(1, CopilotDocument::ofCompany()->where('kind', 'workflow_draft')->count());
        $this->assertSame(2, WorkspaceRobot::ofCompany()->count());
        $this->assertSame(1, ActivityFeedItem::ofCompany()->where('type', 'poll')->count());
    }

    public function test_phase234_http_routes_render_and_new_records_are_tenant_scoped(): void
    {
        $this->get('/workspace')->assertOk();
        $this->get('/warehouse')->assertOk();
        $this->get('/billing/growth')->assertOk();

        $other = Company::create(['name' => 'VentureX Test C', 'email' => 'c@example.test', 'is_active' => true]);
        $this->workspace()->postFeed(['type' => 'announcement', 'title' => 'Company A only']);
        CompanyContext::set($other->id);
        $this->assertSame(0, ActivityFeedItem::ofCompany()->count());
        $this->assertSame(0, FifoCostLayer::ofCompany()->count());
        $this->assertSame(0, WarehouseBin::ofCompany()->count());
        $this->assertSame(0, TrialCycle::ofCompany()->count());
    }
}
