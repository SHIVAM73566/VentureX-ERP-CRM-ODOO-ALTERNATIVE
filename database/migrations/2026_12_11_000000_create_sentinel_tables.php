<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    public function up(): void
    {
        Schema::create('sentinel_events', function (Blueprint $table) {
            $table->unsignedBigInteger('seq')->primary();
            $table->char('prev_hash', 64);
            $table->char('hash', 64);
            $table->string('key_version', 20);
            $table->longText('payload'); // exact signed string; not a JSON column
            $table->string('type', 40)->index();
            $table->unsignedTinyInteger('score')->index();
            $table->string('tenant_id', 64)->nullable()->index();
            $table->timestamp('created_at')->index();
        });

        Schema::create('sentinel_chain_head', function (Blueprint $table) {
            $table->unsignedTinyInteger('id')->primary();
            $table->unsignedBigInteger('seq');
            $table->char('hash', 64);
        });

        DB::table('sentinel_chain_head')->insert([
            'id' => 1,
            'seq' => 0,
            'hash' => str_repeat('0', 64),
        ]);
    }

    // Rollback destroys evidence: export the table first.
    public function down(): void
    {
        Schema::dropIfExists('sentinel_events');
        Schema::dropIfExists('sentinel_chain_head');
    }
};
