<?php

namespace App\Services\Workspace;

use App\Models\Contact;
use App\Models\Customer;
use App\Models\Employee;
use App\Models\Lead;
use App\Models\Workspace\ActivityFeedItem;
use App\Models\Workspace\CalendarEvent;
use App\Models\Workspace\ChatMessage;
use App\Models\Workspace\ChatRoom;
use App\Models\Workspace\ContactMerge;
use App\Models\Workspace\CopilotDocument;
use App\Models\Workspace\DriveFile;
use App\Models\Workspace\ExpenseClaim;
use App\Models\Workspace\OmnichannelMessage;
use App\Models\Workspace\SpaDefinition;
use App\Models\Workspace\SpaEntity;
use App\Models\Workspace\TimeLog;
use App\Models\Workspace\WorkspacePipeline;
use App\Models\Workspace\WorkspaceProject;
use App\Models\Workspace\WorkspaceRobot;
use App\Models\Workspace\WorkspaceRobotRun;
use App\Models\Workspace\WorkspaceSprint;
use App\Models\Workspace\WorkspaceTask;
use App\Services\CompanyContext;
use Carbon\Carbon;
use Illuminate\Validation\ValidationException;

/**
 * Deterministic, offline-safe implementation of the 7 Bitrix24-equivalent
 * workspace modules. Every table is tenant-scoped via BelongsToCompany and
 * every method fails closed without a company context.
 */
class WorkspaceSuiteService
{
    private const CHANNELS = ['web_form', 'whatsapp', 'email', 'instagram', 'facebook', 'voip'];

    private const ACTIONS = [
        'whatsapp_template', 'email_template', 'follow_up_task', 'auto_quote_draft',
        'auto_invoice_draft', 'inventory_reservation', 'manager_approval',
    ];

    public function companyId(): int
    {
        $id = CompanyContext::id();
        abort_if($id === null, 403, 'No company context available.');

        return $id;
    }

    private function assertSameCompany($model, string $field): void
    {
        if ((int) $model->company_id !== $this->companyId()) {
            throw ValidationException::withMessages([$field => 'Cross-tenant record access is forbidden.']);
        }
    }

    // -----------------------------------------------------------------
    // Module 1: Omnichannel Contact Center & Unified CRM
    // -----------------------------------------------------------------

    public function ingestMessage(array $data): array
    {
        $channel = (string) ($data['channel'] ?? '');
        if (! in_array($channel, self::CHANNELS, true)) {
            throw ValidationException::withMessages(['channel' => 'Unsupported channel.']);
        }
        if (empty($data['body'])) {
            throw ValidationException::withMessages(['body' => 'Message body is required.']);
        }

        $email = isset($data['contact_email']) ? strtolower(trim((string) $data['contact_email'])) : null;
        $phone = isset($data['contact_phone']) ? trim((string) $data['contact_phone']) : null;
        $duplicates = [];

        if ($email) {
            foreach (Customer::ofCompany()->where('email', $email)->limit(5)->get() as $customer) {
                $duplicates[] = ['type' => 'customer', 'id' => $customer->id, 'label' => $customer->name, 'match' => 'email'];
            }
            foreach (Lead::ofCompany()->where('email', $email)->limit(5)->get() as $lead) {
                $duplicates[] = ['type' => 'lead', 'id' => $lead->id, 'label' => $lead->title ?? ('Lead #'.$lead->id), 'match' => 'email'];
            }
            foreach (Contact::ofCompany()->where('email', $email)->limit(5)->get() as $contact) {
                $duplicates[] = ['type' => 'contact', 'id' => $contact->id, 'label' => $contact->name, 'match' => 'email'];
            }
        }
        if ($phone && $duplicates === []) {
            foreach (Customer::ofCompany()->where('phone', $phone)->limit(5)->get() as $customer) {
                $duplicates[] = ['type' => 'customer', 'id' => $customer->id, 'label' => $customer->name, 'match' => 'phone'];
            }
        }

        $message = OmnichannelMessage::create([
            'company_id' => $this->companyId(),
            'channel' => $channel,
            'direction' => $data['direction'] ?? 'inbound',
            'external_ref' => $data['external_ref'] ?? null,
            'contact_email' => $email,
            'contact_phone' => $phone,
            'subject' => $data['subject'] ?? null,
            'body' => (string) $data['body'],
            'timeline_at' => $data['timeline_at'] ?? now(),
            'related_customer_id' => $data['related_customer_id'] ?? (($duplicates[0]['type'] ?? null) === 'customer' ? $duplicates[0]['id'] : null),
            'related_lead_id' => $data['related_lead_id'] ?? (($duplicates[0]['type'] ?? null) === 'lead' ? $duplicates[0]['id'] : null),
            'status' => $data['status'] ?? 'new',
        ]);

        return ['message' => $message, 'duplicate_suggestions' => $duplicates];
    }

