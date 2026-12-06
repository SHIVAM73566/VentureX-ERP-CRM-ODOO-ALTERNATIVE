<?php

namespace App\Services\Security;

use App\Models\AuditLog;
use App\Services\AuditLogger;

/**
 * Maps {@see AuditLog} rows to the Rust audit-ledger entry format.
 *
 * The same mapping is used by the writer ({@see AuditLogger})
 * and the verifier (`audit:verify`), so a single changed field always changes
 * the recomputed payload hash and breaks the chain.
 */
class AuditChain
{
    public function __construct(private readonly RustEngine $engine) {}

    public function available(): bool
    {
        return $this->engine->available();
    }

    /**
     * Build the unsigned entry the engine signs.
     *
     * `payload_hash` is recomputed from the persisted fields every time, so
     * tampering with `old_value`/`new_value`/`event`/... is detected even
     * though only the resulting hash and MAC are stored.
     *
     * @return array{id:int, timestamp:int, actor:string, action:string, entity:string, payload_hash:string}
     */
    public function unsignedEntry(AuditLog $log): array
    {
        $payload = RustEngine::auditPayload([
            'event' => $log->event,
            'module' => $log->module,
            'record_type' => $log->record_type,
            'record_id' => $log->record_id,
            'old' => $log->old_value,
            'new' => $log->new_value,
            'ip' => $log->ip,
            'user_agent' => $log->user_agent,
            'correlation_id' => $log->correlation_id,
        ]);

        return [
            'id' => (int) $log->getKey(),
            'timestamp' => $log->created_at?->getTimestamp() ?? 0,
            'actor' => $log->user_id !== null ? 'user:'.$log->user_id : 'system',
            'action' => (string) $log->event,
            'entity' => (string) $log->module,
            'payload_hash' => RustEngine::payloadHash($payload),
        ];
    }

    /**
     * Sign one entry against the supplied chain head.
     *
     * @return array<string, mixed>|null
     */
    public function seal(AuditLog $log, ?string $prevHash = null): ?array
    {
        return $this->engine->signAudit($this->unsignedEntry($log), $prevHash);
    }

    /**
     * Verify a set of already-sealed log rows.
     *
     * @param  iterable<int, AuditLog>  $logs
     * @return array<string, mixed>|null
     */
    public function verify(iterable $logs): ?array
    {
        $entries = [];

        foreach ($logs as $log) {
            $entries[] = [
                ...$this->unsignedEntry($log),
                'prev_hash' => $log->chain_prev_hash,
                'hash' => (string) $log->chain_hash,
                'mac' => (string) $log->chain_mac,
            ];
        }

        if ($entries === []) {
            return [
                'valid' => true,
                'length' => 0,
                'head_hash' => null,
                'reason' => null,
            ];
        }

        return $this->engine->verifyAudit($entries);
    }
}
