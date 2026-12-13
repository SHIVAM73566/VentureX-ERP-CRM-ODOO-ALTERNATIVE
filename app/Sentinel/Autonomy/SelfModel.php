<?php

declare(strict_types=1);

namespace App\Sentinel\Autonomy;

use App\Jobs\SelfTrainingPipeline;
use App\Sentinel\Governance\AiEvaluator;
use App\Sentinel\Governance\IncidentManager;
use App\Sentinel\Governance\ProposalQueue;
use App\Sentinel\Sentinel;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Throwable;

/**
 * Bounded self-management for the VentureX brain.
 *
 * The eight verbs are real, auditable operations:
 *   understand  — observable state snapshot (no guesses)
 *   assess      — pass/warn/fail checks against policy thresholds
 *   plan        — prioritised remediations derived from failed checks
 *   decide      — selects only side-effect-free actions; everything else is
 *                 blocked behind human approval
 *   improve     — writes proposals, never applies them
 *   heal        — repairs safe, local invariants (keyring dir + chain head)
 *   protect     — reports guard posture; never disables auth or permissions
 *   train       — runs or proposes retrieval training, gated by approval
 *
 * Hard limits: no fine-tuning on confidential data, no permission bypass, no
 * auth changes, no privilege escalation and no unvalidated deployment.
 */
final class SelfModel
{
    public function __construct(
        private readonly Sentinel $sentinel,
        private readonly IncidentManager $incidents,
        private readonly ProposalQueue $proposals,
        private readonly AiEvaluator $evaluator,
    ) {}

    /** @return array<string, mixed> */
    public function understand(): array
    {
        $rag = $this->ragSnapshot();
        $ai = $this->safe(fn () => $this->evaluator->summary(24), [
            'quality' => 0.0, 'latency_ms' => 0.0, 'cost_usd' => 0.0, 'samples' => 0, 'blocked' => 0,
        ]);

        return [
            'identity' => [
                'product' => 'VentureX ERP & CRM',
                'version' => (string) (env('APP_VERSION') ?: config('app.version', '2.7.1')),
                'php' => PHP_VERSION,
                'laravel' => app()->version(),
                'environment' => app()->environment(),
            ],
            'sentinel' => $this->safe(fn () => $this->sentinel->status(), [
                'mode' => (string) config('sentinel.mode', 'monitor'),
                'enforcing' => false,
                'key_source' => 'unknown',
                'chain' => ['seq' => 0, 'hash' => ''],
                'last_24h' => ['events' => 0, 'critical' => 0, 'honeypot' => 0],
            ]),
            'governance' => [
                'open_incidents' => $this->safe(fn () => $this->incidents->openCount(), 0),
                'pending_proposals' => $this->safe(fn () => count($this->proposals->pending(200)), 0),
                'approval_required' => (bool) config('sentinel.self_training.approval_required', true),
            ],
            'ai' => $ai,
            'rag' => $rag,
            'storage' => [
                'key_path' => (string) config('sentinel.key_path'),
                'writable' => is_dir((string) config('sentinel.key_path')) && is_writable((string) config('sentinel.key_path')),
            ],
            'tenant' => [
                'attribute' => config('sentinel.tenant_attribute'),
                'companies' => $this->safe(fn () => (int) DB::table('companies')->count(), 0),
            ],
        ];
    }