    /** Non-destructive duplicate merge: logs the relationship, deletes nothing. */
    public function mergeDuplicate(array $data): ContactMerge
    {
        $source = (string) ($data['source_type'] ?? '');
        $target = (string) ($data['target_type'] ?? '');
        $sourceId = (int) ($data['source_id'] ?? 0);
        $targetId = (int) ($data['target_id'] ?? 0);
        if (! in_array($source, ['customer', 'contact', 'lead'], true) || ! in_array($target, ['customer', 'contact', 'lead'], true)) {
            throw ValidationException::withMessages(['source_type' => 'Invalid record type.']);
        }
        if ($sourceId <= 0 || $targetId <= 0 || ($source === $target && $sourceId === $targetId)) {
            throw ValidationException::withMessages(['source_id' => 'Source and target must be distinct valid records.']);
        }

        return ContactMerge::create([
            'company_id' => $this->companyId(),
            'source_type' => $source,
            'source_id' => $sourceId,
            'target_type' => $target,
            'target_id' => $targetId,
            'reason' => $data['reason'] ?? null,
            'created_by' => auth()->id(),
        ]);
    }

    public function createPipeline(array $data): WorkspacePipeline
    {
        $stages = is_array($data['stages'] ?? null) ? array_values(array_filter($data['stages'], 'is_string')) : [];
        if (empty($data['name']) || count($stages) < 2) {
            throw ValidationException::withMessages(['stages' => 'Pipeline name and at least two stages are required.']);
        }

        return WorkspacePipeline::create([
            'company_id' => $this->companyId(),
            'name' => trim((string) $data['name']),
            'kind' => in_array($data['kind'] ?? 'deal', ['deal', 'spa'], true) ? $data['kind'] : 'deal',
            'stages' => $stages,
            'is_default' => (bool) ($data['is_default'] ?? false),
        ]);
    }

    // -----------------------------------------------------------------
    // Module 2: No-Code IFTTT Robots & Triggers
    // -----------------------------------------------------------------

    public function createRobot(array $data): WorkspaceRobot
    {
        $event = (string) ($data['trigger_event'] ?? '');
        if (! in_array($event, ['deal_stage_changed', 'order_stage_changed'], true)) {
            throw ValidationException::withMessages(['trigger_event' => 'Unsupported trigger event.']);
        }
        $actions = is_array($data['actions'] ?? null) ? $data['actions'] : [];
        if (empty($data['name']) || empty($data['trigger_stage']) || $actions === []) {
            throw ValidationException::withMessages(['actions' => 'Name, trigger stage and at least one action are required.']);
        }
        foreach ($actions as $action) {
            $key = is_array($action) ? ($action['type'] ?? '') : (string) $action;
            if (! in_array($key, self::ACTIONS, true)) {
                throw ValidationException::withMessages(['actions' => 'Unsupported action: '.$key]);
            }
        }

        return WorkspaceRobot::create([
            'company_id' => $this->companyId(),
            'name' => trim((string) $data['name']),
            'trigger_event' => $event,
            'trigger_stage' => trim((string) $data['trigger_stage']),
            'conditions' => $data['conditions'] ?? null,
            'actions' => $actions,
            'enabled' => (bool) ($data['enabled'] ?? true),
        ]);
    }

