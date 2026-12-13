<?php

declare(strict_types=1);

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Proves that the enterprise analytics tables answer the dashboard's
 * high-volume questions inside the <100ms budget and actually use their
 * composite indexes.
 *
 * Every probe is a real query with a real indexed predicate; the command
 * fails (exit 1) if any probe samples slower than the threshold or falls back
 * to a table scan. Use `--json` for machine-readable evidence.
 */
final class BenchmarkEnterpriseDataCommand extends Command
{
    protected $signature = 'venturex:benchmark-enterprise-data
        {--threshold=100 : Maximum allowed median latency in milliseconds}
        {--samples=3 : Timed samples per probe}
        {--json : Emit JSON evidence}
        {--allow-scan : Do not fail when a probe cannot use an index}';

    protected $description = 'Benchmark indexed enterprise dataset queries against the <100ms budget';

    /** @var array<int, array<string, mixed>> */
    private array $results = [];

    public function handle(): int
    {
        $threshold = max(1, (int) $this->option('threshold'));
        $samples = max(1, min(10, (int) $this->option('samples')));
        $driver = DB::getDriverName();

        if (! Schema::hasTable('enterprise_customers')) {
            $this->error('Enterprise analytics tables are not migrated. Run: php artisan migrate');

            return self::FAILURE;
        }

        $counts = $this->rowCounts();
        $total = array_sum($counts);

        if ($total === 0) {
            $this->error('The enterprise dataset is empty. Run: php artisan venturex:import-enterprise-data');

            return self::FAILURE;
        }

        foreach ($this->probes() as $probe) {
            $this->results[] = $this->runProbe($probe, $threshold, $samples, $driver);
        }

        $slow = array_values(array_filter($this->results, fn (array $r): bool => ! $r['within_budget']));
        $scans = array_values(array_filter(
            $this->results,
            fn (array $r): bool => $r['scan_detected'] && ! $this->option('allow-scan'),
        ));

        $passed = $slow === [] && $scans === [];

        if ($this->option('json')) {
            $this->line(json_encode([
                'ok' => $passed,
                'driver' => $driver,
                'threshold_ms' => $threshold,
                'samples' => $samples,
                'rows' => $counts,
                'total_rows' => $total,
                'probes' => $this->results,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES));
        } else {
            $this->info(sprintf(
                'Enterprise dataset: %s rows across %d tables (%s).',
                number_format($total),
                count($counts),
                $driver,
            ));

            $this->table(
                ['Probe', 'Table', 'Median ms', 'Rows', 'Index', '<'.$threshold.'ms'],
                array_map(fn (array $r): array => [
                    $r['key'],
                    $r['table'],
                    number_format($r['median_ms'], 2),
                    number_format($r['rows']),
                    $r['index_used'] ? 'yes' : 'NO',
                    $r['within_budget'] && ($r['index_used'] || $this->option('allow-scan')) ? 'PASS' : 'FAIL',
                ], $this->results),
            );

            foreach ($slow as $probe) {
                $this->error(sprintf('%s exceeded the budget: %.2f ms > %d ms.', $probe['key'], $probe['median_ms'], $threshold));
            }

            foreach ($scans as $probe) {
                $this->error(sprintf('%s fell back to a table scan. Plan: %s', $probe['key'], (string) $probe['plan']));
            }

            $this->info($passed
                ? 'Benchmark PASSED: every probe is index-backed and inside budget.'
                : 'Benchmark FAILED: see the errors above.');
        }

        return $passed ? self::SUCCESS : self::FAILURE;
    }

    /** @return array<string, int> */
    private function rowCounts(): array
    {
        $counts = [];

        foreach ([
            'enterprise_customers', 'enterprise_suppliers', 'enterprise_products',
            'enterprise_purchase_orders', 'enterprise_employees', 'enterprise_sales_pipeline',
            'enterprise_daily_sales', 'enterprise_general_ledger', 'enterprise_ap_ar_aging',
        ] as $table) {
            if (Schema::hasTable($table)) {
                $counts[$table] = (int) DB::table($table)->count();
            }
        }

        return $counts;
    }

    /**
     * Each probe targets a real composite index from
     * 2026_12_11_000001_create_enterprise_dataset_tables.
     *
     * @return array<int, array{key:string, table:string, sql:string, bindings:array<int, mixed>}>
     */
    private function probes(): array
    {
        $customer = (string) (DB::table('enterprise_customers')->orderBy('id')->value('customer_id') ?? 'CUST-00000001');
        $supplier = (string) (DB::table('enterprise_suppliers')->orderBy('id')->value('supplier_id') ?? 'SUP-000001');
        $sku = (string) (DB::table('enterprise_products')->orderBy('id')->value('sku_id') ?? 'SKU-000001');
        $manager = (string) (DB::table('enterprise_employees')->orderBy('id')->value('employee_id') ?? 'EMP-00001');
        $rep = (string) (DB::table('enterprise_sales_pipeline')->orderBy('id')->value('sales_rep_id') ?? $manager);
        $group = (string) (DB::table('enterprise_general_ledger')->orderBy('id')->value('entry_group_id') ?? 'JE-00000001');

        $from = now()->subDays(30)->toDateString();
        $to = now()->addDays(30)->toDateString();

        return [
            [
                'key' => 'customer_point_lookup',
                'table' => 'enterprise_customers',
                'sql' => 'select id, company_name, customer_tier, country from enterprise_customers where customer_id = ?',
                'bindings' => [$customer],
            ],
            [
                'key' => 'customers_tier_country_status',
                'table' => 'enterprise_customers',
                'sql' => "select count(*) as aggregate from enterprise_customers where customer_tier = ? and country = ? and status = 'active'",
                'bindings' => ['Enterprise', 'United States'],
            ],
            [
                'key' => 'customers_country_industry',
                'table' => 'enterprise_customers',
                'sql' => 'select count(*) as aggregate from enterprise_customers where country = ? and industry = ?',
                'bindings' => ['Germany', 'Manufacturing'],
            ],
            [
                'key' => 'customers_manager_contact',
                'table' => 'enterprise_customers',
                'sql' => 'select count(*) as aggregate from enterprise_customers where account_manager_id = ? and last_contact_date >= ?',
                'bindings' => [$manager, now()->subDays(60)->toDateString()],
            ],
            [
                'key' => 'products_supplier_category',
                'table' => 'enterprise_products',
                'sql' => 'select count(*) as aggregate from enterprise_products where primary_supplier_id = ? and category = ?',
                'bindings' => [$supplier, 'Electronics'],
            ],
            [
                'key' => 'purchase_orders_supplier_window',
                'table' => 'enterprise_purchase_orders',
                'sql' => 'select count(*) as aggregate, coalesce(sum(total_po_amount_usd), 0) as spend from enterprise_purchase_orders where supplier_id = ? and order_date between ? and ?',
                'bindings' => [$supplier, $from, $to],
            ],
            [
                'key' => 'purchase_orders_sku_window',
                'table' => 'enterprise_purchase_orders',
                'sql' => 'select count(*) as aggregate from enterprise_purchase_orders where sku_id = ? and order_date >= ?',
                'bindings' => [$sku, $from],
            ],
            [
                'key' => 'sales_customer_window',
                'table' => 'enterprise_daily_sales',
                'sql' => 'select count(*) as aggregate, coalesce(sum(net_revenue_usd), 0) as revenue from enterprise_daily_sales where customer_id = ? and sale_date between ? and ?',
                'bindings' => [$customer, $from, $to],
            ],
            [
                'key' => 'sales_date_status',
                'table' => 'enterprise_daily_sales',
                'sql' => "select count(*) as aggregate from enterprise_daily_sales where sale_date >= ? and payment_status = 'paid'",
                'bindings' => [$from],
            ],
            [
                'key' => 'sales_sku_window',
                'table' => 'enterprise_daily_sales',
                'sql' => 'select coalesce(sum(units_sold), 0) as units from enterprise_daily_sales where sku_id = ? and sale_date >= ?',
                'bindings' => [$sku, $from],
            ],
            [
                'key' => 'pipeline_stage_close',
                'table' => 'enterprise_sales_pipeline',
                'sql' => 'select count(*) as aggregate, coalesce(sum(deal_value_usd), 0) as value from enterprise_sales_pipeline where pipeline_stage = ? and expected_close_date between ? and ?',
                'bindings' => ['Negotiation', $from, $to],
            ],
            [
                'key' => 'pipeline_rep_close',
                'table' => 'enterprise_sales_pipeline',
                'sql' => 'select count(*) as aggregate from enterprise_sales_pipeline where sales_rep_id = ? and expected_close_date <= ?',
                'bindings' => [$rep, $to],
            ],
            [
                'key' => 'employees_department_status',
                'table' => 'enterprise_employees',
                'sql' => "select count(*) as aggregate from enterprise_employees where department = ? and employment_status = 'active'",
                'bindings' => ['Engineering'],
            ],
            [
                'key' => 'general_ledger_date_account',
                'table' => 'enterprise_general_ledger',
                'sql' => 'select coalesce(sum(debit_usd), 0) as debits, coalesce(sum(credit_usd), 0) as credits from enterprise_general_ledger where posting_date between ? and ? and account_code = ?',
                'bindings' => [$from, $to, '1200'],
            ],
            [
                'key' => 'general_ledger_entry_group',
                'table' => 'enterprise_general_ledger',
                'sql' => 'select count(*) as aggregate from enterprise_general_ledger where entry_group_id = ?',
                'bindings' => [$group],
            ],
            [
                'key' => 'suppliers_country_category_qa',
                'table' => 'enterprise_suppliers',
                'sql' => 'select count(*) as aggregate from enterprise_suppliers where country = ? and sourcing_category = ? and quality_audit_score >= ?',
                'bindings' => ['China', 'Electronics', 4.0],
            ],
        ];
    }

    /**
     * @param  array{key:string, table:string, sql:string, bindings:array<int, mixed>}  $probe
     * @return array<string, mixed>
     */
    private function runProbe(array $probe, int $threshold, int $samples, string $driver): array
    {
        $timings = [];
        $rows = 0;
        $error = null;

        for ($i = 0; $i < $samples; $i++) {
            $start = hrtime(true);

            try {
                $result = DB::select($probe['sql'], $probe['bindings']);
                $rows = count($result);
            } catch (Throwable $e) {
                $error = $e->getMessage();
                break;
            }

            $timings[] = (hrtime(true) - $start) / 1_000_000;
        }

        sort($timings);
        $median = $timings === [] ? INF : $timings[intdiv(count($timings), 2)];

        [$plan, $indexUsed] = $this->explain($probe, $driver);

        return [
            'key' => $probe['key'],
            'table' => $probe['table'],
            'median_ms' => is_finite($median) ? round($median, 3) : -1,
            'rows' => $rows,
            'within_budget' => is_finite($median) && $median < $threshold,
            'index_used' => $indexUsed,
            'scan_detected' => ! $indexUsed,
            'plan' => $plan,
            'error' => $error,
        ];
    }

    /**
     * @param  array{key:string, table:string, sql:string, bindings:array<int, mixed>}  $probe
     * @return array{0:string, 1:bool}
     */
    private function explain(array $probe, string $driver): array
    {
        $prefix = match ($driver) {
            'sqlite' => 'EXPLAIN QUERY PLAN ',
            'mysql', 'mariadb' => 'EXPLAIN ',
            'pgsql' => 'EXPLAIN ',
            default => null,
        };

        if ($prefix === null) {
            return ['unsupported driver', true];
        }

        try {
            $rows = DB::select($prefix.$probe['sql'], $probe['bindings']);
        } catch (Throwable $e) {
            return ['EXPLAIN failed: '.$e->getMessage(), false];
        }

        $lines = array_map(static function (mixed $row): string {
            $values = array_map(static fn ($value): string => is_scalar($value) ? (string) $value : json_encode($value), (array) $row);

            return implode(' | ', $values);
        }, $rows);

        $plan = implode(' ;; ', $lines);

        return [$plan, $this->planUsesIndex($plan)];
    }

    /**
     * A plan uses an index when it mentions an index and does not report a
     * full scan of the probed table. SQLite phrases this as
     * "SEARCH ... USING INDEX", PostgreSQL as "Index Scan", MySQL as "ref".
     */
    private function planUsesIndex(string $plan): bool
    {
        $lower = strtolower($plan);

        if ($lower === '') {
            return false;
        }

        $mentionsIndex = str_contains($lower, 'using index')
            || str_contains($lower, 'using covering index')
            || str_contains($lower, 'index scan')
            || str_contains($lower, 'index only scan')
            || str_contains($lower, 'bitmap index')
            || preg_match('/\b(ref|range|eq_ref|const)\b/', $lower) === 1;

        if (! $mentionsIndex) {
            return false;
        }

        // "SCAN enterprise_x" without a USING clause is a full table scan.
        return preg_match('/\bscan\s+enterprise_[a-z_]+(?!\s+using)/', $lower) !== 1;
    }
}
