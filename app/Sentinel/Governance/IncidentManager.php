<?php

declare(strict_types=1);

namespace App\Sentinel\Governance;

use App\Sentinel\Sentinel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Throwable;

/**
 * Builds a reviewable incident record for high-signal security events.
 *
 * Incidents are operational artefacts, not evidence: the signed chain event
 * remains the source of truth and is linked by `event_seq` when available.
 */
final class IncidentManager
{
    public function __construct(private readonly Sentinel $sentinel) {}

    /**
     * @param  array<string, scalar|null>  $metadata
     * @return array<string, mixed>
     */
    public function open(
        string $title,
        string $severity = 'medium',
        ?string $summary = null,
        array $metadata = [],
        ?string $tenantId = null,
    ): array {
        $severity = in_array($severity, ['low', 'medium', 'high', 'critical'], true) ? $severity : 'medium';
        $ref = $this->reference();

        DB::table('sentinel_incidents')->insert([
            'incident_ref' => $ref,
            'severity' => $severity,
            'status' => 'open',
            'title' => Str::limit($title, 200, ''),
            'summary' => $summary,
            'tenant_id' => $tenantId,
            'detected_at' => now(),
            'metadata' => $metadata === [] ? null : json_encode($metadata, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        try {
            $this->sentinel->append('incident', null, $this->severityScore($severity), [$severity], 'monitor', [
                'incident_ref' => $ref,
                'title' => Str::limit($title, 120, ''),
            ]);
        } catch (Throwable $e) {
            report($e);
        }

        return (array) DB::table('sentinel_incidents')->where('incident_ref', $ref)->first();
    }

    public function contain(string $reference): bool
    {
        return $this->transition($reference, ['open'], [
            'status' => 'contained',
            'contained_at' => now(),
            'updated_at' => now(),
        ]);
    }

    public function resolve(string $reference, ?string $resolution = null): bool
    {
        return $this->transition($reference, ['open', 'contained'], [
            'status' => 'resolved',
            'resolved_at' => now(),
            'summary' => $resolution,
            'updated_at' => now(),
        ]);
    }

    public function openCount(?string $tenantId = null): int
    {
        return (int) DB::table('sentinel_incidents')
            ->when($tenantId !== null, fn ($q) => $q->where('tenant_id', $tenantId))
            ->whereIn('status', ['open', 'contained'])
            ->count();
    }

    /** @return array<int, object> */
    public function recent(int $limit = 20, ?string $tenantId = null): array
    {
        return DB::table('sentinel_incidents')
            ->when($tenantId !== null, fn ($q) => $q->where('tenant_id', $tenantId))
            ->orderByDesc('id')
            ->limit(max(1, min(200, $limit)))
            ->get()
            ->all();
    }

    /** @param  string[]  $from */
    private function transition(string $reference, array $from, array $attributes): bool
    {
        return DB::table('sentinel_incidents')
            ->where('incident_ref', $reference)
            ->whereIn('status', $from)
            ->update($attributes) === 1;
    }

    private function reference(): string
    {
        do {
            $ref = 'INC-'.now()->format('Ymd').'-'.Str::upper(Str::random(6));
        } while (DB::table('sentinel_incidents')->where('incident_ref', $ref)->exists());

        return $ref;
    }

    private function severityScore(string $severity): int
    {
        return match ($severity) {
            'critical' => 95,
            'high' => 80,
            'medium' => 55,
            default => 30,
        };
    }
}