    /**
     * @return array{status:string, checks:array<int, array{key:string, status:string, detail:string}>, generated_at:string}
     */
    public function assess(): array
    {
        $checks = [];
        $snapshot = $this->understand();

        $chain = $this->verifyChain();
        $checks[] = [
            'key' => 'chain_integrity',
            'status' => $chain['ok'] ? 'pass' : 'fail',
            'detail' => $chain['ok']
                ? "Chain verified to seq {$chain['seq']}."
                : 'Chain verification failed: '.($chain['error'] ?? 'unknown error').'.',
        ];

        $checks[] = [
            'key' => 'sentinel_mode',
            'status' => $snapshot['sentinel']['mode'] === 'enforce' ? 'pass' : 'warn',
            'detail' => $snapshot['sentinel']['mode'] === 'enforce'
                ? 'Sentinel is enforcing.'
                : 'Sentinel is in monitor mode; review false positives before enforcing.',
        ];

        $keySource = (string) ($snapshot['sentinel']['key_source'] ?? 'unknown');
        $checks[] = [
            'key' => 'keyring_source',
            'status' => $keySource === 'app_key_fallback' ? 'warn' : 'pass',
            'detail' => $keySource === 'app_key_fallback'
                ? 'Keys are derived from APP_KEY; configure a dedicated Sentinel keyring.'
                : "Keys are sourced from {$keySource}.",
        ];

        $checks[] = [
            'key' => 'approval_gate',
            'status' => $snapshot['governance']['approval_required'] ? 'pass' : 'fail',
            'detail' => $snapshot['governance']['approval_required']
                ? 'Self-training changes require human approval.'
                : 'Approval gate is disabled; autonomous mutation is not permitted.',
        ];

        $checks[] = [
            'key' => 'pending_proposals',
            'status' => $snapshot['governance']['pending_proposals'] === 0 ? 'pass' : 'warn',
            'detail' => $snapshot['governance']['pending_proposals'].' proposal(s) awaiting review.',
        ];

        $critical = $this->safe(fn () => (int) DB::table('sentinel_incidents')
            ->where('status', 'open')
            ->where('severity', 'critical')
            ->count(), 0);
        $checks[] = [
            'key' => 'open_incidents',
            'status' => $critical > 0 ? 'fail' : ($snapshot['governance']['open_incidents'] > 0 ? 'warn' : 'pass'),
            'detail' => $snapshot['governance']['open_incidents'].' open/contained incident(s); '.$critical.' critical.',
        ];

        $checks[] = [
            'key' => 'training_freshness',
            'status' => $this->trainingFreshness($snapshot['rag']),
            'detail' => $snapshot['rag']['last_trained_at'] === null
                ? 'Retrieval pipelines have never been trained.'
                : 'Last retrieval training: '.$snapshot['rag']['last_trained_at'],
        ];

        $qualityStatus = 'warn';
        if ($snapshot['ai']['samples'] > 0) {
            $qualityStatus = $snapshot['ai']['quality'] >= (float) config('sentinel.governance.ai_min_quality', 0.55) ? 'pass' : 'warn';
        }
        $checks[] = [
            'key' => 'ai_quality',
            'status' => $qualityStatus,
            'detail' => $snapshot['ai']['samples'].' sample(s); avg quality '.$snapshot['ai']['quality'].', avg latency '.$snapshot['ai']['latency_ms'].' ms.',
        ];

        $checks[] = [
            'key' => 'key_storage',
            'status' => $snapshot['storage']['writable'] ? 'pass' : 'warn',
            'detail' => $snapshot['storage']['writable']
                ? 'Sentinel key directory is present and writable.'
                : 'Sentinel key directory is missing or read-only; using a fallback.',
        ];

        $unattended = (bool) config('sentinel.agentic.allow_unattended', false);
        $checks[] = [
            'key' => 'agentic_gate',
            'status' => $unattended ? 'warn' : 'pass',
            'detail' => $unattended
                ? 'Unattended agentic runs are enabled; review rule risk and permissions.'
                : 'Unattended agentic runs are approval-gated; human-triggered runs are attributed.',
        ];

        $checks[] = [
            'key' => 'enterprise_dataset',
            'status' => $this->enterpriseStatus(),
            'detail' => $this->enterpriseDetail(),
        ];

        $statuses = array_column($checks, 'status');

        return [
            'status' => in_array('fail', $statuses, true) ? 'fail' : (in_array('warn', $statuses, true) ? 'warn' : 'pass'),
            'checks' => $checks,
            'generated_at' => now()->toIso8601String(),
        ];
    }

