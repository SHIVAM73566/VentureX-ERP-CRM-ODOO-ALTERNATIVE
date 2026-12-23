<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Throwable;

/**
 * Streams the generated enterprise dataset into bounded-memory, chunked
 * transactions.
 *
 * The CSV mirrors are byte-identical to the workbook sheets and are the
 * ingestion source, so a 250k-row sheet never has to be materialised in PHP
 * memory. Logical chunks default to 5,000 rows; each chunk is split into
 * driver-safe sub-batches so SQLite's parameter ceiling is respected too.
 */
class ImportEnterpriseDataCommand extends Command
{
    protected $signature = 'venturex:import-enterprise-data
        {--path= : Directory containing the generated files (default storage/app/enterprise_training_data)}
        {--chunk=5000 : Logical rows per database transaction}
        {--only= : Comma-separated dataset keys (employees,suppliers,products,purchase_orders,customers,pipeline,sales,general_ledger,aging)}
        {--truncate : Delete existing enterprise dataset rows first}
        {--verify : Compare imported row counts with the generator manifest}';

    protected $description = 'Stream the VentureX enterprise training dataset into the enterprise analytics tables';

    /** @var array<string, array{file:string,table:string,unique:string,label:string}> */
    private array $datasets = [
        'employees' => ['file' => 'venturex_hr_workforce__Workforce.csv', 'table' => 'enterprise_employees', 'unique' => 'employee_id', 'label' => 'HR workforce'],
        'suppliers' => ['file' => 'venturex_global_suppliers_10k__Suppliers.csv', 'table' => 'enterprise_suppliers', 'unique' => 'supplier_id', 'label' => 'Global suppliers'],
        'products' => ['file' => 'venturex_inventory_and_procurement__Product_Catalog.csv', 'table' => 'enterprise_products', 'unique' => 'sku_id', 'label' => 'Product catalog'],
        'purchase_orders' => ['file' => 'venturex_inventory_and_procurement__Purchase_Orders.csv', 'table' => 'enterprise_purchase_orders', 'unique' => 'po_id', 'label' => 'Purchase orders'],
        'customers' => ['file' => 'venturex_customers_800k.csv', 'table' => 'enterprise_customers', 'unique' => 'customer_id', 'label' => 'Customers'],
        'pipeline' => ['file' => 'venturex_sales_and_daily_revenue__Sales_Pipeline.csv', 'table' => 'enterprise_sales_pipeline', 'unique' => 'deal_id', 'label' => 'Sales pipeline'],
        'sales' => ['file' => 'venturex_sales_and_daily_revenue__Daily_Sales_Ledger.csv', 'table' => 'enterprise_daily_sales', 'unique' => 'invoice_id', 'label' => 'Daily sales ledger'],
        'general_ledger' => ['file' => 'venturex_finance_gl__General_Ledger.csv', 'table' => 'enterprise_general_ledger', 'unique' => 'journal_id', 'label' => 'General ledger'],
        'aging' => ['file' => 'venturex_finance_gl__AP_AR_Aging_Report.csv', 'table' => 'enterprise_ap_ar_aging', 'unique' => 'aging_bucket_days', 'label' => 'AP/AR aging'],
    ];

    /** Manifest key => dataset key. */
    private array $manifestCounts = [
        'employees' => 'employees',
        'suppliers' => 'suppliers',
        'products' => 'products',
        'purchase_orders' => 'purchase_orders',
        'customers' => 'customers',
        'pipeline' => 'deals',
        'sales' => 'invoices',
        'general_ledger' => 'general_ledger_rows',
    ];

    public function handle(): int
    {
        $directory = rtrim((string) ($this->option('path') ?: storage_path('app/enterprise_training_data')), '/\\');
        $chunkSize = max(1, (int) $this->option('chunk'));
        $only = array_filter(array_map('trim', explode(',', (string) $this->option('only'))));
        $selected = $only === [] ? array_keys($this->datasets) : $only;

        foreach ($selected as $key) {
            if (! isset($this->datasets[$key])) {
                $this->error("Unknown dataset '{$key}'. Known: ".implode(', ', array_keys($this->datasets)));

                return self::FAILURE;
            }
        }

        $manifest = $this->loadManifest($directory);

        DB::disableQueryLog();
        $startedAt = microtime(true);
        $imported = [];
        $failures = [];

        try {
            if ((bool) $this->option('truncate')) {
                $this->truncateTables(array_keys($this->datasets));
            }

            foreach ($this->datasets as $key => $dataset) {
                if (! in_array($key, $selected, true)) {
                    continue;
                }

                $file = $directory.DIRECTORY_SEPARATOR.'csv'.DIRECTORY_SEPARATOR.$dataset['file'];
                if (! is_file($file)) {
                    // Accept a flat directory layout too.
                    $file = $directory.DIRECTORY_SEPARATOR.$dataset['file'];
                }
                if (! is_file($file)) {
                    throw new RuntimeException("Missing dataset file: {$dataset['file']}");
                }

                $imported[$key] = $this->importFile($file, $dataset, $chunkSize);
                $this->line(sprintf(
                    '  <fg=green>OK</> %-18s %9s rows  %6.1fs  peak %s',
                    $dataset['table'],
                    number_format($imported[$key]),
                    microtime(true) - $startedAt,
                    $this->formatBytes(memory_get_peak_usage(true)),
                ));
            }

            if ((bool) $this->option('verify')) {
                $failures = $this->verifyCounts($imported, $manifest);
            }
        } catch (Throwable $e) {
            $this->error('Import failed: '.$e->getMessage());

            return self::FAILURE;
        }

        $this->newLine();
        $this->info(sprintf(
            'Imported %s rows across %d dataset(s) in %.1fs; peak memory %s.',
            number_format(array_sum($imported)),
            count($imported),
            microtime(true) - $startedAt,
            $this->formatBytes(memory_get_peak_usage(true)),
        ));

        if ($failures !== []) {
            foreach ($failures as $failure) {
                $this->error($failure);
            }

            return self::FAILURE;
        }

        if ((bool) $this->option('verify')) {
            $this->info('Row counts match the generator manifest: 0 errors.');
        }

        return self::SUCCESS;
    }

