<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Sentinel\Sentinel;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;

final class SentinelVerifyCommand extends Command
{
    protected $signature = 'sentinel:verify
        {--checkpoint= : Off-host checkpoint JSON file ({"seq":N,"hash":"..."})}
        {--write : Write the current head to the checkpoint file after a successful verification}
        {--json : Emit the verification result as JSON}';

    protected $description = 'Verify the Sentinel HMAC-SHA-256 telemetry chain';

    public function handle(Sentinel $sentinel): int
    {
        $file = (string) $this->option('checkpoint');
        $checkpoint = null;

        if ($file !== '') {
            if (is_file($file)) {
                $checkpoint = json_decode((string) file_get_contents($file), true);
                if (! is_array($checkpoint) || ! isset($checkpoint['seq'], $checkpoint['hash'])) {
                    $this->error('Checkpoint file is not a valid {"seq":N,"hash":"..."} document.');

                    return self::FAILURE;
                }
            } elseif (! $this->option('write')) {
                $this->error('Checkpoint file missing or unreadable.');

                return self::FAILURE;
            }
        }

        $result = $sentinel->chain()->verify(
            DB::table('sentinel_events')->orderBy('seq')->lazy(500),
            $checkpoint,
        );

        if ($this->option('json')) {
            $this->line(json_encode($result + ['key_source' => $sentinel->keySource()], JSON_PRETTY_PRINT));
        } elseif ($result['ok']) {
            $this->info(sprintf(
                'Sentinel chain OK: seq=%d hash=%s key_source=%s',
                $result['seq'],
                $result['hash'],
                $sentinel->keySource(),
            ));
        } else {
            $this->error(sprintf('Sentinel chain INVALID at seq %d: %s', $result['seq'], (string) $result['error']));
        }

        if ($result['ok'] && $file !== '' && $this->option('write')) {
            file_put_contents($file, json_encode(['seq' => $result['seq'], 'hash' => $result['hash']]));
            $this->line('Checkpoint written: '.$file);
        }

        return $result['ok'] ? self::SUCCESS : self::FAILURE;
    }
}
