<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Http\Middleware\ApiProtection;
use App\Models\SecurityEvent;
use App\Sentinel\Autonomy\SelfModel;
use App\Sentinel\Governance\IncidentManager;
use App\Sentinel\Governance\ProposalQueue;
use App\Sentinel\Sentinel;
use App\Services\AuditLogger;
use App\Services\CompanyContext;
use App\Services\SecurityEventService;
use App\Services\SecurityStateService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Cache;
use Illuminate\View\View;
use Throwable;

class SecurityController extends Controller
{
    public function index(
        Sentinel $sentinel,
        SelfModel $selfModel,
        IncidentManager $incidents,
        ProposalQueue $proposals,
    ): View {
        $this->authorize('configure');

        $companyId = CompanyContext::id();

        $recentEvents = SecurityEvent::query()
            ->where('company_id', $companyId)
            ->with('user:id,name,email')
            ->latest()
            ->limit(20)
            ->get();

        $alerts = SecurityEvent::query()
            ->where('company_id', $companyId)
            ->whereIn('severity', ['high', 'critical'])
            ->where('created_at', '>=', now()->subHours(24))
            ->count();

        $sentinelStatus = $this->safely(fn () => $sentinel->status(), [
            'mode' => (string) config('sentinel.mode', 'monitor'),
            'enforcing' => false,
            'key_source' => 'unknown',
            'chain' => ['seq' => 0, 'hash' => ''],
            'last_24h' => ['events' => 0, 'critical' => 0, 'honeypot' => 0],
        ]);

        // Chain verification walks every event, so the dashboard uses a short
        // cache. `php artisan sentinel:self-audit` always runs it live.
        $assessment = $this->safely(fn () => Cache::remember(
            'sentinel:self_assessment',
            now()->addMinutes(5),
            fn () => $selfModel->assess(),
        ), ['status' => 'unknown', 'checks' => [], 'generated_at' => null]);

        return view('admin.security.index', [
            'score' => SecurityStateService::score(),
            'alerts' => $alerts,
            'lockdown' => SecurityStateService::lockdownEnabled(),
            'recentEvents' => $recentEvents,
            'blockedIps' => ApiProtection::blockedIps(),
            'sentinel' => $sentinelStatus,
            'assessment' => $assessment,
            'openIncidents' => $this->safely(fn () => $incidents->recent(10), []),
            'pendingProposals' => $this->safely(fn () => $proposals->pending(20), []),
        ]);
    }

    public function approveProposal(string $reference, ProposalQueue $proposals): RedirectResponse
    {
        $this->authorize('configure');
        abort_unless($proposals->approve($reference, (string) auth()->user()?->name), 404);

        AuditLogger::log('sentinel_proposal_approved', 'security', null, null, ['proposal' => $reference]);
        SecurityEventService::record(
            'security',
            'sentinel_proposal_approved',
            "Self-improvement proposal {$reference} approved by ".auth()->user()?->name,
            'medium',
        );

        return back()->with('success', "Proposal {$reference} approved.");
    }

    public function rejectProposal(Request $request, string $reference, ProposalQueue $proposals): RedirectResponse
    {
        $this->authorize('configure');
        abort_unless($proposals->reject($reference, (string) auth()->user()?->name), 404);

        AuditLogger::log('sentinel_proposal_rejected', 'security', null, null, [
            'proposal' => $reference,
            'reason' => $request->input('reason'),
        ]);
        SecurityEventService::record(
            'security',
            'sentinel_proposal_rejected',
            "Self-improvement proposal {$reference} rejected by ".auth()->user()?->name,
            'low',
        );

        return back()->with('success', "Proposal {$reference} rejected.");
    }

    public function containIncident(string $reference, IncidentManager $incidents): RedirectResponse
    {
        $this->authorize('configure');
        abort_unless($incidents->contain($reference), 404);

        AuditLogger::log('sentinel_incident_contained', 'security', null, null, ['incident' => $reference]);
        SecurityEventService::record(
            'security',
            'sentinel_incident_contained',
            "Incident {$reference} contained by ".auth()->user()?->name,
            'high',
        );

        return back()->with('success', "Incident {$reference} contained.");
    }

