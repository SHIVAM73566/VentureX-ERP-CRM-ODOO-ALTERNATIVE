<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Micro-trial ($1 -> $1.99, 30 cumulative day DB cap), flat-rate plans
 * ($39/$89/$179), trial-credit rebates and PLG growth surfaces.
 *
 * Additive only. Trial expiration and downgrades never delete tenant records.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('subscriptions', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('plan_key', 32); // trial_0a | trial_0b | starter | growth | scale
            $table->string('status', 24)->default('active'); // active | past_due | cancelled | expired
            $table->string('billing_provider', 24)->nullable(); // stripe | razorpay | manual
            $table->string('provider_subscription_id', 128)->nullable();
            $table->decimal('price_usd', 10, 2)->default(0);
            $table->dateTime('starts_at');
            $table->dateTime('ends_at')->nullable();
            $table->boolean('auto_renew')->default(false);
            $table->timestamps();

            $table->index(['company_id', 'status', 'ends_at'], 'vx_subscriptions_company_status_idx');
        });

        Schema::create('trial_cycles', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('tier', 16); // trial_0a | trial_0b
            $table->unsignedSmallInteger('days_granted');
            $table->decimal('amount_paid_usd', 10, 2)->default(0);
            $table->dateTime('starts_at');
            $table->dateTime('ends_at');
            $table->string('payment_reference', 128)->nullable();
            $table->timestamps();

            $table->index(['company_id', 'starts_at', 'id'], 'vx_trial_cycles_company_idx');
        });

        Schema::create('feature_entitlements', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('feature_key', 64);
            $table->boolean('enabled')->default(false);
            $table->unsignedBigInteger('limit_value')->nullable();
            $table->string('source', 32)->default('plan'); // plan | appsumo | addon | manual
            $table->dateTime('expires_at')->nullable();
            $table->timestamps();

            $table->unique(['company_id', 'feature_key', 'source'], 'vx_entitlements_unique');
        });

        Schema::create('trial_credit_rebates', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->decimal('credited_usd', 10, 2)->default(0);
            $table->decimal('applied_usd', 10, 2)->default(0);
            $table->string('first_paid_plan', 32)->nullable();
            $table->string('status', 24)->default('available'); // available | applied
            $table->dateTime('applied_at')->nullable();
            $table->timestamps();

            $table->index(['company_id', 'status'], 'vx_rebates_company_status_idx');
        });

        Schema::create('referrals', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->unsignedBigInteger('referrer_user_id')->nullable();
            $table->string('referral_code', 32);
            $table->string('referred_email', 190)->nullable();
            $table->unsignedBigInteger('referred_company_id')->nullable();
            $table->string('status', 24)->default('pending'); // pending | signed_up | rewarded
            $table->decimal('reward_usd', 10, 2)->default(0);
            $table->timestamps();

            $table->unique('referral_code', 'vx_referrals_code_unique');
            $table->index(['company_id', 'status'], 'vx_referrals_company_status_idx');
        });

        Schema::create('template_listings', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('slug', 96);
            $table->string('title', 160);
            $table->string('category', 64);
            $table->text('description')->nullable();
            $table->string('referral_code', 32)->nullable();
            $table->decimal('price_usd', 10, 2)->default(0);
            $table->string('status', 24)->default('active');
            $table->timestamps();

            $table->unique(['company_id', 'slug'], 'vx_templates_company_slug_unique');
        });

        Schema::create('vendor_portal_invites', function (Blueprint $table) {
            $table->id();
            $table->unsignedBigInteger('company_id');
            $table->string('vendor_email', 190);
            $table->string('document_type', 32); // purchase_order | invoice
            $table->unsignedBigInteger('document_id')->nullable();
            $table->string('token_hash', 64);
            $table->string('status', 24)->default('invited');
            $table->timestamps();

            $table->index(['company_id', 'status'], 'vx_vendor_invites_company_idx');
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('vendor_portal_invites');
        Schema::dropIfExists('template_listings');
        Schema::dropIfExists('referrals');
        Schema::dropIfExists('trial_credit_rebates');
        Schema::dropIfExists('feature_entitlements');
        Schema::dropIfExists('trial_cycles');
        Schema::dropIfExists('subscriptions');
    }
};
