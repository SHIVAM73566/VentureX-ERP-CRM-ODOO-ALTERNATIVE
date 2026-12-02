<?php

use Illuminate\Database\Migrations\Migration;
use Illuminate\Database\Schema\Blueprint;
use Illuminate\Support\Facades\Schema;

/**
 * Employee table indexes for enterprise-scale, tenant-scoped lookups.
 *
 * The base HR migration indexes (company_id, status), (company_id,
 * department_id) and (company_id, last_name, first_name), but leaves direct
 * email, branch, user and manager lookups unindexed. At 100k-500k employees
 * those paths degrade to per-tenant scans, so add the missing composites.
 *
 * Every addition is guarded so the migration is safe on SQLite, MySQL and
 * PostgreSQL, and safe to re-run.
 */
return new class extends Migration
{
    /** @var array<int, array{table: string, name: string, columns: array<int, string>}> */
    private array $indexes = [
        ['table' => 'employees', 'name' => 'idx_scale_employees_company_email', 'columns' => ['company_id', 'email']],
        ['table' => 'employees', 'name' => 'idx_scale_employees_company_branch', 'columns' => ['company_id', 'branch_id']],
        ['table' => 'employees', 'name' => 'idx_scale_employees_company_user', 'columns' => ['company_id', 'user_id']],
        ['table' => 'employees', 'name' => 'idx_scale_employees_company_manager', 'columns' => ['company_id', 'manager_id']],
    ];

    public function up(): void
    {
        foreach ($this->indexes as $definition) {
            $this->addIndex($definition);
        }
    }

    public function down(): void
    {
        foreach (array_reverse($this->indexes) as $definition) {
            if (! Schema::hasTable($definition['table'])) {
                continue;
            }

            $names = collect(Schema::getIndexes($definition['table']))->pluck('name')->all();

            if (in_array($definition['name'], $names, true)) {
                Schema::table($definition['table'], function (Blueprint $table) use ($definition): void {
                    $table->dropIndex($definition['name']);
                });
            }
        }
    }

    /** @param array{table: string, name: string, columns: array<int, string>} $definition */
    private function addIndex(array $definition): void
    {
        $table = $definition['table'];

        if (! Schema::hasTable($table)) {
            return;
        }

        $columns = array_values(array_filter(
            $definition['columns'],
            fn (string $column): bool => Schema::hasColumn($table, $column)
        ));

        if (count($columns) !== count($definition['columns'])) {
            return;
        }

        $existing = Schema::getIndexes($table);

        foreach ($existing as $index) {
            if (($index['name'] ?? null) === $definition['name']) {
                return;
            }

            if (($index['columns'] ?? []) === $columns) {
                return;
            }
        }

        Schema::table($table, function (Blueprint $blueprint) use ($definition, $columns): void {
            $blueprint->index($columns, $definition['name']);
        });
    }
};
