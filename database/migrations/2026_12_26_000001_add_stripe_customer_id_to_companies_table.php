<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Tenant-scoped Stripe customer binding so self-service billing (Stripe
 * Billing Portal) works for every paying or trialing company, not only for
 * companies that completed a legacy add-on upgrade.
 *
 * Additive only: no business records are modified or removed.
 */
return new class extends Migration
{
    public function up(): void
    {
        if (! Schema::hasTable('companies')) {
            return;
        }

        Schema::table('companies', function (Blueprint $table) {
            if (! Schema::hasColumn('companies', 'stripe_customer_id')) {
                $table->string('stripe_customer_id', 128)->nullable()->after('currency_code');
                $table->index(['stripe_customer_id'], 'companies_stripe_customer_idx');
            }
        });
    }

    public function down(): void
    {
        if (! Schema::hasTable('companies') || ! Schema::hasColumn('companies', 'stripe_customer_id')) {
            return;
        }

        Schema::table('companies', function (Blueprint $table) {
            $table->dropIndex('companies_stripe_customer_idx');
            $table->dropColumn('stripe_customer_id');
        });
    }
};
