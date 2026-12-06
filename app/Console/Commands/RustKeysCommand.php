<?php

namespace App\Console\Commands;

use App\Services\RustSecurityBridge;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\File;

class RustKeysCommand extends Command
{
    protected $signature = 'rust:keys
        {--force : Overwrite existing RSA keypairs}
        {--bits=4096 : RSA modulus size (minimum 2048)}';

    protected $description = 'Generate RSA-4096 keys for the Rust end-to-end encryption bridge';

    public function handle(RustSecurityBridge $bridge): int
    {
        if (! $bridge->isAvailable()) {
            $this->error('Rust security engine is not built. Run: php artisan rust:build');

            return self::FAILURE;
        }

        $bits = (int) $this->option('bits');
        if ($bits < 2048) {
            $this->error('RSA keys must be at least 2048 bits; use 4096 for production.');

            return self::FAILURE;
        }

        $directory = (string) config('rust.key_dir');
        File::ensureDirectoryExists($directory, 0700, true);

        if (is_file($bridge->privateKeyPath()) && ! $this->option('force')) {
            $this->warn('RSA keys already exist. Use --force to replace them.');
            $this->line('Private: '.$bridge->privateKeyPath());
            $this->line('Public:  '.$bridge->publicKeyPath());

            return self::SUCCESS;
        }

        $result = $bridge->generateKeys($bits, $directory);

        @chmod($directory, 0700);
        @chmod($bridge->privateKeyPath(), 0600);
        @chmod($bridge->publicKeyPath(), 0644);

        $this->info('RSA keypair generated.');
        $this->line('Private: '.$bridge->privateKeyPath());
        $this->line('Public:  '.$bridge->publicKeyPath());
        $this->line('Public fingerprint (SHA-256): '.(string) ($result['public_fingerprint_sha256'] ?? ''));
        $this->warn('The private key is Git-ignored and must never be committed or printed.');

        return self::SUCCESS;
    }
}