    public function resolveIncident(Request $request, string $reference, IncidentManager $incidents): RedirectResponse
    {
        $this->authorize('configure');

        $data = $request->validate(['summary' => ['nullable', 'string', 'max:2000']]);

        abort_unless($incidents->resolve($reference, $data['summary'] ?? null), 404);

        AuditLogger::log('sentinel_incident_resolved', 'security', null, null, ['incident' => $reference]);
        SecurityEventService::record(
            'security',
            'sentinel_incident_resolved',
            "Incident {$reference} resolved by ".auth()->user()?->name,
            'medium',
        );

        return back()->with('success', "Incident {$reference} resolved.");
    }

    public function events(Request $request): View
    {
        $this->authorize('configure');

        $companyId = CompanyContext::id();

        $events = SecurityEvent::query()
            ->where('company_id', $companyId)
            ->with('user:id,name,email')
            ->when($request->filled('severity'), fn ($q) => $q->where('severity', $request->string('severity')))
            ->when($request->filled('event'), fn ($q) => $q->where('event', $request->string('event')))
            ->latest()
            ->paginate(25)
            ->withQueryString();

        return view('admin.security.events', ['events' => $events]);
    }

    public function blockIp(Request $request): RedirectResponse
    {
        $this->authorize('configure');

        $data = $request->validate([
            'ip' => ['required', 'ip'],
            'reason' => ['nullable', 'string', 'max:255'],
        ]);

        $reason = $data['reason'] ?? 'Manual block';

        ApiProtection::blockIp($data['ip'], 60 * 24 * 30, [
            'reason' => $reason,
            'blocked_by' => auth()->id(),
            'blocked_by_name' => auth()->user()?->name,
        ]);

        AuditLogger::log('ip_blocked', 'security', null, null, ['ip' => $data['ip'], 'reason' => $reason]);
        SecurityEventService::record(
            'security',
            'ip_blocked',
            "IP {$data['ip']} blocked by ".auth()->user()->name,
            'high',
            null,
            null,
            ['ip' => $data['ip'], 'reason' => $reason]
        );

        return back()->with('success', "IP {$data['ip']} has been blocked for 30 days.");
    }

    public function unblockIp(Request $request): RedirectResponse
    {
        $this->authorize('configure');

        $data = $request->validate([
            'ip' => ['required', 'ip'],
        ]);

        ApiProtection::unblockIp($data['ip']);

        AuditLogger::log('ip_unblocked', 'security', null, null, ['ip' => $data['ip']]);
        SecurityEventService::record(
            'security',
            'ip_unblocked',
            "IP {$data['ip']} unblocked by ".auth()->user()->name,
            'medium',
            null,
            null,
            ['ip' => $data['ip']]
        );

        return back()->with('success', "IP {$data['ip']} has been unblocked.");
    }

    public function lockdown(Request $request): RedirectResponse
    {
        $this->authorize('configure');

        $active = (bool) $request->boolean('active');
        SecurityStateService::setLockdown($active, (int) CompanyContext::id());

        AuditLogger::log($active ? 'lockdown_activated' : 'lockdown_lifted', 'security');
        SecurityEventService::record(
            'system',
            $active ? 'lockdown_activated' : 'lockdown_lifted',
            $active ? 'Emergency lockdown activated' : 'Emergency lockdown lifted',
            $active ? 'high' : 'info',
        );

        return back()->with('success', $active ? 'Emergency lockdown is now ACTIVE.' : 'Emergency lockdown lifted.');
    }

    /**
     * The security dashboard must render even when the Sentinel keyring or a
     * governance table is unavailable, so every lookup degrades to a fallback.
     *
     * @template T
     *
     * @param  callable():T  $callback
     * @param  T  $fallback
     * @return T
     */
    private function safely(callable $callback, mixed $fallback): mixed
    {
        try {
            return $callback();
        } catch (Throwable $e) {
            report($e);

            return $fallback;
        }
    }
}
