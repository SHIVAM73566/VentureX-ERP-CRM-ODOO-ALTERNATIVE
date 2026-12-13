<?php

namespace App\Services\Security;

use App\Services\RustSecurityBridge;
use RuntimeException;
use Throwable;

/**
 * Application-facing façade for the Rust five-layer security engine.
 *
 * Every method is fail-safe: when the compiled engine is missing, disabled or
 * returns an error, the call returns `null` so the caller can fall back to the
 * existing PHP path instead of taking the application down.
 */
class RustEngine
{
    public function __construct(private readonly RustSecurityBridge $bridge) {}

    public function bridge(): RustSecurityBridge
    {
        return $this->bridge;
    }

    public function available(): bool
    {
        return $this->bridge->isAvailable();
    }

    public function health(): ?array
    {
        return $this->attempt(fn (): array => $this->bridge->healthCheck());
    }

    /**
     * Exact integer ledger calculation (layer 5).
     *
     * @param  array<int, array{description?:string, quantity:string, unit_price:string, tax_rate?:string}>  $items
     * @return array<string, mixed>|null
     */
    public function calculateLedger(array $items, string $currency = 'USD'): ?array
    {
        if ($items === []) {
            return null;
        }

        return $this->attempt(fn (): array => $this->bridge->calcLedger([
            'currency' => $currency,
            'items' => array_values($items),
        ]));
    }

    /**
     * Sanitise already-parsed import rows through the Rust CSV/JSON sanitizer
     * (layer 4). Formula-injection prefixes are applied while genuine negative
     * numbers keep their original representation.
     *
     * @param  array<int, array<string, mixed>>  $rows
     * @return array<int, array<string, mixed>>|null
     */
    public function sanitizeRows(array $rows): ?array
    {
        if ($rows === []) {
            return $rows;
        }

        return $this->attempt(function () use ($rows): array {
            $json = json_encode(
                $rows,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );

            $report = $this->bridge->sanitizeImport([
                'format' => 'json',
                'data' => $json,
                'max_rows' => max(1, count($rows)),
                'max_cell_chars' => 32768,
            ]);

            $sanitized = json_decode((string) ($report['sanitized'] ?? ''), true, 512, JSON_THROW_ON_ERROR);
            if (! is_array($sanitized)) {
                throw new RuntimeException('Rust import sanitizer returned invalid JSON.');
            }

            return $this->restoreOriginalShape($rows, $sanitized);
        });
    }

    /**
     * Redact secrets/PII from diagnostics in the Rust engine. Returns null
     * when the engine is unavailable so callers can keep the original line.
     *
     * @param  array<int, string>  $lines
     * @return array{lines:array<int,string>, redacted:bool, count:int}|null
     */
    public function sanitizeDiagnostic(array $lines): ?array
    {
        if ($lines === []) {
            return ['lines' => [], 'redacted' => false, 'count' => 0];
        }

        return $this->attempt(fn (): array => $this->bridge->sanitizeDiagnostic($lines));
    }

    /**
     * Evaluate tenant isolation and AppSumo entitlement policy in Rust.
     * Returns null when the engine is unavailable so the PHP policy remains
     * authoritative and the request is not accidentally allowed.
     *
     * @param  array<string, mixed>  $payload
     * @return array{allowed:bool, reason:string}|null
     */
    public function tenantPolicy(array $payload): ?array
    {
        return $this->attempt(fn (): array => $this->bridge->tenantPolicy($payload));
    }

    /**
     * Sign one audit entry against the previous chain head (layer 2).
     *
     * @param  array{id:int, timestamp:int, actor:string, action:string, entity:string, payload_hash:string}  $entry
     * @return array<string, mixed>|null
     */
    public function signAudit(array $entry, ?string $prevHash = null): ?array
    {
        return $this->attempt(
            fn (): array => $this->bridge->signAudit($this->auditSecret(), $entry, $prevHash)
        );
    }

