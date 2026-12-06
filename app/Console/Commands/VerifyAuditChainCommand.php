<?php

namespace App\Console\Commands;

use App\Models\AuditLog;
use App\Services\Security\AuditChain;
use Illuminate\Console\Command;

class VerifyAuditChainCommand extends Command
{
    protected $signature = 'audit:verify
        {--limit=100000 : Maximum number of sealed entries to verify}
        {--json : Emit the verification result as JSON}';

    protected $description = 'Verify the tamper-evident audit hash chain with the Rust security engine';

    public function handle(AuditChain $chain): int
    {
        if (! $chain->available()) {
            $this->error('Rust security engine is not built. Run: php artisan rust:build');

            return self::FAILURE;
        }

        $limit = max(1, (int) $this->option('limit'));

        $logs = AuditLog::query()
            ->whereNotNull('chain_hash')
            ->orderBy('id')
            ->limit($limit)
            ->get();

        if ($logs->isEmpty()) {
            if ($this->option('json')) {
                $this->line((string) json_encode([
                    'valid' => true,
                    'length' => 0,
                    'head_hash' => null,
                    'reason' => 'no sealed audit entries yet',
                ]));
            } else {
                $this->info('No sealed audit entries yet. New activity will be chained automatically.');
            }

            return self::SUCCESS;
        }

        $result = $chain->verify($logs);

        if ($result === null) {
            $this->error('Rust security engine did not return an audit verification result.');

            return self::FAILURE;
        }

        $valid = ($result['valid'] ?? false) === true;

        if ($this->option('json')) {
            $this->line((string) json_encode($result));
        } else {
            $this->table(
                ['Entries', 'Head hash', 'Result', 'Reason'],
                [[
                    (int) ($result['length'] ?? $logs->count()),
                    (string) ($result['head_hash'] ?? '-'),
                    $valid ? 'PASS' : 'FAIL',
                    (string) ($result['reason'] ?? '-'),
                ]],
            );
        }

        if (! $valid) {
            $this->error('Audit hash chain verification failed: '.($result['reason'] ?? 'unknown reason'));

            return self::FAILURE;
        }

        $this->info('Audit hash chain verified: '.$logs->count().' sealed entr'.($logs->count() === 1 ? 'y' : 'ies').'.');

        return self::SUCCESS;
    }
}
