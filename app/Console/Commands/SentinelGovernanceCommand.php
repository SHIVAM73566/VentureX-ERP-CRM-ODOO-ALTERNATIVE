<?php

declare(strict_types=1);

namespace App\Console\Commands;

use App\Sentinel\Governance\IncidentManager;
use App\Sentinel\Governance\ProposalQueue;
use Illuminate\Console\Command;
use Throwable;

final class SentinelGovernanceCommand extends Command
{
    protected $signature = 'sentinel:governance
        {action=list : list|open|contain|resolve|approve|reject|apply}
        {--ref= : Proposal or incident reference}
        {--by= : Operator identity recorded with approve/reject}
        {--title= : Incident title (open)}
        {--severity=medium : low|medium|high|critical (open)}
        {--summary= : Incident summary or resolution}
        {--json : Emit JSON}';

    protected $description = 'Review Sentinel incidents and approval-gated self-improvement proposals';

    public function handle(IncidentManager $incidents, ProposalQueue $proposals): int
    {
        $action = (string) $this->argument('action');
        $ref = (string) $this->option('ref');
        $by = trim((string) $this->option('by'));

        try {
            return match ($action) {
                'list' => $this->listAll($incidents, $proposals),
                'open' => $this->openIncident($incidents),
                'contain' => $this->flip($ref, fn () => $incidents->contain($ref), 'contained'),
                'resolve' => $this->flip($ref, fn () => $incidents->resolve($ref, $this->option('summary') ?: null), 'resolved'),
                'approve' => $this->decide($ref, $by, fn () => $proposals->approve($ref, $by), 'approved'),
                'reject' => $this->decide($ref, $by, fn () => $proposals->reject($ref, $by), 'rejected'),
                'apply' => $this->apply($proposals),
                default => $this->unknown($action),
            };
        } catch (Throwable $e) {
            $this->error($e->getMessage());

            return self::FAILURE;
        }
    }

    private function listAll(IncidentManager $incidents, ProposalQueue $proposals): int
    {
        $incidentRows = array_map(fn (object $row): array => [
            (string) $row->incident_ref,
            (string) $row->severity,
            (string) $row->status,
            (string) $row->title,
            (string) $row->detected_at,
        ], $incidents->recent(50));

        $proposalRows = array_map(fn (object $row): array => [
            (string) $row->proposal_ref,
            (string) $row->kind,
            (string) $row->status,
            (string) $row->title,
            (string) $row->created_at,
        ], $proposals->pending(50));

        if ($this->option('json')) {
            $this->line(json_encode([
                'incidents' => $incidentRows,
                'pending_proposals' => $proposalRows,
            ], JSON_PRETTY_PRINT));

            return self::SUCCESS;
        }

        $this->info('Incidents');
        $this->table(['Reference', 'Severity', 'Status', 'Title', 'Detected'], $incidentRows ?: [['—', '—', '—', 'None', '—']]);

        $this->info('Pending proposals');
        $this->table(['Reference', 'Kind', 'Status', 'Title', 'Created'], $proposalRows ?: [['—', '—', '—', 'None', '—']]);

        return self::SUCCESS;
    }

    private function openIncident(IncidentManager $incidents): int
    {
        $title = trim((string) $this->option('title'));
        if ($title === '') {
            $this->error('--title is required for open.');

            return self::FAILURE;
        }

        $incident = $incidents->open(
            $title,
            (string) $this->option('severity'),
            $this->option('summary') ?: null,
        );

        $this->info('Opened '.$incident['incident_ref'].' ('.$incident['severity'].').');

        return self::SUCCESS;
    }

    private function decide(string $ref, string $by, callable $callback, string $label): int
    {
        if ($ref === '' || $by === '') {
            $this->error('--ref and --by are required for '.$label.'.');

            return self::FAILURE;
        }

        return $this->flip($ref, $callback, $label);
    }

    private function flip(string $ref, callable $callback, string $label): int
    {
        if ($ref === '') {
            $this->error('--ref is required.');

            return self::FAILURE;
        }

        if (! $callback()) {
            $this->error('No pending record matched '.$ref.'.');

            return self::FAILURE;
        }

        $this->info(ucfirst($label).': '.$ref);

        return self::SUCCESS;
    }

    private function apply(ProposalQueue $proposals): int
    {
        $result = $proposals->applyApproved();

        if ($this->option('json')) {
            $this->line(json_encode($result, JSON_PRETTY_PRINT));
        } else {
            $this->info(sprintf(
                'Applied %d approved proposal(s); skipped %d non-applicable; %d error(s).',
                $result['applied'],
                $result['skipped'],
                count($result['errors']),
            ));
            foreach ($result['errors'] as $error) {
                $this->error($error);
            }
        }

        return $result['errors'] === [] ? self::SUCCESS : self::FAILURE;
    }

    private function unknown(string $action): int
    {
        $this->error('Unknown action "'.$action.'". Use list|open|contain|resolve|approve|reject|apply.');

        return self::FAILURE;
    }
}
