<?php

namespace App\Console\Commands;

use Illuminate\Console\Command;
use Illuminate\Support\Facades\Process;

class RustBuildCommand extends Command
{
    protected $signature = 'rust:build {--debug : Build a debug binary instead of a release binary}';

    protected $description = 'Compile the ./rust-core five-layer security engine';

    public function handle(): int
    {
        $cargo = $this->resolveCargo();
        if ($cargo === null) {
            $this->error('Cargo was not found. Install Rust from https://rustup.rs and retry.');

            return self::FAILURE;
        }

        $arguments = [$cargo, 'build', '--manifest-path', (string) config('rust.manifest')];
        if (! $this->option('debug')) {
            $arguments[] = '--release';
        }

        $this->line('Compiling the VentureX Rust security engine...');
        $result = Process::timeout(1800)->path(base_path())->run($arguments);

        foreach (preg_split('/\R/', trim($result->output())) ?: [] as $line) {
            if (trim($line) !== '') {
                $this->line($line);
            }
        }

        if ($result->failed()) {
            $error = trim($result->errorOutput());
            $this->error($error !== '' ? $error : 'Rust build failed.');

            return self::FAILURE;
        }

        $binary = (string) config('rust.binary');
        if (! is_file($binary)) {
            $this->error('Build finished but the expected binary was not found: '.$binary);

            return self::FAILURE;
        }

        $this->info('Rust security engine built successfully.');
        $this->line('Binary: '.$binary);

        return self::SUCCESS;
    }

    private function resolveCargo(): ?string
    {
        $configured = (string) config('rust.cargo');
        if ($configured !== '' && is_file($configured)) {
            return $configured;
        }

        $home = getenv('USERPROFILE') ?: getenv('HOME');
        $candidates = [];

        if (is_string($home) && $home !== '') {
            $candidates[] = $home.DIRECTORY_SEPARATOR.'.cargo'.DIRECTORY_SEPARATOR.'bin'.DIRECTORY_SEPARATOR.'cargo'.(PHP_OS_FAMILY === 'Windows' ? '.exe' : '');
        }

        if (PHP_OS_FAMILY === 'Windows') {
            $candidates[] = 'C:\\Users\\'.get_current_user().'\\.cargo\\bin\\cargo.exe';
        }

        foreach ($candidates as $candidate) {
            if (is_file($candidate)) {
                return $candidate;
            }
        }

        return null;
    }
}
