<?php

declare(strict_types=1);

namespace App\Sentinel\Core;

use Illuminate\Support\Facades\File;
use RuntimeException;

/**
 * Versioned key management for the Sentinel audit chain and crypto vault.
 *
 * Sources, in order of preference:
 *   1. explicit key lists in config (SENTINEL_AUDIT_KEYS / SENTINEL_VAULT_KEYS);
 *   2. a per-install key file outside the web root
 *      (storage/app/private/sentinel/*-keys.json, mode 0600);
 *   3. a purpose-bound key derived from APP_KEY, used only when storage is
 *      read-only. Rotation then requires APP_KEY rotation, which is why it is
 *      a last resort and is reported as `source: app_key_fallback`.
 *
 * Key values are never logged, returned by telemetry or written to the repo.
 */
final class Keyring
{
    /** @var array<string, array{current:string, keys:array<string,string>, source:string}> */
    private array $cache = [];

    /**
     * @param  array<string, mixed>  $config  sentinel config array
     * @param  string|null  $appKey  app.key value (may be base64: prefixed)
     */
    public function __construct(private readonly array $config, private readonly ?string $appKey = null) {}

    public function audit(): AuditChain
    {
        $ring = $this->ring('audit');

        return new AuditChain($ring['keys'], $ring['current']);
    }

    public function vault(): CryptoVault
    {
        $ring = $this->ring('vault');

        return new CryptoVault($ring['keys'], $ring['current']);
    }

    /** @return array{current:string, keys:array<string,string>, source:string} */
    public function ring(string $purpose): array
    {
        if (isset($this->cache[$purpose])) {
            return $this->cache[$purpose];
        }

        if (! in_array($purpose, ['audit', 'vault'], true)) {
            throw new RuntimeException('Unknown key purpose.');
        }

        $explicit = $this->explicitRing($purpose);
        if ($explicit !== null) {
            return $this->cache[$purpose] = $explicit;
        }

        $file = $this->keyFile($purpose);
        if (is_file($file)) {
            $decoded = json_decode((string) file_get_contents($file), true);
            $ring = $this->normaliseRing($decoded, $purpose);
            if ($ring !== null) {
                $ring['source'] = 'key_file';

                return $this->cache[$purpose] = $ring;
            }
        } else {
            $ring = $this->createKeyFile($file, $purpose);
            if ($ring !== null) {
                return $this->cache[$purpose] = $ring;
            }
        }

        return $this->cache[$purpose] = $this->derivedRing($purpose);
    }

    /** @return array{current:string, keys:array<string,string>, source:string}|null */
    private function explicitRing(string $purpose): ?array
    {
        $raw = trim((string) ($this->config[$purpose.'_keys'] ?? ''));
        if ($raw === '') {
            return null;
        }

        $keys = [];
        foreach (explode(',', $raw) as $pair) {
            $pair = trim($pair);
            if ($pair === '') {
                continue;
            }
            [$version, $encoded] = array_pad(explode(':', $pair, 2), 2, '');
            $version = trim($version);
            $key = base64_decode(trim($encoded), true);
            if ($version === '' || $key === false || strlen($key) < 32) {
                throw new RuntimeException('Invalid Sentinel key entry for '.$purpose.'.');
            }
            $keys[$version] = $key;
        }

        if ($keys === []) {
            return null;
        }

        $current = (string) ($this->config[$purpose.'_key_current'] ?? array_key_first($keys));
        if (! isset($keys[$current])) {
            $current = (string) array_key_first($keys);
        }

        return ['current' => $current, 'keys' => $keys, 'source' => 'config'];
    }

    private function keyFile(string $purpose): string
    {
        $directory = (string) ($this->config['key_path'] ?? storage_path('app/private/sentinel'));

        return rtrim($directory, '/\\').DIRECTORY_SEPARATOR.$purpose.'-keys.json';
    }

    /** @return array{current:string, keys:array<string,string>, source:string}|null */
    private function createKeyFile(string $file, string $purpose): ?array
    {
        try {
            File::ensureDirectoryExists(dirname($file), 0700);
            $key = random_bytes(32);
            $payload = [
                'current' => 'v1',
                'keys' => ['v1' => base64_encode($key)],
            ];
            $encoded = json_encode($payload, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);

            // 'x' create is atomic: a concurrent worker either wins or reads
            // the winner's keyring. Never overwrite an existing chain key.
            $handle = @fopen($file, 'xb');
            if ($handle === false) {
                if (is_file($file)) {
                    $ring = $this->normaliseRing(json_decode((string) file_get_contents($file), true), $purpose);

                    return $ring === null ? null : $ring + ['source' => 'key_file'];
                }

                return null;
            }
            fwrite($handle, $encoded);
            fclose($handle);
            @chmod($file, 0600);
            @chmod(dirname($file), 0700);
        } catch (\Throwable) {
            return null;
        }

        return ['current' => 'v1', 'keys' => ['v1' => $key], 'source' => 'key_file'];
    }

    /**
     * @return array{current:string, keys:array<string,string>}|null
     */
    private function normaliseRing(mixed $decoded, string $purpose): ?array
    {
        if (! is_array($decoded) || ! isset($decoded['keys']) || ! is_array($decoded['keys'])) {
            return null;
        }

        $keys = [];
        foreach ($decoded['keys'] as $version => $encoded) {
            $key = base64_decode((string) $encoded, true);
            if ($key === false || strlen($key) < 32) {
                return null;
            }
            $keys[(string) $version] = $key;
        }
        if ($keys === []) {
            return null;
        }
        $current = (string) ($decoded['current'] ?? array_key_first($keys));
        if (! isset($keys[$current])) {
            $current = (string) array_key_first($keys);
        }

        return ['current' => $current, 'keys' => $keys];
    }

    /** @return array{current:string, keys:array<string,string>, source:string} */
    private function derivedRing(string $purpose): array
    {
        $raw = (string) ($this->appKey ?? '');
        if ($raw === '') {
            throw new RuntimeException('No Sentinel keyring is available; configure SENTINEL_'.strtoupper($purpose).'_KEYS.');
        }
        if (str_starts_with($raw, 'base64:')) {
            $decoded = base64_decode(substr($raw, 7), true);
            $raw = $decoded === false ? $raw : $decoded;
        }

        $key = hash_hkdf('sha256', $raw, 32, 'venturex-sentinel-'.$purpose.'-v1', '');

        return ['current' => 'v1', 'keys' => ['v1' => $key], 'source' => 'app_key_fallback'];
    }
}