    /** Fire matching robots deterministically; drafts/records only, no external sends. */
    public function fireEvent(string $event, string $stage, array $subject = []): array
    {
        $companyId = $this->companyId();
        $robots = WorkspaceRobot::ofCompany()
            ->where('trigger_event', $event)->where('trigger_stage', $stage)
            ->where('enabled', true)->orderBy('id')->get();

        $runs = [];
        foreach ($robots as $robot) {
            $taken = [];
            foreach ($robot->actions as $action) {
                $type = is_array($action) ? ($action['type'] ?? '') : (string) $action;
                $params = is_array($action) ? $action : [];
                $label = trim((string) ($subject['label'] ?? ('Record #'.($subject['id'] ?? 0))));

                $taken[] = match ($type) {
                    'whatsapp_template', 'email_template' => $this->draftChannelMessage(
                        $companyId, $type === 'whatsapp_template' ? 'whatsapp' : 'email',
                        (string) ($params['template'] ?? 'Follow-up regarding '.$label),
                        $subject
                    ),
                    'follow_up_task' => $this->createTask([
                        'title' => 'Follow up: '.$label,
                        'description' => 'Auto-created by robot '.$robot->name,
                        'status' => 'todo',
                        'linked_type' => $subject['type'] ?? 'deal',
                        'linked_id' => $subject['id'] ?? null,
                        'estimate_minutes' => (int) ($params['minutes'] ?? 15),
                    ])->id,
                    'auto_quote_draft', 'auto_invoice_draft', 'inventory_reservation', 'manager_approval' => $this->createDraftNotice($companyId, $type, $robot->name, $label, $subject),
                    default => null,
                };
            }
            $runs[] = WorkspaceRobotRun::create([
                'company_id' => $companyId,
                'robot_id' => $robot->id,
                'subject_type' => $subject['type'] ?? 'deal',
                'subject_id' => (int) ($subject['id'] ?? 0),
                'status' => 'completed',
                'actions_taken' => $taken,
            ]);
        }

        return $runs;
    }

    private function draftChannelMessage(int $companyId, string $channel, string $template, array $subject): array
    {
        $message = OmnichannelMessage::create([
            'company_id' => $companyId,
            'channel' => $channel,
            'direction' => 'outbound',
            'contact_email' => $subject['email'] ?? null,
            'contact_phone' => $subject['phone'] ?? null,
            'subject' => 'Template draft',
            'body' => $template,
            'timeline_at' => now(),
            'related_customer_id' => $subject['type'] === 'deal' ? ($subject['id'] ?? null) : null,
            'status' => 'draft',
        ]);

        return ['action' => $channel.'_template', 'status' => 'drafted', 'message_id' => $message->id];
    }

    private function createDraftNotice(int $companyId, string $type, string $robotName, string $label, array $subject): array
    {
        $feed = ActivityFeedItem::create([
            'company_id' => $companyId,
            'type' => 'announcement',
            'title' => ucwords(str_replace('_', ' ', $type)).': '.$label,
            'body' => 'Drafted by robot '.$robotName.' for '.($subject['type'] ?? 'record').' #'.($subject['id'] ?? 0).'. No external message sent.',
            'created_by' => auth()->id(),
        ]);

        return ['action' => $type, 'status' => 'drafted', 'feed_id' => $feed->id];
    }

    // -----------------------------------------------------------------
    // Module 3: Smart Process Automation (SPA)
    // -----------------------------------------------------------------

    public function seedDefaultSpaDefinitions(): array
    {
        $companyId = $this->companyId();
        $presets = [
            'vendor_onboarding' => [
                'name' => 'Vendor Onboarding',
                'stages' => ['Application', 'Documents & Compliance', 'Quality Audit', 'Approved'],
                'form_fields' => ['vendor_name', 'tax_id', 'country', 'certifications'],
            ],
            'warranty_claims' => [
                'name' => 'Warranty Claims',
                'stages' => ['Claim Filed', 'Inspection', 'Supplier Review', 'Resolved'],
                'form_fields' => ['invoice_number', 'serial_number', 'defect_description'],
            ],
            'customs_clearance' => [
                'name' => 'Import/Export Customs Clearance',
                'stages' => ['Documentation', 'Customs Filing', 'Duty Assessment', 'Released'],
                'form_fields' => ['shipment_id', 'hs_code', 'port_of_entry', 'invoice_value'],
            ],
        ];
        $created = [];
        foreach ($presets as $key => $preset) {
            $created[] = SpaDefinition::firstOrCreate(
                ['company_id' => $companyId, 'key' => $key],
                ['name' => $preset['name'], 'stages' => $preset['stages'], 'form_fields' => $preset['form_fields'], 'is_system' => true]
            );
        }

        return $created;
    }

    public function createSpaDefinition(array $data): SpaDefinition
    {
        $stages = is_array($data['stages'] ?? null) ? array_values(array_filter($data['stages'], 'is_string')) : [];
        if (empty($data['key']) || empty($data['name']) || count($stages) < 2) {
            throw ValidationException::withMessages(['stages' => 'Key, name and at least two stages are required.']);
        }

        return SpaDefinition::create([
            'company_id' => $this->companyId(),
            'key' => trim((string) $data['key']),
            'name' => trim((string) $data['name']),
            'stages' => $stages,
            'form_fields' => $data['form_fields'] ?? [],
            'is_system' => false,
        ]);
    }

