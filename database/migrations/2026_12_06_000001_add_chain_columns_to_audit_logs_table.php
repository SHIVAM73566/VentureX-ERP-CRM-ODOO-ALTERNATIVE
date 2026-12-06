<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            // Tamper-evident SHA-256/HMAC-SHA512 hash chain produced by the
            // Rust security engine (layer 2). Historical rows stay null until
            // they are re-sealed; verification only walks sealed entries.
            $table->string('chain_hash', 64)->nullable()->after('user_agent');
            $table->string('chain_mac', 128)->nullable()->after('chain_hash');
            $table->string('chain_prev_hash', 64)->nullable()->after('chain_mac');

            $table->index(['chain_hash']);
        });
    }

    public function down(): void
    {
        Schema::table('audit_logs', function (Blueprint $table) {
            $table->dropIndex(['chain_hash']);
            $table->dropColumn(['chain_hash', 'chain_mac', 'chain_prev_hash']);
        });
    }
};