    /**
     * @return array<int, array{key:string, title:string, priority:string, requires_approval:bool, steps:string[]}>
     */
    public function plan(?array $assessment = null): array
    {
        $assessment ??= $this->assess();
        $actions = [];

        foreach ($assessment['checks'] as $check) {
            if ($check['status'] === 'pass') {
                continue;
            }

            $priority = $check['status'] === 'fail' ? 'high' : 'medium';

            $actions[] = match ($check['key']) {
                'chain_integrity' => [
                    'key' => 'investigate_chain',
                    'title' => 'Investigate Sentinel chain verification failure',
                    'priority' => 'critical',
                    'requires_approval' => true,
                    'steps' => ['Export signed events', 'Compare against the off-host checkpoint', 'Open a critical incident'],
                ],
                'sentinel_mode' => [
                    'key' => 'tune_enforcement',
                    'title' => 'Review detector false positives before enforcing',
                    'priority' => $priority,
                    'requires_approval' => true,
                    'steps' => ['Review monitor-mode events', 'Tune thresholds/allowlists', 'Switch SENTINEL_MODE=enforce'],
                ],
                'keyring_source' => [
                    'key' => 'configure_keyring',
                    'title' => 'Configure a dedicated Sentinel keyring',
                    'priority' => $priority,
                    'requires_approval' => true,
                    'steps' => ['Generate 32-byte keys', 'Set SENTINEL_AUDIT_KEYS/SENTINEL_VAULT_KEYS', 'Record the key versions off-host'],
                ],
                'approval_gate' => [
                    'key' => 'enforce_approval_gate',
                    'title' => 'Re-enable the AI approval gate',
                    'priority' => 'critical',
                    'requires_approval' => true,
                    'steps' => ['Set SENTINEL_SELF_TRAINING_APPROVAL=true', 'Verify the nightly job writes proposals only'],
                ],
                'pending_proposals' => [
                    'key' => 'review_proposals',
                    'title' => 'Review pending self-improvement proposals',
                    'priority' => $priority,
                    'requires_approval' => true,
                    'steps' => ['Open Security → Sentinel proposals', 'Approve or reject each proposal'],
                ],
                'open_incidents' => [
                    'key' => 'contain_incidents',
                    'title' => 'Contain or resolve open security incidents',
                    'priority' => 'critical',
                    'requires_approval' => true,
                    'steps' => ['Review incident evidence', 'Contain affected sessions', 'Record the resolution'],
                ],
                'training_freshness' => [
                    'key' => 'train_rag',
                    'title' => 'Refresh retrieval training',
                    'priority' => $priority,
                    'requires_approval' => true,
                    'steps' => ['Run rag:sync', 'Generate a weight proposal', 'Approve it after review'],
                ],
                'ai_quality' => [
                    'key' => 'review_ai_evaluations',
                    'title' => 'Review AI quality/cost/latency evaluations',
                    'priority' => $priority,
                    'requires_approval' => true,
                    'steps' => ['Inspect the evaluation table', 'Adjust provider routing or prompts', 'Re-run evaluation'],
                ],
                'key_storage' => [
                    'key' => 'fix_key_storage',
                    'title' => 'Fix Sentinel key storage permissions',
                    'priority' => $priority,
                    'requires_approval' => true,
                    'steps' => ['Create storage/app/private/sentinel', 'Restrict permissions to the service account'],
                ],
                'agentic_gate' => [
                    'key' => 'review_agentic_autonomy',
                    'title' => 'Review unattended agentic autonomy',
                    'priority' => $priority,
                    'requires_approval' => true,
                    'steps' => ['Inspect enabled agent rules', 'Confirm approvals and permissions', 'Disable SENTINEL_AGENT_ALLOW_UNATTENDED if unattended'],
                ],
                'enterprise_dataset' => [
                    'key' => 'import_enterprise_data',
                    'title' => 'Import the enterprise analytics dataset',
                    'priority' => $priority,
                    'requires_approval' => true,
                    'steps' => ['Generate the dataset', 'Run venturex:import-enterprise-data', 'Run the benchmark'],
                ],
                default => [
                    'key' => 'manual_review',
                    'title' => 'Manual review: '.$check['key'],
                    'priority' => $priority,
                    'requires_approval' => true,
                    'steps' => [$check['detail']],
                ],
            };
        }

        usort($actions, fn (array $a, array $b) => $this->priorityRank($a['priority']) <=> $this->priorityRank($b['priority']));

        return $actions;
    }

