<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Sentinel\Autonomy\SelfModel;
use Illuminate\Console\Command;

final class SentinelSelfAuditCommand extends Command
{
    protected $signature = 'sentinel:self-audit
        {--json : Emit JSON}
        {--strict : Fail on warnings as well as failures}
        {--propose : Write approval-gated proposals for non-passing checks}
        {--heal : Repair safe local invariants}
        {--apply-approved : Apply approved, bounded proposals}';

    protected $description = 'Run the bounded self-assessment, planning and healing cycle';

    public function handle(SelfModel $model): int
    {
        $assessment = $model->assess();
        $plan = $model->plan($assessment);
        $decision = $model->decide($plan);

        $proposed = $this->option('propose') ? $model->improve($plan) : [];
        $healed = $this->option('heal') ? $model->heal() : null;
        $applied = $this->option('apply-approved') ? $model->applyApprovedImprovements() : null;

        $payload = [
            'assessment' => $assessment,
            'plan' => $plan,
            'decision' => $decision,
            'proposals_created' => count($proposed),
            'healing' => $healed,
            'applied' => $applied,
        ];

        if ($this->option('json')) {
            $this->line(json_encode($payload, JSON_PRETTY_PRINT));
        } else {
            $this->info('Sentinel self-assessment: '.strtoupper((string) $assessment['status']));
            $this->table(
                ['Check', 'Status', 'Detail'],
                array_map(fn (array $check): array => [$check['key'], $check['status'], $check['detail']], $assessment['checks']),
            );

            if ($plan !== []) {
                $this->info('Plan');
                $this->table(
                    ['Action', 'Priority', 'Approval', 'Title'],
                    array_map(fn (array $action): array => [
                        $action['key'],
                        $action['priority'],
                        $action['requires_approval'] ? 'required' : 'safe',
                        $action['title'],
                    ], $plan),
                );
            }

            if ($proposed !== []) {
                $this->info('Proposals created: '.count($proposed));
            }
            if ($healed !== null) {
                $this->info('Healing: '.(($healed['repaired'] ?? []) === [] ? 'nothing to repair' : implode(', ', $healed['repaired'])));
            }
            if ($applied !== null) {
                $this->info(sprintf('Applied %d approved proposal(s).', $applied['applied']));
            }
        }

        if ($assessment['status'] === 'fail') {
            return self::FAILURE;
        }

        if ($this->option('strict') && $assessment['status'] !== 'pass') {
            return self::FAILURE;
        }

        return self::SUCCESS;
    }
}