    public function createSpaEntity(array $data): SpaEntity
    {
        $definition = SpaDefinition::ofCompany()->findOrFail((int) ($data['definition_id'] ?? 0));
        $stage = (string) ($data['stage'] ?? $definition->stages[0]);
        if (! in_array($stage, $definition->stages, true)) {
            throw ValidationException::withMessages(['stage' => 'Stage is not part of this SPA pipeline.']);
        }
        if (empty($data['title'])) {
            throw ValidationException::withMessages(['title' => 'Title is required.']);
        }

        return SpaEntity::create([
            'company_id' => $this->companyId(),
            'definition_id' => $definition->id,
            'title' => trim((string) $data['title']),
            'stage' => $stage,
            'payload' => $data['payload'] ?? [],
            'created_by' => auth()->id(),
        ]);
    }

    public function advanceSpaEntity(SpaEntity $entity, string $stage): SpaEntity
    {
        $this->assertSameCompany($entity, 'entity');
        $definition = SpaDefinition::ofCompany()->findOrFail($entity->definition_id);
        if (! in_array($stage, $definition->stages, true)) {
            throw ValidationException::withMessages(['stage' => 'Stage is not part of this SPA pipeline.']);
        }
        $entity->update(['stage' => $stage]);

        return $entity->fresh();
    }

    // -----------------------------------------------------------------
    // Module 4: Multi-View Tasks & Project Management
    // -----------------------------------------------------------------

    public function createProject(array $data): WorkspaceProject
    {
        if (empty($data['name'])) {
            throw ValidationException::withMessages(['name' => 'Project name is required.']);
        }

        return WorkspaceProject::create([
            'company_id' => $this->companyId(),
            'name' => trim((string) $data['name']),
            'status' => $data['status'] ?? 'active',
            'start_date' => $data['start_date'] ?? null,
            'due_date' => $data['due_date'] ?? null,
            'owner_id' => $data['owner_id'] ?? auth()->id(),
        ]);
    }

    public function createSprint(array $data): WorkspaceSprint
    {
        if (empty($data['project_id']) || empty($data['name']) || empty($data['starts_at']) || empty($data['ends_at'])) {
            throw ValidationException::withMessages(['name' => 'Project, name, start and end dates are required.']);
        }
        if (strtotime((string) $data['ends_at']) < strtotime((string) $data['starts_at'])) {
            throw ValidationException::withMessages(['ends_at' => 'Sprint must end after it starts.']);
        }

        return WorkspaceSprint::create([
            'company_id' => $this->companyId(),
            'project_id' => (int) $data['project_id'],
            'name' => trim((string) $data['name']),
            'starts_at' => $data['starts_at'],
            'ends_at' => $data['ends_at'],
            'status' => $data['status'] ?? 'planned',
        ]);
    }

    public function createTask(array $data): WorkspaceTask
    {
        if (empty($data['title'])) {
            throw ValidationException::withMessages(['title' => 'Task title is required.']);
        }
        $dependsOn = $data['depends_on_task_id'] ?? null;
        if ($dependsOn) {
            $parent = WorkspaceTask::ofCompany()->find((int) $dependsOn);
            if (! $parent) {
                throw ValidationException::withMessages(['depends_on_task_id' => 'Dependency must belong to this company.']);
            }
            if (! empty($data['start_date']) && $parent->due_date && strtotime((string) $data['start_date']) < strtotime((string) $parent->due_date)) {
                throw ValidationException::withMessages(['start_date' => 'Task cannot start before its dependency is due.']);
            }
        }

        return WorkspaceTask::create([
            'company_id' => $this->companyId(),
            'project_id' => $data['project_id'] ?? null,
            'sprint_id' => $data['sprint_id'] ?? null,
            'title' => trim((string) $data['title']),
            'description' => $data['description'] ?? null,
            'status' => in_array($data['status'] ?? 'todo', ['todo', 'in_progress', 'done'], true) ? ($data['status'] ?? 'todo') : 'todo',
            'kanban_stage' => $data['kanban_stage'] ?? 'To Do',
            'start_date' => $data['start_date'] ?? null,
            'due_date' => $data['due_date'] ?? null,
            'depends_on_task_id' => $dependsOn ? (int) $dependsOn : null,
            'assignee_id' => $data['assignee_id'] ?? null,
            'linked_type' => $data['linked_type'] ?? null,
            'linked_id' => $data['linked_id'] ?? null,
            'estimate_minutes' => max(0, (int) ($data['estimate_minutes'] ?? 0)),
        ]);
    }