    /**
     * @param  array{file:string,table:string,unique:string,label:string}  $dataset
     */
    private function importFile(string $file, array $dataset, int $chunkSize): int
    {
        $handle = fopen($file, 'rb');
        if ($handle === false) {
            throw new RuntimeException("Unable to open {$file}");
        }

        try {
            $header = fgetcsv($handle);
            if ($header === false || $header === [null]) {
                throw new RuntimeException("Empty dataset: {$file}");
            }
            $header[0] = preg_replace('/^\xEF\xBB\xBF/', '', (string) $header[0]);
            $columns = array_map(fn (string $value): string => $this->normaliseHeader($value), $header);

            if (! in_array($dataset['unique'], $columns, true)) {
                throw new RuntimeException("Dataset {$file} is missing the unique key {$dataset['unique']}");
            }

            $driver = DB::connection()->getDriverName();
            // MySQL's prepared-statement placeholder ceiling (65,535) counts
            // both the INSERT values and the ON DUPLICATE KEY UPDATE bindings,
            // so keep combined bindings comfortably below it.
            $maxParams = match ($driver) {
                'sqlite' => 900,
                'pgsql' => 25000,
                default => 30000,
            };
            $updateColumns = array_values(array_unique(array_diff(
                array_merge($columns, ['updated_at']),
                [$dataset['unique']]
            )));
            $maxRows = max(1, intdiv($maxParams, max(1, count($columns) + count($updateColumns))));

            $rows = [];
            $total = 0;
            $batch = [];

            while (($values = fgetcsv($handle)) !== false) {
                if ($values === [null]) {
                    continue;
                }
                $row = [];
                foreach ($columns as $index => $column) {
                    $value = $values[$index] ?? null;
                    $row[$column] = ($value === '' || $value === null) ? null : $value;
                }
                $row['created_at'] = now();
                $row['updated_at'] = now();
                $rows[] = $row;
                $total++;

                if (count($rows) >= $chunkSize) {
                    DB::transaction(function () use (&$rows, $dataset, $updateColumns, $maxRows): void {
                        foreach (array_chunk($rows, $maxRows) as $subBatch) {
                            DB::table($dataset['table'])->upsert(
                                $subBatch,
                                [$dataset['unique']],
                                $updateColumns,
                            );
                        }
                    });
                    $rows = [];
                }
            }

            if ($rows !== []) {
                DB::transaction(function () use (&$rows, $dataset, $updateColumns, $maxRows): void {
                    foreach (array_chunk($rows, $maxRows) as $subBatch) {
                        DB::table($dataset['table'])->upsert(
                            $subBatch,
                            [$dataset['unique']],
                            $updateColumns,
                        );
                    }
                });
                $rows = [];
            }

            return $total;
        } finally {
            fclose($handle);
        }
    }

    private function normaliseHeader(string $header): string
    {
        $header = str_replace(['%', '&'], [' pct ', ' and '], trim($header));
        $header = strtolower($header);
        $header = preg_replace('/[^a-z0-9]+/', '_', $header) ?? '';
        $header = trim($header, '_');

        return match ($header) {
            'sku' => 'sku_id',
            'id' => 'id',
            default => $header,
        };
    }

    /** @return array<string, mixed>|null */
    private function loadManifest(string $directory): ?array
    {
        $path = $directory.DIRECTORY_SEPARATOR.'_manifest.json';
        if (! is_file($path)) {
            return null;
        }
        $decoded = json_decode((string) file_get_contents($path), true);

        return is_array($decoded) ? $decoded : null;
    }

    /**
     * @param  array<string, int>  $imported
     * @param  array<string, mixed>|null  $manifest
     * @return string[]
     */
    private function verifyCounts(array $imported, ?array $manifest): array
    {
        if ($manifest === null) {
            return ['No _manifest.json found; skipped count verification.'];
        }

        $expected = $manifest['counts'] ?? [];
        $failures = [];

        foreach ($this->manifestCounts as $datasetKey => $manifestKey) {
            if (! array_key_exists($datasetKey, $imported)) {
                continue;
            }
            $want = (int) ($expected[$manifestKey] ?? -1);
            if ($want < 0) {
                $failures[] = "Manifest has no count for {$manifestKey}.";

                continue;
            }
            if ($imported[$datasetKey] !== $want) {
                $failures[] = "{$datasetKey}: imported {$imported[$datasetKey]} but manifest expects {$want}.";
            }
        }

        // Aging is a small derived sheet: verify the database matches the file.
        if (array_key_exists('aging', $imported)) {
            $dbCount = (int) DB::table('enterprise_ap_ar_aging')->count();
            if ($dbCount !== $imported['aging']) {
                $failures[] = "aging: table has {$dbCount} rows but {$imported['aging']} were imported.";
            }
        }

        return $failures;
    }

    /** @param string[] $datasets */
    private function truncateTables(array $datasets): void
    {
        foreach (array_reverse($datasets) as $key) {
            DB::table($this->datasets[$key]['table'])->delete();
        }
    }

    private function formatBytes(int $bytes): string
    {
        if ($bytes >= 1024 * 1024) {
            return round($bytes / 1024 / 1024, 1).' MB';
        }

        return round($bytes / 1024, 1).' KB';
    }
}