    /**
     * Verify a complete audit hash chain (layer 2).
     *
     * @param  array<int, array<string, mixed>>  $entries
     * @return array<string, mixed>|null
     */
    public function verifyAudit(array $entries): ?array
    {
        return $this->attempt(
            fn (): array => $this->bridge->verifyAudit($this->auditSecret(), $entries)
        );
    }

    /**
     * Verify a detached Ed25519 signature (layer 3).
     *
     * Returns `true`/`false` when the engine ran, or `null` when it is not
     * available so the caller can fall back to libsodium.
     */
    public function verifyDetachedEd25519(string $publicKeyHex, string $messageBase64Url, string $signatureBase64Url): ?bool
    {
        return $this->attempt(function () use ($publicKeyHex, $messageBase64Url, $signatureBase64Url): bool {
            $result = $this->bridge->verifyDetachedEd25519([
                'public_key_hex' => $publicKeyHex,
                'message' => $messageBase64Url,
                'signature' => $signatureBase64Url,
            ]);

            return (bool) ($result['valid'] ?? false);
        });
    }

    public function auditSecret(): string
    {
        $secret = (string) config('rust.audit_secret', '');

        return $secret !== '' ? $secret : (string) config('app.key', 'venturex-audit');
    }

    /**
     * Canonical audit payload used by both the writer and the verifier, so a
     * single changed field always changes the recomputed payload hash.
     *
     * @param  array<string, mixed>  $parts
     * @return array<string, mixed>
     */
    public static function auditPayload(array $parts): array
    {
        return [
            'event' => (string) ($parts['event'] ?? ''),
            'module' => (string) ($parts['module'] ?? ''),
            'record_type' => $parts['record_type'] ?? null,
            'record_id' => $parts['record_id'] ?? null,
            'old' => $parts['old'] ?? null,
            'new' => $parts['new'] ?? null,
            'ip' => $parts['ip'] ?? null,
            'user_agent' => $parts['user_agent'] ?? null,
            'correlation_id' => $parts['correlation_id'] ?? null,
        ];
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function payloadHash(array $payload): string
    {
        return hash('sha256', self::canonicalJson($payload));
    }

    /**
     * @param  array<string, mixed>  $payload
     */
    public static function canonicalJson(array $payload): string
    {
        return json_encode(
            self::canonicalize($payload),
            JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
        );
    }

    private static function canonicalize(mixed $value): mixed
    {
        if (! is_array($value)) {
            return $value;
        }

        if (! array_is_list($value)) {
            ksort($value);
        }

        foreach ($value as $key => $item) {
            $value[$key] = self::canonicalize($item);
        }

        return $value;
    }

    /**
     * Keep the caller's column order and re-apply genuine negative numbers
     * that the sanitizer escaped because of the leading minus sign.
     *
     * @param  array<int, array<string, mixed>>  $original
     * @param  array<int, array<string, mixed>>  $sanitized
     * @return array<int, array<string, mixed>>
     */
    private function restoreOriginalShape(array $original, array $sanitized): array
    {
        $result = [];

        foreach ($original as $index => $row) {
            if (! is_array($row)) {
                $result[$index] = $row;

                continue;
            }

            $clean = is_array($sanitized[$index] ?? null) ? $sanitized[$index] : [];
            $ordered = [];

            foreach ($row as $key => $value) {
                $candidate = $clean[$key] ?? $value;

                if (is_string($candidate)
                    && is_string($value)
                    && $candidate === "'".$value
                    && preg_match('/^-\d+(?:\.\d+)?$/', $value) === 1) {
                    $candidate = $value;
                }

                $ordered[$key] = $candidate;
            }

            $result[$index] = $ordered;
        }

        return $result;
    }

    /**
     * @template T
     *
     * @param  callable():T  $callback
     * @return T|null
     */
    private function attempt(callable $callback): mixed
    {
        if (! $this->available()) {
            return null;
        }

        try {
            return $callback();
        } catch (Throwable $exception) {
            report($exception);

            return null;
        }
    }
}