    /** 5 synchronized views: list | kanban | gantt | scrum | workload. */
    public function tasksForView(string $view): array
    {
        $tasks = WorkspaceTask::ofCompany()->orderBy('due_date')->orderBy('id')->get();
        if (! in_array($view, ['list', 'kanban', 'gantt', 'scrum', 'workload'], true)) {
            throw ValidationException::withMessages(['view' => 'Unknown task view.']);
        }

        return match ($view) {
            'list' => ['view' => 'list', 'tasks' => $tasks->values()->all()],
            'kanban' => [
                'view' => 'kanban',
                'columns' => ['To Do', 'In Progress', 'Done'],
                'grouped' => $tasks->groupBy('kanban_stage')->map->values()->all(),
            ],
            'gantt' => [
                'view' => 'gantt',
                'bars' => $tasks->sortBy(fn (WorkspaceTask $t) => $t->start_date?->timestamp ?? 0)
                    ->map(fn (WorkspaceTask $t) => [
                        'id' => $t->id, 'title' => $t->title, 'start' => $t->start_date?->toDateString(),
                        'end' => $t->due_date?->toDateString(), 'depends_on' => $t->depends_on_task_id,
                    ])->values()->all(),
            ],
            'scrum' => [
                'view' => 'scrum',
                'sprints' => WorkspaceSprint::ofCompany()->orderBy('starts_at')->get()
                    ->map(fn (WorkspaceSprint $s) => [
                        'sprint' => $s, 'tasks' => $tasks->where('sprint_id', $s->id)->values()->all(),
                    ])->all(),
                'backlog' => $tasks->whereNull('sprint_id')->values()->all(),
            ],
            'workload' => [
                'view' => 'workload',
                'by_assignee' => $tasks->groupBy(fn (WorkspaceTask $t) => $t->assignee_id ?? 'unassigned')
                    ->map(fn ($group, $key) => [
                        'assignee_id' => $key === 'unassigned' ? null : (int) $key,
                        'minutes' => $group->sum('estimate_minutes'),
                        'tasks' => $group->values()->all(),
                    ])->values()->all(),
            ],
        };
    }

    // -----------------------------------------------------------------
    // Module 5: Internal Collaboration & Company Drive
    // -----------------------------------------------------------------

    public function postFeed(array $data): ActivityFeedItem
    {
        $type = (string) ($data['type'] ?? 'post');
        if (! in_array($type, ['announcement', 'poll', 'badge', 'post'], true)) {
            throw ValidationException::withMessages(['type' => 'Unsupported feed type.']);
        }
        $options = is_array($data['options'] ?? null) ? array_values(array_filter($data['options'], 'is_string')) : [];
        if ($type === 'poll' && count($options) < 2) {
            throw ValidationException::withMessages(['options' => 'Polls need at least two options.']);
        }
        if (empty($data['title'])) {
            throw ValidationException::withMessages(['title' => 'Title is required.']);
        }

        return ActivityFeedItem::create([
            'company_id' => $this->companyId(),
            'type' => $type,
            'title' => trim((string) $data['title']),
            'body' => $data['body'] ?? null,
            'options' => $options ?: null,
            'votes' => $options ? array_fill_keys($options, 0) : null,
            'created_by' => auth()->id(),
        ]);
    }

    public function votePoll(ActivityFeedItem $item, string $option): ActivityFeedItem
    {
        $this->assertSameCompany($item, 'poll');
        if ($item->type !== 'poll' || ! is_array($item->options) || ! in_array($option, $item->options, true)) {
            throw ValidationException::withMessages(['option' => 'Invalid poll option.']);
        }
        $votes = is_array($item->votes) ? $item->votes : array_fill_keys($item->options, 0);
        $votes[$option] = (int) ($votes[$option] ?? 0) + 1;
        $item->update(['votes' => $votes]);

        return $item->fresh();
    }

    public function createChatRoom(array $data): ChatRoom
    {
        $kind = $data['kind'] ?? 'group';
        if (! in_array($kind, ['direct', 'group'], true)) {
            throw ValidationException::withMessages(['kind' => 'Chat room must be direct or group.']);
        }
        $participants = is_array($data['participant_ids'] ?? null) ? array_values(array_unique(array_map('intval', $data['participant_ids']))) : [];
        if ($kind === 'direct' && count($participants) !== 2) {
            throw ValidationException::withMessages(['participant_ids' => 'Direct chat needs exactly two participants.']);
        }

        return ChatRoom::create([
            'company_id' => $this->companyId(),
            'name' => trim((string) ($data['name'] ?? ($kind === 'direct' ? 'Direct chat' : 'Group chat'))),
            'kind' => $kind,
            'participant_ids' => $participants ?: null,
            'webrtc_enabled' => (bool) ($data['webrtc_enabled'] ?? true),
        ]);
    }

