<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Enterprise analytics/training dataset tables.
 *
 * These tables are deliberately separate from the tenant ERP tables
 * (`customers`, `suppliers`, `products`, ...). The enterprise dataset is
 * imported with `venturex:import-enterprise-data` for analytics, AI training
 * and scale testing; it never overwrites live tenant records.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('enterprise_customers', function (Blueprint $table) {
            $table->id();
            $table->string('customer_id', 32)->unique();
            $table->string('company_name', 255);
            $table->string('contact_person', 160);
            $table->string('job_title', 120)->nullable();
            $table->string('work_email', 190)->nullable();
            $table->string('phone_number', 40)->nullable();
            $table->string('country', 80);
            $table->string('city', 80);
            $table->string('industry', 80);
            $table->string('customer_tier', 32);
            $table->decimal('annual_revenue_usd', 18, 2)->default(0);
            $table->decimal('lifetime_value_usd', 18, 2)->default(0);
            $table->string('account_manager_id', 32)->nullable();
            $table->date('last_contact_date')->nullable();
            $table->text('crm_notes')->nullable();
            $table->string('status', 32);
            $table->timestamps();

            $table->index(['customer_tier', 'country', 'status'], 'ent_customers_tier_country_status');
            $table->index(['account_manager_id', 'last_contact_date'], 'ent_customers_manager_contact');
            $table->index(['country', 'industry'], 'ent_customers_country_industry');
        });

        Schema::create('enterprise_suppliers', function (Blueprint $table) {
            $table->id();
            $table->string('supplier_id', 32)->unique();
            $table->string('factory_or_supplier_name', 255);
            $table->string('country', 80);
            $table->string('city', 80);
            $table->string('sourcing_category', 80);
            $table->string('incoterms', 16);
            $table->unsignedSmallInteger('avg_lead_time_days');
            $table->unsignedInteger('moq');
            $table->string('unit_price_range_usd', 40);
            $table->decimal('quality_audit_score', 3, 2);
            $table->string('certifications', 120)->nullable();
            $table->string('payment_terms', 80)->nullable();
            $table->text('sourcing_agent_notes')->nullable();
            $table->timestamps();

            $table->index(['country', 'sourcing_category', 'quality_audit_score'], 'ent_suppliers_country_category_qa');
            $table->index(['sourcing_category', 'avg_lead_time_days'], 'ent_suppliers_category_lead');
        });

        Schema::create('enterprise_products', function (Blueprint $table) {
            $table->id();
            $table->string('sku_id', 32)->unique();
            $table->string('product_name', 255);
            $table->string('category', 80);
            $table->string('primary_supplier_id', 32);
            $table->string('country_of_origin', 8);
            $table->string('hs_code', 16);
            $table->decimal('landed_unit_cost_usd', 16, 2);
            $table->decimal('wholesale_price_usd', 16, 2);
            $table->unsignedInteger('stock_on_hand')->default(0);
            $table->unsignedInteger('reorder_threshold')->default(0);
            $table->string('warehouse_location', 80)->nullable();
            $table->timestamps();

            $table->index(['primary_supplier_id', 'category'], 'ent_products_supplier_category');
            $table->index(['category', 'wholesale_price_usd'], 'ent_products_category_price');
        });

        Schema::create('enterprise_purchase_orders', function (Blueprint $table) {
            $table->id();
            $table->string('po_id', 32)->unique();
            $table->string('supplier_id', 32);
            $table->string('sku_id', 32);
            $table->date('order_date');
            $table->date('eta_date')->nullable();
            $table->string('freight_mode', 40);
            $table->string('port_of_loading', 40);
            $table->string('customs_clearance_status', 32);
            $table->decimal('total_po_amount_usd', 18, 2);
            $table->timestamps();

            $table->index(['supplier_id', 'order_date'], 'ent_pos_supplier_order');
            $table->index(['sku_id', 'order_date'], 'ent_pos_sku_order');
            $table->index(['customs_clearance_status', 'eta_date'], 'ent_pos_customs_eta');
        });

        Schema::create('enterprise_employees', function (Blueprint $table) {
            $table->id();
            $table->string('employee_id', 32)->unique();
            $table->string('full_name', 160);
            $table->string('work_email', 190)->nullable();
            $table->string('department', 80);
            $table->string('designation', 120);
            $table->string('reporting_manager_id', 32)->nullable();
            $table->date('hire_date')->nullable();
            $table->decimal('annual_salary_usd', 16, 2);
            $table->decimal('kpi_rating', 2, 1);
            $table->decimal('attendance_pct', 5, 1);
            $table->string('employment_status', 32);
            $table->string('office_branch', 80);
            $table->string('country', 80);
            $table->timestamps();

            $table->index(['department', 'employment_status'], 'ent_employees_dept_status');
            $table->index(['reporting_manager_id'], 'ent_employees_manager');
            $table->index(['office_branch', 'department'], 'ent_employees_branch_dept');
        });

        Schema::create('enterprise_sales_pipeline', function (Blueprint $table) {
            $table->id();
            $table->string('deal_id', 32)->unique();
            $table->string('customer_id', 32);
            $table->string('opportunity_name', 255);
            $table->string('pipeline_stage', 32);
            $table->decimal('deal_value_usd', 18, 2);
            $table->unsignedTinyInteger('win_probability_pct');
            $table->date('expected_close_date')->nullable();
            $table->string('sales_rep_id', 32);
            $table->text('next_action_note')->nullable();
            $table->timestamps();

            $table->index(['pipeline_stage', 'expected_close_date'], 'ent_pipeline_stage_close');
            $table->index(['customer_id', 'pipeline_stage'], 'ent_pipeline_customer_stage');
            $table->index(['sales_rep_id', 'expected_close_date'], 'ent_pipeline_rep_close');
        });

        Schema::create('enterprise_daily_sales', function (Blueprint $table) {
            $table->id();
            $table->string('invoice_id', 32)->unique();
            $table->date('sale_date');
            $table->string('customer_id', 32);
            $table->string('sku_id', 32);
            $table->unsignedInteger('units_sold');
            $table->decimal('unit_price_usd', 16, 2);
            $table->decimal('discount_pct', 5, 2);
            $table->decimal('tax_usd', 16, 2);
            $table->decimal('net_revenue_usd', 18, 2);
            $table->string('payment_method', 32);
            $table->string('payment_status', 32);
            $table->timestamps();

            $table->index(['sale_date', 'payment_status'], 'ent_sales_date_status');
            $table->index(['customer_id', 'sale_date'], 'ent_sales_customer_date');
            $table->index(['sku_id', 'sale_date'], 'ent_sales_sku_date');
        });

        Schema::create('enterprise_general_ledger', function (Blueprint $table) {
            $table->id();
            $table->string('journal_id', 32)->unique();
            $table->string('entry_group_id', 32);
            $table->date('posting_date');
            $table->string('account_code', 8);
            $table->string('account_name', 120);
            $table->decimal('debit_usd', 18, 2)->default(0);
            $table->decimal('credit_usd', 18, 2)->default(0);
            $table->string('reference_id', 32);
            $table->string('currency', 8)->default('USD');
            $table->string('approved_by', 32);
            $table->text('voucher_memo')->nullable();
            $table->timestamps();

            $table->index(['posting_date', 'account_code'], 'ent_gl_date_account');
            $table->index(['entry_group_id'], 'ent_gl_entry_group');
            $table->index(['reference_id'], 'ent_gl_reference');
        });

        Schema::create('enterprise_ap_ar_aging', function (Blueprint $table) {
            $table->id();
            $table->string('aging_bucket_days', 16)->unique();
            $table->unsignedInteger('invoice_count');
            $table->decimal('outstanding_usd', 18, 2);
            $table->decimal('share_pct', 5, 2);
            $table->timestamps();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('enterprise_ap_ar_aging');
        Schema::dropIfExists('enterprise_general_ledger');
        Schema::dropIfExists('enterprise_daily_sales');
        Schema::dropIfExists('enterprise_sales_pipeline');
        Schema::dropIfExists('enterprise_employees');
        Schema::dropIfExists('enterprise_purchase_orders');
        Schema::dropIfExists('enterprise_products');
        Schema::dropIfExists('enterprise_suppliers');
        Schema::dropIfExists('enterprise_customers');
    }
};
