<?php

namespace App\Services;

use Illuminate\Support\Facades\Process;
use JsonException;
use RuntimeException;

/**
 * Safe, shell-free bridge to the Rust five-layer security engine.
 *
 * The bridge executes the compiled binary directly (argv array only), sends
 * JSON over stdin, enforces a hard timeout, and validates the JSON envelope.
 * It never logs or returns secret key material.
 */
class RustSecurityBridge
{
    private const ALLOWED_COMMANDS = [
        'health-check',
        'rsa-keygen',
        'e2e-encrypt',
        'e2e-decrypt',
        'sign-audit',
        'verify-audit',
        'verify-license',
        'verify-detached-ed25519',
        'sanitize-import',
        'sanitize-diagnostic',
        'tenant-policy',
        'calc-ledger',
    ];

    public function binaryPath(): string
    {
        return (string) config('rust.binary');
    }

    public function isAvailable(): bool
    {
        $binary = $this->binaryPath();

        return $binary !== '' && is_file($binary) && is_readable($binary);
    }

    public function healthCheck(): array
    {
        return $this->run('health-check');
    }

    /**
     * @return array{private_path:string, public_path:string, public_fingerprint_sha256:string}
     */
    public function generateKeys(int $bits = 4096, ?string $outDir = null): array
    {
        $payload = ['bits' => $bits];
        if ($outDir !== null) {
            $payload['out_dir'] = $outDir;
        }

        return $this->run('rsa-keygen', $payload, 300);
    }

    /**
     * @return array<string, string>
     */
    public function encrypt(string $plaintext, ?string $publicKeyPath = null, ?string $publicKeyPem = null): array
    {
        $payload = ['plaintext' => $plaintext];

        if ($publicKeyPem !== null) {
            $payload['public_key_pem'] = $publicKeyPem;
        } elseif ($publicKeyPath !== null) {
            $payload['public_key_path'] = $publicKeyPath;
        } else {
            $payload['public_key_path'] = $this->publicKeyPath();
        }

        return $this->run('e2e-encrypt', $payload)['envelope'];
    }

    public function decrypt(array $envelope, ?string $privateKeyPath = null, ?string $privateKeyPem = null): string
    {
        $payload = ['envelope' => $envelope];

        if ($privateKeyPem !== null) {
            $payload['private_key_pem'] = $privateKeyPem;
        } elseif ($privateKeyPath !== null) {
            $payload['private_key_path'] = $privateKeyPath;
        } else {
            $payload['private_key_path'] = $this->privateKeyPath();
        }

        return (string) $this->run('e2e-decrypt', $payload)['plaintext'];
    }

    public function signAudit(string $secret, array $entry, ?string $prevHash = null): array
    {
        $payload = ['secret' => $secret, 'entry' => $entry];
        if ($prevHash !== null) {
            $payload['prev_hash'] = $prevHash;
        }

        return $this->run('sign-audit', $payload)['entry'];
    }

    public function verifyAudit(string $secret, array $entries): array
    {
        return $this->run('verify-audit', ['secret' => $secret, 'entries' => $entries])['verification'];
    }

    public function verifyLicense(array $payload): array
    {
        return $this->run('verify-license', $payload)['verification'];
    }

    /**
     * @param  array{public_key_hex:string, message:string, signature:string}  $payload
     * @return array{ok:bool, valid:bool}
     */
    public function verifyDetachedEd25519(array $payload): array
    {
        return $this->run('verify-detached-ed25519', $payload);
    }

    public function sanitizeImport(array $request): array
    {
        return $this->run('sanitize-import', $request)['report'];
    }

    /**
     * @param  array<int, string>  $lines
     * @return array{lines: array<int, string>, redacted: bool, count: int}
     */
    public function sanitizeDiagnostic(array $lines): array
    {
        return $this->run('sanitize-diagnostic', ['lines' => array_values($lines)]);
    }

    /**
     * @param  array{actor_tenant_id:int, resource_tenant_id:int, stacked_appsumo_codes?:int, requested_new_code?:bool, destructive_wipe_requested?:bool}  $payload
     * @return array{allowed:bool, reason:string}
     */
    public function tenantPolicy(array $payload): array
    {
        return $this->run('tenant-policy', $payload)['decision'];
    }