    public function postChatMessage(ChatRoom $room, string $body): ChatMessage
    {
        $this->assertSameCompany($room, 'room');
        if (trim($body) === '') {
            throw ValidationException::withMessages(['body' => 'Message cannot be empty.']);
        }

        return ChatMessage::create([
            'company_id' => $this->companyId(),
            'room_id' => $room->id,
            'sender_id' => auth()->id(),
            'body' => trim($body),
        ]);
    }

    public function scheduleCalendarEvent(array $data): CalendarEvent
    {
        if (empty($data['title']) || empty($data['starts_at']) || empty($data['ends_at'])) {
            throw ValidationException::withMessages(['title' => 'Title, start and end are required.']);
        }
        if (strtotime((string) $data['ends_at']) <= strtotime((string) $data['starts_at'])) {
            throw ValidationException::withMessages(['ends_at' => 'Event must end after it starts.']);
        }

        return CalendarEvent::create([
            'company_id' => $this->companyId(),
            'title' => trim((string) $data['title']),
            'starts_at' => $data['starts_at'],
            'ends_at' => $data['ends_at'],
            'attendees' => $data['attendees'] ?? null,
            'location' => $data['location'] ?? null,
            'webrtc_room' => (bool) ($data['webrtc_room'] ?? false),
        ]);
    }

    /** Versioned document drive: uploading the same name increments version. */
    public function uploadDriveFile(array $data): DriveFile
    {
        if (empty($data['name'])) {
            throw ValidationException::withMessages(['name' => 'File name is required.']);
        }
        $folder = trim((string) ($data['folder'] ?? 'Shared'));
        $name = trim((string) $data['name']);
        $previous = DriveFile::ofCompany()->where('folder', $folder)->where('name', $name)
            ->orderByDesc('version')->first();

        return DriveFile::create([
            'company_id' => $this->companyId(),
            'folder' => $folder,
            'name' => $name,
            'version' => $previous ? ((int) $previous->version + 1) : 1,
            'mime_type' => $data['mime_type'] ?? null,
            'content_ref' => $data['content_ref'] ?? null,
            'sha256' => isset($data['content']) ? hash('sha256', (string) $data['content']) : null,
            'parent_file_id' => $previous?->id,
            'uploaded_by' => auth()->id(),
        ]);
    }

    // -----------------------------------------------------------------
    // Module 6: HR, Attendance & Time Tracking
    // -----------------------------------------------------------------

    public function clockIn(array $data): TimeLog
    {
        $employeeId = $data['employee_id'] ?? null;
        $userId = $data['user_id'] ?? auth()->id();
        $open = TimeLog::ofCompany()->whereNull('clock_out')
            ->when($employeeId, fn ($q) => $q->where('employee_id', (int) $employeeId))
            ->when(! $employeeId, fn ($q) => $q->where('user_id', (int) $userId))
            ->exists();
        if ($open) {
            throw ValidationException::withMessages(['clock_in' => 'An open clock-in session already exists.']);
        }

        return TimeLog::create([
            'company_id' => $this->companyId(),
            'employee_id' => $employeeId ? (int) $employeeId : null,
            'user_id' => $userId ? (int) $userId : null,
            'task_id' => $data['task_id'] ?? null,
            'log_date' => $data['log_date'] ?? (isset($data['clock_in']) ? substr((string) $data['clock_in'], 0, 10) : now()->toDateString()),
            'clock_in' => $data['clock_in'] ?? now(),
            'report_type' => 'daily',
            'approval_status' => 'pending',
            'notes' => $data['notes'] ?? null,
        ]);
    }

    public function clockOut(TimeLog $log, array $data = []): TimeLog
    {
        $this->assertSameCompany($log, 'time_log');
        if ($log->clock_out !== null) {
            throw ValidationException::withMessages(['clock_out' => 'Session already closed.']);
        }
        $out = $data['clock_out'] ?? now();
        $minutes = max(0, (int) round($log->clock_in->diffInMinutes($out, false)));
        $log->update(['clock_out' => $out, 'minutes' => $minutes]);

        return $log->fresh();
    }