    /**
     * Select only actions that are safe to run without human approval.
     *
     * @param  array<int, array<string, mixed>>  $plan
     * @return array{approved:array<int, array<string, mixed>>, blocked:array<int, array<string, mixed>>}
     */
    public function decide(array $plan): array
    {
        $safe = ['refresh_snapshot', 'repair_chain_head'];
        $approved = [];
        $blocked = [];

        foreach ($plan as $action) {
            $isSafe = ($action['requires_approval'] ?? true) === false
                && in_array($action['key'] ?? '', $safe, true);

            if ($isSafe) {
                $approved[] = $action;
            } else {
                $blocked[] = $action;
            }
        }

        return ['approved' => $approved, 'blocked' => $blocked];
    }

    /**
     * Turn approval-gated plan items into reviewable proposals. Nothing is
     * applied here.
     *
     * @return array<int, array<string, mixed>>
     */
    public function improve(?array $plan = null): array
    {
        $plan ??= $this->plan();
        $created = [];

        foreach ($plan as $action) {
            if (($action['requires_approval'] ?? true) === false) {
                continue;
            }

            $created[] = $this->proposals->propose(
                'self_improvement',
                (string) $action['title'],
                $action,
                'Generated by the Sentinel self-assessment. Requires human approval before execution.',
                $this->riskForPriority((string) $action['priority']),
                'self_model',
            );
        }

        return $created;
    }

    /**
     * Repair only local invariants. Never applies proposals or changes auth.
     *
     * @return array{repaired:string[], findings:string[]}
     */
    public function heal(): array
    {
        $repaired = [];
        $findings = [];
        $path = (string) config('sentinel.key_path');

        try {
            if (! is_dir($path)) {
                @mkdir($path, 0700, true);
                $repaired[] = 'created key directory';
            }
            if (is_dir($path) && ! is_writable($path)) {
                $findings[] = 'key directory is not writable';
            }
        } catch (Throwable $e) {
            $findings[] = 'key directory check failed: '.$e->getMessage();
        }

        try {
            if (Schema::hasTable('sentinel_chain_head')) {
                $inserted = DB::table('sentinel_chain_head')->insertOrIgnore([
                    'id' => 1,
                    'seq' => 0,
                    'hash' => str_repeat('0', 64),
                ]);
                if ($inserted === 1) {
                    $repaired[] = 'restored chain head';
                }
            } else {
                $findings[] = 'sentinel tables are not migrated';
            }
        } catch (Throwable $e) {
            $findings[] = 'chain head check failed: '.$e->getMessage();
        }

        return ['repaired' => $repaired, 'findings' => $findings];
    }

    /**
     * @return array{mode:string, enforcing:bool, guard_enabled:bool, allowlist:int, recommendations:string[]}
     */
    public function protect(): array
    {
        $status = $this->safe(fn () => $this->sentinel->status(), []);
        $recommendations = [];

        if (($status['mode'] ?? 'monitor') !== 'enforce') {
            $recommendations[] = 'Sentinel is monitoring only; enforce after false-positive review.';
        }
        if (($status['key_source'] ?? '') === 'app_key_fallback') {
            $recommendations[] = 'Use a dedicated keyring instead of the APP_KEY fallback.';
        }
        if ((int) config('sentinel.ban_minutes', 15) < 5) {
            $recommendations[] = 'Containment ban window is very short; consider at least 15 minutes.';
        }

        return [
            'mode' => (string) ($status['mode'] ?? config('sentinel.mode')),
            'enforcing' => (bool) ($status['enforcing'] ?? false),
            'guard_enabled' => (bool) config('sentinel.enabled', true),
            'allowlist' => count((array) config('sentinel.allow_ips', [])),
            'recommendations' => $recommendations,
        ];
    }

