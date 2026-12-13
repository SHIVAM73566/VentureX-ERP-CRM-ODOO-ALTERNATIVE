<?php

declare(strict_types=1);

namespace App\Sentinel\Governance;

use App\Sentinel\Sentinel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Throwable;

/**
 * Approval-gated queue for self-improvement proposals.
 *
 * The AI and the self-training job may only PROPOSE. A human approves, and
 * only then may a known, bounded change kind be applied. Unknown kinds are
 * never executed automatically.
 */
final class ProposalQueue
{
    public const APPLICABLE = ['rag_weight_batch'];

    public function __construct(private readonly Sentinel $sentinel) {}

    /**
     * @param  array<string, mixed>  $payload
     * @return array<string, mixed>
     */
    public function propose(
        string $kind,
        string $title,
        array $payload,
        string $rationale = '',
        int $riskScore = 10,
        ?string $requestedBy = null,
        ?string $tenantId = null,
    ): array {
        $kind = Str::limit(trim($kind), 40, '');
        if ($kind === '') {
            throw new InvalidArgumentException('A proposal kind is required.');
        }

        // One pending proposal per kind/title avoids queue spam on repeated runs.
        $existing = DB::table('sentinel_proposals')
            ->where('kind', $kind)
            ->where('title', Str::limit($title, 200, ''))
            ->where('status', 'pending')
            ->where('tenant_id', $tenantId)
            ->first();

        if ($existing !== null) {
            DB::table('sentinel_proposals')->where('id', $existing->id)->update([
                'payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
                'rationale' => $rationale,
                'risk_score' => max(0, min(100, $riskScore)),
                'updated_at' => now(),
            ]);

            return (array) DB::table('sentinel_proposals')->where('id', $existing->id)->first();
        }

        $ref = $this->reference();

        DB::table('sentinel_proposals')->insert([
            'proposal_ref' => $ref,
            'kind' => $kind,
            'status' => 'pending',
            'title' => Str::limit($title, 200, ''),
            'rationale' => $rationale,
            'payload' => json_encode($payload, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE),
            'risk_score' => max(0, min(100, $riskScore)),
            'requested_by' => $requestedBy ?? 'system',
            'tenant_id' => $tenantId,
            'created_at' => now(),
            'updated_at' => now(),
        ]);

        try {
            $this->sentinel->append('proposal', null, 10, ['self_improvement'], 'monitor', [
                'proposal_ref' => $ref,
                'kind' => $kind,
            ]);
        } catch (Throwable $e) {
            report($e);
        }

        return (array) DB::table('sentinel_proposals')->where('proposal_ref', $ref)->first();
    }

    public function approve(string $reference, string $decidedBy): bool
    {
        return DB::table('sentinel_proposals')
            ->where('proposal_ref', $reference)
            ->where('status', 'pending')
            ->update([
                'status' => 'approved',
                'decided_by' => Str::limit($decidedBy, 120, ''),
                'decided_at' => now(),
                'updated_at' => now(),
            ]) === 1;
    }

    public function reject(string $reference, string $decidedBy): bool
    {
        return DB::table('sentinel_proposals')
            ->where('proposal_ref', $reference)
            ->where('status', 'pending')
            ->update([
                'status' => 'rejected',
                'decided_by' => Str::limit($decidedBy, 120, ''),
                'decided_at' => now(),
                'updated_at' => now(),
            ]) === 1;
    }

    /**
     * Apply every approved, bounded proposal. Returns per-kind counts.
     *
     * @return array{applied:int, skipped:int, errors:string[]}
     */
    public function applyApproved(): array
    {
        $applied = 0;
        $skipped = 0;
        $errors = [];

        $rows = DB::table('sentinel_proposals')
            ->where('status', 'approved')
            ->whereNull('applied_at')
            ->orderBy('id')
            ->get();

        foreach ($rows as $row) {
            if (! in_array($row->kind, self::APPLICABLE, true)) {
                $skipped++;

                continue;
            }

            try {
                $payload = json_decode((string) $row->payload, true, 512, JSON_THROW_ON_ERROR);
                if (! is_array($payload)) {
                    throw new InvalidArgumentException('Proposal payload is not an object.');
                }

                $count = match ($row->kind) {
                    'rag_weight_batch' => $this->applyRagWeights($payload),
                    default => 0,
                };

                DB::table('sentinel_proposals')->where('id', $row->id)->update([
                    'status' => 'applied',
                    'applied_at' => now(),
                    'updated_at' => now(),
                ]);

                try {
                    $this->sentinel->append('proposal_applied', null, 10, ['self_improvement'], 'monitor', [
                        'proposal_ref' => $row->proposal_ref,
                        'kind' => $row->kind,
                        'changes' => $count,
                    ]);
                } catch (Throwable $e) {
                    report($e);
                }

                $applied++;
            } catch (Throwable $e) {
                $errors[] = $row->proposal_ref.': '.$e->getMessage();
            }
        }

        return ['applied' => $applied, 'skipped' => $skipped, 'errors' => $errors];
    }

    /** @return array<int, object> */
    public function pending(int $limit = 50, ?string $tenantId = null): array
    {
        return DB::table('sentinel_proposals')
            ->when($tenantId !== null, fn ($q) => $q->where('tenant_id', $tenantId))
            ->where('status', 'pending')
            ->orderByDesc('id')
            ->limit(max(1, min(200, $limit)))
            ->get()
            ->all();
    }

    /**
     * Apply bounded retrieval-weight changes. Rejects values outside the
     * configured envelope instead of silently clamping hostile input.
     *
     * @param  array<string, mixed>  $payload
     */
    private function applyRagWeights(array $payload): int
    {
        $pipelines = $payload['pipelines'] ?? null;
        if (! is_array($pipelines) || $pipelines === []) {
            throw new InvalidArgumentException('No pipeline updates in proposal.');
        }

        $min = (float) config('sentinel.self_training.min_weight', 0.25);
        $max = (float) config('sentinel.self_training.max_weight', 2.0);
        $changed = 0;

        DB::transaction(function () use ($pipelines, $min, $max, &$changed): void {
            foreach ($pipelines as $key => $update) {
                if (! is_array($update)) {
                    continue;
                }
                $weight = (float) ($update['weight'] ?? 0);
                $confidence = (float) ($update['confidence'] ?? 0);
                if ($weight < $min || $weight > $max || $confidence < 0 || $confidence > 1) {
                    throw new InvalidArgumentException("Out-of-range retrieval update for {$key}.");
                }

                $query = DB::table('rag_pipelines')->where('key', (string) $key);
                if (isset($update['company_id'])) {
                    $query->where('company_id', (int) $update['company_id']);
                }

                $changed += $query->update([
                    'weight' => $weight,
                    'confidence' => $confidence,
                    'last_trained_at' => now(),
                    'updated_at' => now(),
                ]);
            }
        });

        return $changed;
    }

    private function reference(): string
    {
        do {
            $ref = 'PRP-'.now()->format('Ymd').'-'.Str::upper(Str::random(6));
        } while (DB::table('sentinel_proposals')->where('proposal_ref', $ref)->exists());

        return $ref;
    }
}