    public function logTaskTime(array $data): TimeLog
    {
        $minutes = (int) ($data['minutes'] ?? 0);
        if ($minutes <= 0 || empty($data['task_id'])) {
            throw ValidationException::withMessages(['minutes' => 'Task and positive minutes are required.']);
        }
        $task = WorkspaceTask::ofCompany()->findOrFail((int) $data['task_id']);

        return TimeLog::create([
            'company_id' => $this->companyId(),
            'employee_id' => $data['employee_id'] ?? null,
            'user_id' => auth()->id(),
            'task_id' => $task->id,
            'log_date' => $data['log_date'] ?? now()->toDateString(),
            'minutes' => $minutes,
            'report_type' => $data['report_type'] ?? 'daily',
            'approval_status' => 'pending',
            'notes' => $data['notes'] ?? null,
        ]);
    }

    public function timeReport(string $period, ?string $date = null): array
    {
        if (! in_array($period, ['daily', 'weekly'], true)) {
            throw ValidationException::withMessages(['period' => 'Report period must be daily or weekly.']);
        }
        $anchor = $date ? Carbon::parse($date) : now();
        $start = $period === 'daily' ? $anchor->copy()->startOfDay() : $anchor->copy()->startOfWeek();
        $end = $period === 'daily' ? $anchor->copy()->endOfDay() : $anchor->copy()->endOfWeek();
        $logs = TimeLog::ofCompany()
            ->whereDate('log_date', '>=', $start->toDateString())
            ->whereDate('log_date', '<=', $end->toDateString())
            ->get();

        return [
            'period' => $period,
            'from' => $start->toDateString(),
            'to' => $end->toDateString(),
            'entries' => $logs->count(),
            'total_minutes' => (int) $logs->sum('minutes'),
            'pending_approval' => $logs->where('approval_status', 'pending')->count(),
        ];
    }

    public function submitExpenseClaim(array $data): ExpenseClaim
    {
        if (empty($data['description']) || (float) ($data['amount_usd'] ?? 0) <= 0) {
            throw ValidationException::withMessages(['amount_usd' => 'Description and positive amount are required.']);
        }

        return ExpenseClaim::create([
            'company_id' => $this->companyId(),
            'employee_id' => $data['employee_id'] ?? null,
            'amount_usd' => (float) $data['amount_usd'],
            'category' => $data['category'] ?? 'General',
            'description' => trim((string) $data['description']),
            'receipt_ref' => $data['receipt_ref'] ?? null,
            'status' => 'pending',
        ]);
    }

    public function approveExpenseClaim(ExpenseClaim $claim, string $decision): ExpenseClaim
    {
        $this->assertSameCompany($claim, 'claim');
        if (! in_array($decision, ['approved', 'rejected'], true)) {
            throw ValidationException::withMessages(['decision' => 'Decision must be approved or rejected.']);
        }
        $claim->update(['status' => $decision, 'approved_by' => auth()->id()]);

        return $claim->fresh();
    }

    /** Org chart linked to Employee.manager_id and base salary / payroll. */
    public function orgChart(): array
    {
        $employees = Employee::ofCompany()->orderBy('id')->get();

        return $employees->map(fn (Employee $e) => [
            'id' => $e->id,
            'name' => trim($e->first_name.' '.$e->last_name),
            'job_title' => $e->job_title,
            'manager_id' => $e->manager_id,
            'base_salary' => $e->base_salary,
            'currency_code' => $e->currency_code,
        ])->all();
    }

    // -----------------------------------------------------------------
    // Module 7: VentureX AI CoPilot (deterministic, offline-safe)
    // -----------------------------------------------------------------

    public function summarizeTranscript(string $transcript, array $meta = []): CopilotDocument
    {
        $sentences = array_values(array_filter(array_map('trim', preg_split('/(?<=[.!?])\s+/', trim($transcript)) ?: [])));
        $actions = array_values(array_filter($sentences, fn (string $s) => (bool) preg_match('/\b(will|follow up|send|confirm|schedule|approve)\b/i', $s)));
        $summary = implode(' ', array_slice($sentences, 0, 3));
        if ($summary === '') {
            $summary = 'No substantive transcript content provided.';
        }
        $output = "Summary: {$summary}\nAction items: ".($actions ? implode(' | ', array_slice($actions, 0, 5)) : 'None detected.');

        return CopilotDocument::create([
            'company_id' => $this->companyId(),
            'kind' => 'transcript_summary',
            'title' => (string) ($meta['title'] ?? 'Call transcript summary'),
            'input_text' => $transcript,
            'output_text' => $output,
            'linked_type' => $meta['linked_type'] ?? null,
            'linked_id' => $meta['linked_id'] ?? null,
            'created_by' => auth()->id(),
        ]);
    }

