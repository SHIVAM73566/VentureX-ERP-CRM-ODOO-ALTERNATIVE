<?php

namespace App\Console\Commands;

use App\Models\Invoice;
use App\Services\FinancialIntegrityService;
use Illuminate\Console\Command;

class VerifyFinancialIntegrityCommand extends Command
{
    protected $signature = 'finance:verify
        {--company= : Only verify invoices for this company id}
        {--limit=1000 : Maximum number of invoices to verify}
        {--json : Emit a machine-readable JSON summary}';

    protected $description = 'Verify persisted invoice totals against the Rust exact-decimal ledger';

    public function handle(FinancialIntegrityService $integrity): int
    {
        if (! $integrity->available()) {
            $this->error('Rust security engine is not built. Run: php artisan rust:build');

            return self::FAILURE;
        }

        $query = Invoice::query()->with('items')->orderBy('id');

        if ($this->option('company') !== null) {
            $query->where('company_id', (int) $this->option('company'));
        }

        $invoices = $query->limit(max(1, (int) $this->option('limit')))->get();

        $checked = 0;
        $skipped = 0;
        $failures = [];

        foreach ($invoices as $invoice) {
            $result = $integrity->verifyInvoice($invoice);

            if ($result === null) {
                $skipped++;

                continue;
            }

            $checked++;

            if (($result['ok'] ?? false) !== true) {
                $failures[] = [
                    'invoice' => $invoice->invoice_number,
                    'id' => $invoice->id,
                    'app_total' => $result['app']['total'],
                    'rust_total' => $result['rust']['total'],
                    'difference' => $result['differences']['total'],
                    'tolerance' => $result['tolerance'],
                ];
            }
        }

        $summary = [
            'checked' => $checked,
            'skipped' => $skipped,
            'failures' => $failures,
        ];

        if ($this->option('json')) {
            $this->line((string) json_encode($summary));
        } else {
            $this->table(
                ['Checked', 'Skipped', 'Mismatches'],
                [[$checked, $skipped, count($failures)]],
            );

            if ($failures !== []) {
                $this->table(
                    ['Invoice', 'App total', 'Rust total', 'Difference', 'Tolerance'],
                    array_map(fn (array $row): array => [
                        $row['invoice'],
                        number_format($row['app_total'], 4, '.', ''),
                        number_format($row['rust_total'], 4, '.', ''),
                        number_format($row['difference'], 4, '.', ''),
                        number_format($row['tolerance'], 4, '.', ''),
                    ], $failures),
                );
            }
        }

        if ($failures !== []) {
            $this->error(count($failures).' invoice(s) failed exact-decimal verification.');

            return self::FAILURE;
        }

        $this->info("Verified {$checked} invoice(s); {$skipped} skipped as not exactly representable.");

        return self::SUCCESS;
    }
}
