<?php

namespace App\Console\Commands;

use App\Services\AppSumoRedemptionService;
use Illuminate\Console\Command;
use Throwable;

class ImportAppSumoCodes extends Command
{
    protected $signature = 'appsumo:import-codes {file : CSV file with one code per line (header optional)}';

    protected $description = 'Import AppSumo codes as salted hashes. Raw codes are never printed or stored.';

    public function handle(AppSumoRedemptionService $service): int
    {
        $path = (string) $this->argument('file');

        if (! is_readable($path)) {
            $this->error('The CSV file could not be read.');

            return self::FAILURE;
        }

        $handle = fopen($path, 'rb');
        if ($handle === false) {
            $this->error('The CSV file could not be opened.');

            return self::FAILURE;
        }

        $rows = [];

        while (($row = fgetcsv($handle)) !== false) {
            foreach ($row as $value) {
                $value = trim((string) $value);
                if ($value !== '') {
                    $rows[] = $value;
                    break;
                }
            }
        }

        fclose($handle);

        if ($rows === []) {
            $this->error('No codes were found. The CSV must contain one code per line.');

            return self::FAILURE;
        }

        // AppSumo/Gumroad expects a single column with NO header. Older exports
        // used a "code" header. Accept both without ever printing the values.
        $first = strtolower(preg_replace('/\s+/', '', $rows[0]) ?? '');
        $headers = ['code', 'codes', 'appsumocode', 'appsumo_code', 'voucher', 'vouchercode', 'license', 'licensecode'];
        if (in_array($first, $headers, true)) {
            array_shift($rows);
        }

        $codes = $rows;
        if ($codes === []) {
            $this->error('No codes were found. The CSV must contain one code per line.');

            return self::FAILURE;
        }

        try {
            $inserted = $service->import($codes);
        } catch (Throwable $e) {
            report($e);
            $this->error('Import failed. No codes were printed.');

            return self::FAILURE;
        }

        $this->info('Imported codes: '.$inserted);
        $this->info('Rows read: '.count($codes));

        return self::SUCCESS;
    }
}