    public function calcLedger(array $request): array
    {
        return $this->run('calc-ledger', $request)['ledger'];
    }

    public function publicKeyPath(): string
    {
        return rtrim((string) config('rust.key_dir'), '/\\').DIRECTORY_SEPARATOR.'venturex_public.pem';
    }

    public function privateKeyPath(): string
    {
        return rtrim((string) config('rust.key_dir'), '/\\').DIRECTORY_SEPARATOR.'venturex_private.pem';
    }

    /**
     * Execute one allow-listed engine command.
     *
     * @return array<string, mixed>
     */
    public function run(string $command, array $payload = [], ?int $timeout = null): array
    {
        if (! in_array($command, self::ALLOWED_COMMANDS, true)) {
            throw new RuntimeException('Unsupported Rust security command.');
        }

        $binary = $this->binaryPath();
        if ($binary === '' || ! is_file($binary)) {
            throw new RuntimeException(
                'Rust security engine is not built. Run: php artisan rust:build'
            );
        }

        try {
            $input = json_encode($payload, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('Could not encode the Rust security payload.');
        }

        // Symfony Process writes stdin to a temporary file in sys_get_temp_dir().
        // On Windows web servers TMP/TEMP can point to an unwritable system
        // directory (e.g. C:\WINDOWS), which makes every bridge call fail with
        // "A temporary file could not be opened ... Permission denied".
        // Use a private, writable application temp directory for the call.
        $tempDir = $this->temporaryDirectory();
        $previous = [
            'getenv_TMP' => getenv('TMP'),
            'getenv_TEMP' => getenv('TEMP'),
            'env_TMP' => $_ENV['TMP'] ?? null,
            'env_TEMP' => $_ENV['TEMP'] ?? null,
            'server_TMP' => $_SERVER['TMP'] ?? null,
            'server_TEMP' => $_SERVER['TEMP'] ?? null,
        ];
        putenv('TMP='.$tempDir);
        putenv('TEMP='.$tempDir);
        $_ENV['TMP'] = $_SERVER['TMP'] = $tempDir;
        $_ENV['TEMP'] = $_SERVER['TEMP'] = $tempDir;

        try {
            $result = Process::timeout($timeout ?? (int) config('rust.timeout', 120))
                ->env(['TMP' => $tempDir, 'TEMP' => $tempDir])
                ->input($input)
                ->run([$binary, $command]);
        } finally {
            $previous['getenv_TMP'] === false ? putenv('TMP') : putenv('TMP='.$previous['getenv_TMP']);
            $previous['getenv_TEMP'] === false ? putenv('TEMP') : putenv('TEMP='.$previous['getenv_TEMP']);
            foreach (['TMP', 'TEMP'] as $key) {
                $envKey = 'env_'.$key;
                $serverKey = 'server_'.$key;
                if ($previous[$envKey] === null) {
                    unset($_ENV[$key]);
                } else {
                    $_ENV[$key] = $previous[$envKey];
                }
                if ($previous[$serverKey] === null) {
                    unset($_SERVER[$key]);
                } else {
                    $_SERVER[$key] = $previous[$serverKey];
                }
            }
        }

        if ($result->failed()) {
            $error = trim($result->errorOutput());
            throw new RuntimeException(
                'Rust security engine failed'.($error !== '' ? ': '.$error : '.')
            );
        }

        try {
            $decoded = json_decode($result->output(), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw new RuntimeException('Rust security engine returned malformed JSON.');
        }

        if (! is_array($decoded) || ($decoded['ok'] ?? false) !== true) {
            $error = is_array($decoded) && is_string($decoded['error'] ?? null)
                ? $decoded['error']
                : 'unknown engine error';

            throw new RuntimeException('Rust security engine rejected the request: '.$error);
        }

        return $decoded;
    }

    /**
     * Writable, private temp directory for Symfony Process stdin files.
     */
    protected function temporaryDirectory(): string
    {
        $dir = storage_path('framework/rust-process-tmp');
        if (! is_dir($dir)) {
            @mkdir($dir, 0700, true);
        }

        return is_dir($dir) && is_writable($dir) ? $dir : sys_get_temp_dir();
    }
}
