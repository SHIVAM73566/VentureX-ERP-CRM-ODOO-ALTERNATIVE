<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Governance tables: incidents, approval-gated proposals, RAG feedback and
 * AI quality/cost/latency evaluations.
 *
 * Nothing here is auto-applied. A proposal must be approved by an authorised
 * operator before the self-improvement pipeline may act on it.
 */
return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sentinel_incidents', function (Blueprint $table) {
            $table->id();
            $table->string('incident_ref', 40)->unique();
            $table->string('severity', 20)->index();
            $table->string('status', 20)->default('open')->index();
            $table->string('title', 200);
            $table->text('summary')->nullable();
            $table->string('tenant_id', 64)->nullable()->index();
            $table->unsignedBigInteger('event_seq')->nullable();
            $table->timestamp('detected_at')->index();
            $table->timestamp('contained_at')->nullable();
            $table->timestamp('resolved_at')->nullable();
            $table->json('metadata')->nullable();
            $table->timestamps();

            $table->index(['status', 'severity'], 'sentinel_incidents_status_severity');
        });

        Schema::create('sentinel_proposals', function (Blueprint $table) {
            $table->id();
            $table->string('proposal_ref', 40)->unique();
            $table->string('kind', 40)->index();
            $table->string('status', 20)->default('pending')->index();
            $table->string('title', 200);
            $table->text('rationale')->nullable();
            $table->json('payload');
            $table->unsignedTinyInteger('risk_score')->default(0);
            $table->string('requested_by', 120)->nullable();
            $table->string('decided_by', 120)->nullable();
            $table->timestamp('decided_at')->nullable();
            $table->timestamp('applied_at')->nullable();
            $table->string('tenant_id', 64)->nullable()->index();
            $table->timestamps();

            $table->index(['status', 'kind'], 'sentinel_proposals_status_kind');
        });

        Schema::create('sentinel_rag_feedback', function (Blueprint $table) {
            $table->id();
            $table->string('pipeline_key', 80)->index();
            $table->string('query_hash', 64)->index();
            $table->tinyInteger('rating');
            $table->text('comment')->nullable();
            $table->string('tenant_id', 64)->nullable()->index();
            $table->unsignedBigInteger('user_id')->nullable();
            $table->timestamp('created_at')->index();
        });

        Schema::create('sentinel_ai_evaluations', function (Blueprint $table) {
            $table->id();
            $table->string('request_id', 64)->nullable();
            $table->string('task', 80)->index();
            $table->string('provider', 40);
            $table->string('model', 120)->nullable();
            $table->decimal('quality_score', 5, 2)->default(0);
            $table->unsignedInteger('latency_ms')->default(0);
            $table->decimal('cost_usd', 12, 6)->default(0);
            $table->boolean('blocked')->default(false);
            $table->string('tenant_id', 64)->nullable()->index();
            $table->timestamp('created_at')->index();
        });
    }

    public function down(): void
    {
        Schema::dropIfExists('sentinel_ai_evaluations');
        Schema::dropIfExists('sentinel_rag_feedback');
        Schema::dropIfExists('sentinel_proposals');
        Schema::dropIfExists('sentinel_incidents');
    }
};
