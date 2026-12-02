<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

return new class extends Migration
{
    /**
     * Add an optional destination warehouse so a "transfer" can be recorded
     * as a balanced out/in pair instead of a row with no balance effect.
     * The column is nullable, so historical movements are left untouched.
     */
    public function up(): void
    {
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->foreignId('to_warehouse_id')
                ->nullable()
                ->after('warehouse_id')
                ->constrained('warehouses')
                ->nullOnDelete();

            $table->index(['company_id', 'to_warehouse_id']);
        });
    }

    public function down(): void
    {
        Schema::table('stock_movements', function (Blueprint $table) {
            $table->dropIndex(['company_id', 'to_warehouse_id']);
            $table->dropColumn('to_warehouse_id');
        });
    }
};
