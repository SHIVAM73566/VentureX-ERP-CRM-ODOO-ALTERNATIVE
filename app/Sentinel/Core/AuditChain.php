<?php

declare(strict_types=1);

namespace App\Sentinel\Core;

use InvalidArgumentException;

/**
 * HMAC-SHA-256 hash chain.
 *
 * Tamper-evident only while the keys and any external checkpoints stay
 * protected. This chain is intentionally separate from the existing
 * Rust-backed business audit ledger.
 */
final class AuditChain
{
    public const GENESIS = '0000000000000000000000000000000000000000000000000000000000000000';

    /** @param  array<string, string>  $keys  version => raw key of at least 32 bytes */
    public function __construct(private array $keys, private string $current)
    {
        foreach ($keys as $key) {
            if (strlen($key) < 32) {
                throw new InvalidArgumentException('Audit keys must be at least 32 bytes.');
            }
        }
        if (! isset($keys[$current])) {
            throw new InvalidArgumentException('Current audit key version is not in the keyring.');
        }
    }

    /**
     * @return array{seq:int, prev_hash:string, key_version:string, payload:string, hash:string}
     */
    public function seal(int $seq, string $prevHash, string $payload): array
    {
        $record = [
            'seq' => $seq,
            'prev_hash' => $prevHash,
            'key_version' => $this->current,
            'payload' => $payload,
        ];
        $record['hash'] = $this->mac($record);

        return $record;
    }

    /**
     * @param  iterable<array<string, mixed>|object>  $records
     * @param  array{seq:int|string, hash:string}|null  $checkpoint
     * @return array{ok:bool, seq:int, hash:string, error:?string}
     */
    public function verify(iterable $records, ?array $checkpoint = null): array
    {
        $seq = 0;
        $hash = self::GENESIS;
        $checkpointSeen = $checkpoint === null || (int) $checkpoint['seq'] === 0;

        foreach ($records as $record) {
            $record = (array) $record;
            $error = match (true) {
                ! isset($record['seq'], $record['prev_hash'], $record['key_version'], $record['payload'], $record['hash']) => 'malformed record',
                (int) $record['seq'] !== $seq + 1 => 'sequence gap or reorder',
                ! hash_equals($hash, (string) $record['prev_hash']) => 'previous hash mismatch',
                ! isset($this->keys[$record['key_version']]) => 'unknown key version',
                ! hash_equals($this->mac($record), (string) $record['hash']) => 'record was modified',
                default => null,
            };

            if ($error !== null) {
                return ['ok' => false, 'seq' => $seq + 1, 'hash' => $hash, 'error' => $error];
            }

            $seq++;
            $hash = (string) $record['hash'];

            if ($checkpoint !== null && $seq === (int) $checkpoint['seq']) {
                if (! hash_equals((string) $checkpoint['hash'], $hash)) {
                    return ['ok' => false, 'seq' => $seq, 'hash' => $hash, 'error' => 'checkpoint mismatch'];
                }
                $checkpointSeen = true;
            }
        }

        return [
            'ok' => $checkpointSeen,
            'seq' => $seq,
            'hash' => $hash,
            'error' => $checkpointSeen ? null : 'log truncated before checkpoint',
        ];
    }

    /** @param  array<string, mixed>  $record */
    private function mac(array $record): string
    {
        $data = json_encode(
            [(int) $record['seq'], $record['prev_hash'], $record['key_version'], $record['payload']],
            JSON_THROW_ON_ERROR,
        );

        return hash_hmac('sha256', $data, $this->keys[$record['key_version']]);
    }
}
