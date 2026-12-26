<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Warehouse ERP workflows (SKILL.md: venturex-warehouse-erp-architect).
 *
 * Additive only: creates new workflow tables and never touches existing
 * products, warehouses, stock movements, customer or billing records.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('warehouse_bins', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->string('zone', 32);
            $table->string('rack', 32);
            $table->string('bin', 32);
            $table->string('grade', 32)->default('UNSPECIFIED');
            $table->string('category', 64)->default('UNSPECIFIED');
            $table->string('spec', 64)->default('UNSPECIFIED');
            $table->unsignedBigInteger('capacity_units')->default(0);
            $table->string('status', 24)->default('active'); // active | quarantine | blocked
            $table->timestamps();

            $table->unique(['company_id', 'warehouse_id', 'zone', 'rack', 'bin'], 'wh_bins_location_unique');
            $table->index(['company_id', 'grade', 'category', 'spec'], 'wh_bins_segregation_idx');
        });

        Schema::create('goods_receipt_notes', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->string('grn_number', 64);
            $table->unsignedBigInteger('supplier_id')->nullable();
            $table->unsignedBigInteger('purchase_order_id')->nullable();
            $table->date('received_date');
            $table->string('vehicle_number', 32)->nullable();
            $table->json('unloading_checklist')->nullable();
            $table->string('status', 24)->default('received'); // received | accepted | partial | quarantined
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'grn_number'], 'wh_grn_number_unique');
            $table->index(['company_id', 'warehouse_id', 'received_date'], 'wh_grn_date_idx');
        });

        Schema::create('grn_inspection_items', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('grn_id');
            $table->unsignedBigInteger('product_id')->nullable();
            $table->string('item_name', 160);
            $table->string('grade', 32)->default('UNSPECIFIED');
            $table->string('category', 64)->default('UNSPECIFIED');
            $table->string('spec', 64)->default('UNSPECIFIED');
            $table->decimal('received_qty', 18, 4);
            $table->decimal('accepted_qty', 18, 4)->default(0);
            $table->decimal('quarantined_qty', 18, 4)->default(0);
            $table->decimal('unit_cost', 18, 4)->default(0);
            $table->date('receipt_date');
            $table->text('defect_notes')->nullable();
            $table->unsignedBigInteger('inspected_by')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'grn_id'], 'wh_grn_items_grn_idx');
        });

        Schema::create('fifo_cost_layers', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('product_id')->nullable();
            $table->unsignedBigInteger('grn_id')->nullable();
            $table->unsignedBigInteger('inspection_item_id')->nullable();
            $table->unsignedBigInteger('bin_id')->nullable();
            $table->string('item_name', 160);
            $table->string('grade', 32)->default('UNSPECIFIED');
            $table->string('category', 64)->default('UNSPECIFIED');
            $table->string('spec', 64)->default('UNSPECIFIED');
            $table->date('receipt_date');
            $table->date('original_receipt_date');
            $table->decimal('quantity_remaining', 18, 4)->default(0);
            $table->decimal('unit_cost', 18, 4)->default(0);
            $table->string('status', 24)->default('active'); // active | quarantine | depleted
            $table->timestamps();

            $table->index(['company_id', 'product_id', 'original_receipt_date', 'id'], 'wh_fifo_pick_order_idx');
            $table->index(['company_id', 'warehouse_id', 'bin_id'], 'wh_fifo_bin_idx');
        });

        Schema::create('fifo_pick_lists', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->string('pick_number', 64);
            $table->string('reference_type', 40)->default('sales_order');
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->string('status', 24)->default('draft'); // draft | picked | returned
            $table->decimal('fifo_cost_total', 18, 4)->default(0);
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'pick_number'], 'wh_pick_number_unique');
        });

        Schema::create('fifo_pick_list_lines', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('pick_list_id');
            $table->unsignedBigInteger('cost_layer_id');
            $table->date('original_receipt_date');
            $table->decimal('quantity', 18, 4);
            $table->decimal('unit_cost', 18, 4);
            $table->timestamps();

            $table->index(['company_id', 'pick_list_id'], 'wh_pick_lines_list_idx');
        });

        Schema::create('stock_ledger_entries', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('product_id')->nullable();
            $table->unsignedBigInteger('bin_id')->nullable();
            $table->unsignedBigInteger('cost_layer_id')->nullable();
            $table->string('movement_type', 40); // receipt | put_away | pick | return | cycle_count_adjustment
            $table->decimal('quantity_delta', 18, 4);
            $table->decimal('balance_after', 18, 4);
            $table->date('original_receipt_date')->nullable();
            $table->string('reference_type', 40)->nullable();
            $table->unsignedBigInteger('reference_id')->nullable();
            $table->unsignedBigInteger('created_by')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'product_id', 'created_at', 'id'], 'wh_ledger_timeline_idx');
        });

        Schema::create('cycle_count_reconciliations', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->unsignedBigInteger('bin_id')->nullable();
            $table->unsignedBigInteger('product_id')->nullable();
            $table->decimal('system_qty', 18, 4);
            $table->decimal('counted_qty', 18, 4);
            $table->decimal('variance', 18, 4);
            $table->string('status', 24)->default('pending'); // pending | matched | reconciled
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('reconciled_by')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'warehouse_id', 'status'], 'wh_cycle_count_idx');
        });

        Schema::create('safety_5s_checklists', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('warehouse_id');
            $table->string('checklist_type', 16); // 5S | PPE
            $table->json('items');
            $table->unsignedSmallInteger('score')->default(0);
            $table->string('status', 24)->default('completed');
            $table->text('notes')->nullable();
            $table->unsignedBigInteger('completed_by')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'warehouse_id', 'checklist_type'], 'wh_safety_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('safety_5s_checklists');
        Schema::dropIfExists('cycle_count_reconciliations');
        Schema::dropIfExists('stock_ledger_entries');
        Schema::dropIfExists('fifo_pick_list_lines');
        Schema::dropIfExists('fifo_pick_lists');
        Schema::dropIfExists('fifo_cost_layers');
        Schema::dropIfExists('grn_inspection_items');
        Schema::dropIfExists('goods_receipt_notes');
        Schema::dropIfExists('warehouse_bins');
    }
};