    /**
     * @return array{status:string, detail:string}
     */
    public function train(): array
    {
        if ((bool) config('sentinel.self_training.approval_required', true)) {
            $proposal = $this->proposals->propose(
                'rag_training',
                'Run retrieval self-training and review weight changes',
                ['requested_at' => now()->toIso8601String()],
                'Self-training mutates retrieval weights, so it is approval-gated.',
                25,
                'self_model',
            );

            return ['status' => 'pending_approval', 'detail' => (string) $proposal['proposal_ref']];
        }

        SelfTrainingPipeline::dispatchSync();

        return ['status' => 'completed', 'detail' => 'Self-training executed under an explicitly disabled approval gate.'];
    }

    /** @return array{applied:int, skipped:int, errors:string[]} */
    public function applyApprovedImprovements(): array
    {
        return $this->proposals->applyApproved();
    }

    /** @return array{ok:bool, seq:int, hash:string, error:?string} */
    private function verifyChain(): array
    {
        try {
            if (! Schema::hasTable('sentinel_events')) {
                return ['ok' => false, 'seq' => 0, 'hash' => '', 'error' => 'sentinel_events table missing'];
            }

            return $this->sentinel->chain()->verify(
                DB::table('sentinel_events')->orderBy('seq')->lazy(1000),
            );
        } catch (Throwable $e) {
            return ['ok' => false, 'seq' => 0, 'hash' => '', 'error' => $e->getMessage()];
        }
    }

    /** @return array<string, mixed> */
    private function ragSnapshot(): array
    {
        try {
            $row = DB::table('rag_pipelines')
                ->selectRaw('count(*) as pipelines, avg(confidence) as confidence, max(last_trained_at) as last_trained_at')
                ->first();

            return [
                'pipelines' => (int) ($row->pipelines ?? 0),
                'avg_confidence' => round((float) ($row->confidence ?? 0), 4),
                'last_trained_at' => $row->last_trained_at ?? null,
            ];
        } catch (Throwable) {
            return ['pipelines' => 0, 'avg_confidence' => 0.0, 'last_trained_at' => null];
        }
    }

    /** @param  array<string, mixed>  $rag */
    private function trainingFreshness(array $rag): string
    {
        if (($rag['pipelines'] ?? 0) === 0) {
            return 'warn';
        }
        if (empty($rag['last_trained_at'])) {
            return 'warn';
        }

        $last = strtotime((string) $rag['last_trained_at']);

        return $last !== false && $last >= now()->subDays(7)->timestamp ? 'pass' : 'warn';
    }

    private function enterpriseStatus(): string
    {
        try {
            if (! Schema::hasTable('enterprise_customers')) {
                return 'warn';
            }

            return (int) DB::table('enterprise_customers')->count() > 0 ? 'pass' : 'warn';
        } catch (Throwable) {
            return 'warn';
        }
    }

    private function enterpriseDetail(): string
    {
        try {
            if (! Schema::hasTable('enterprise_customers')) {
                return 'Enterprise analytics tables are not migrated.';
            }

            return number_format((int) DB::table('enterprise_customers')->count()).' enterprise customer row(s) imported.';
        } catch (Throwable $e) {
            return 'Enterprise dataset check failed: '.$e->getMessage();
        }
    }

    private function priorityRank(string $priority): int
    {
        return match ($priority) {
            'critical' => 0,
            'high' => 1,
            'medium' => 2,
            default => 3,
        };
    }

    private function riskForPriority(string $priority): int
    {
        return match ($priority) {
            'critical' => 80,
            'high' => 55,
            'medium' => 30,
            default => 10,
        };
    }

    /**
     * @template T
     *
     * @param  callable():T  $callback
     * @param  T  $fallback
     * @return T
     */
    private function safe(callable $callback, mixed $fallback): mixed
    {
        try {
            return $callback();
        } catch (Throwable) {
            return $fallback;
        }
    }
}
