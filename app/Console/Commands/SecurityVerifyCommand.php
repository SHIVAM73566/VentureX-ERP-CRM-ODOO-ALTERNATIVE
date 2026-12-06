<?php

namespace App\Console\Commands;

use App\Services\RustSecurityBridge;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;
use Illuminate\Support\Str;
use RuntimeException;
use Throwable;

class SecurityVerifyCommand extends Command
{
    protected $signature = 'security:verify';

    protected $description = 'Run an end-to-end RSA-4096 + AES-256-GCM roundtrip and tamper verification';

    public function handle(RustSecurityBridge $bridge): int
    {
        if (! $bridge->isAvailable()) {
            $this->error('Rust security engine is not built. Run: php artisan rust:build');

            return self::FAILURE;
        }

        $checks = [];
        $directory = storage_path('app/private/verify-'.Str::lower(Str::random(12)));

        try {
            $health = $bridge->healthCheck();
            $checks[] = [
                'check' => 'engine-health',
                'ok' => ($health['engine'] ?? null) === 'venturex-security-engine',
            ];

            File::ensureDirectoryExists($directory, 0700, true);
            $keys = $bridge->generateKeys(4096, $directory);

            $plaintext = 'venturex-e2e-verify-'.Str::random(32);
            $envelope = $bridge->encrypt($plaintext, (string) $keys['public_path']);
            $decrypted = $bridge->decrypt($envelope, (string) $keys['private_path']);
            $checks[] = ['check' => 'rsa4096-aes256gcm-roundtrip', 'ok' => $decrypted === $plaintext];

            $checks[] = [
                'check' => 'envelope-has-wrapped-key-and-nonce',
                'ok' => isset($envelope['wrapped_key'], $envelope['nonce'], $envelope['ciphertext']),
            ];

            $tampered = $envelope;
            $raw = base64_decode((string) $envelope['ciphertext'], true);
            if ($raw === false || $raw === '') {
                $checks[] = ['check' => 'aes-gcm-tamper-detected', 'ok' => false];
            } else {
                $raw[0] = chr(ord($raw[0]) ^ 0x01);
                $tampered['ciphertext'] = base64_encode($raw);

                $detected = false;
                try {
                    $bridge->decrypt($tampered, (string) $keys['private_path']);
                } catch (RuntimeException) {
                    $detected = true;
                }
                $checks[] = ['check' => 'aes-gcm-tamper-detected', 'ok' => $detected];
            }

            $secret = bin2hex(random_bytes(32));
            $entry = [
                'id' => 1,
                'timestamp' => time(),
                'actor' => 'security:verify',
                'action' => 'verify',
                'entity' => 'engine:selftest',
                'payload_hash' => hash('sha256', 'venturex-audit-selftest'),
            ];
            $signed = $bridge->signAudit($secret, $entry);
            $verified = $bridge->verifyAudit($secret, [$signed]);
            $checks[] = ['check' => 'audit-chain-valid', 'ok' => ($verified['valid'] ?? false) === true];

            $tamperedEntry = $signed;
            $tamperedEntry['action'] = 'tampered';
            $tamperVerification = $bridge->verifyAudit($secret, [$tamperedEntry]);
            $checks[] = [
                'check' => 'audit-tamper-detected',
                'ok' => ($tamperVerification['valid'] ?? true) === false,
            ];

            $report = $bridge->sanitizeImport([
                'format' => 'csv',
                'data' => "name,email\n=1+1,a@example.com\n",
                'required_columns' => ['name', 'email'],
                'max_rows' => 100,
                'max_cell_chars' => 1024,
            ]);
            $checks[] = [
                'check' => 'csv-formula-injection-blocked',
                'ok' => str_contains((string) ($report['sanitized'] ?? ''), "'=1+1"),
            ];

            $ledger = $bridge->calcLedger([
                'currency' => 'USD',
                'items' => [[
                    'description' => 'Security verify line',
                    'quantity' => '2',
                    'unit_price' => '19.99',
                    'tax_rate' => '0.1800',
                ]],
            ]);
            $checks[] = [
                'check' => 'exact-decimal-ledger',
                'ok' => ($ledger['total_cents'] ?? null) === 4718,
            ];
        } catch (Throwable $exception) {
            $this->error($exception->getMessage());
            File::deleteDirectory($directory);

            return self::FAILURE;
        }

        File::deleteDirectory($directory);

        $this->table(
            ['Check', 'Result'],
            array_map(
                fn (array $check): array => [$check['check'], $check['ok'] ? 'PASS' : 'FAIL'],
                $checks,
            ),
        );

        $failed = array_filter($checks, fn (array $check): bool => $check['ok'] !== true);
        if ($failed !== []) {
            $this->error(count($failed).' security verification check(s) failed.');

            return self::FAILURE;
        }

        $this->info('All cryptographic and financial verification checks passed.');

        return self::SUCCESS;
    }
}