    public function autoFillCrm(string $text, array $meta = []): CopilotDocument
    {
        $email = preg_match('/[\w.+-]+@[\w.-]+\.[A-Za-z]{2,}/', $text, $m) ? $m[0] : null;
        $phone = preg_match('/\+?\d[\d\s-]{7,}\d/', $text, $p) ? trim($p[0]) : null;
        $budget = preg_match('/(?:USD|\$)\s?([\d,]+(?:\.\d{2})?)/i', $text, $b) ? (float) str_replace(',', '', $b[1]) : null;
        $fields = [
            'email' => $email, 'phone' => $phone, 'budget_usd' => $budget,
            'summary' => mb_substr(trim($text), 0, 240),
        ];
        $output = json_encode($fields, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);

        return CopilotDocument::create([
            'company_id' => $this->companyId(),
            'kind' => 'crm_autofill',
            'title' => (string) ($meta['title'] ?? 'CRM auto-fill draft'),
            'input_text' => $text,
            'output_text' => $output,
            'linked_type' => $meta['linked_type'] ?? null,
            'linked_id' => $meta['linked_id'] ?? null,
            'created_by' => auth()->id(),
        ]);
    }

    public function draftProposal(array $data): CopilotDocument
    {
        $customer = trim((string) ($data['customer_name'] ?? 'Valued Customer'));
        $scope = trim((string) ($data['scope'] ?? 'supply and delivery'));
        $amount = number_format((float) ($data['amount_usd'] ?? 0), 2);
        $output = "Proposal for {$customer}\nScope: {$scope}\nEstimated investment: USD {$amount}\n"
            ."Terms: 50% with order, 50% on delivery. All warranty and QC terms per the signed purchase order.\n"
            .(string) config('plans.plg.viral_footer_text');

        return CopilotDocument::create([
            'company_id' => $this->companyId(),
            'kind' => 'proposal',
            'title' => 'Sales proposal: '.$customer,
            'input_text' => json_encode($data, JSON_UNESCAPED_SLASHES),
            'output_text' => $output,
            'created_by' => auth()->id(),
        ]);
    }

    /** Plain-English rule -> no-code IFTTT robot. Deterministic keyword parser. */
    public function draftWorkflowRule(string $plainText, array $meta = []): WorkspaceRobot
    {
        $event = preg_match('/\border\b/i', $plainText) ? 'order_stage_changed' : 'deal_stage_changed';
        $stage = 'qualified';
        if (preg_match('/\b(?:reaches|at|on|when)\s+([A-Za-z][A-Za-z -]{1,40}?)(?:,|\.| and | then |$)/i', $plainText, $m)) {
            $stage = trim($m[1]);
        }
        $actions = [];
        $rules = [
            '/whatsapp/i' => 'whatsapp_template',
            '/email/i' => 'email_template',
            '/follow[- ]?up|task/i' => 'follow_up_task',
            '/quotation|quote/i' => 'auto_quote_draft',
            '/invoice/i' => 'auto_invoice_draft',
            '/reserv|inventory|stock/i' => 'inventory_reservation',
            '/approval|approve|manager/i' => 'manager_approval',
        ];
        foreach ($rules as $pattern => $action) {
            if (preg_match($pattern, $plainText)) {
                $actions[] = ['type' => $action];
            }
        }
        if ($actions === []) {
            $actions[] = ['type' => 'follow_up_task'];
        }

        $robot = $this->createRobot([
            'name' => (string) ($meta['name'] ?? 'CoPilot rule: '.mb_substr(trim($plainText), 0, 60)),
            'trigger_event' => $event,
            'trigger_stage' => $stage,
            'actions' => $actions,
        ]);
        CopilotDocument::create([
            'company_id' => $this->companyId(),
            'kind' => 'workflow_draft',
            'title' => 'Workflow rule: '.$robot->name,
            'input_text' => $plainText,
            'output_text' => json_encode([
                'trigger_event' => $event, 'trigger_stage' => $stage, 'actions' => $actions,
            ], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES),
            'linked_type' => 'workspace_robot',
            'linked_id' => $robot->id,
            'created_by' => auth()->id(),
        ]);

        return $robot;
    }
}
