<x-layouts.app title="Unified Workspace" :breadcrumbs="[['label' => 'Workspace'], ['label' => 'Bitrix24 Suite']]">
    <div class="card">
        <h2 class="text-base font-bold text-ink-900 dark:text-ink-50">VentureX Unified Workspace (7 Modules)</h2>
        <p class="mt-1 text-sm text-ink-500 dark:text-ink-400">
            Omnichannel CRM, no-code Robots &amp; Triggers, Smart Process Automation, 5-view Tasks &amp; Projects,
            Activity Feed/Chat/Calendar/Drive, HR Attendance &amp; Time Tracking, and offline-safe AI CoPilot.
            All data stays tenant-scoped and is never wiped by plan changes.
        </p>
        <div class="mt-4 flex flex-wrap gap-2 text-xs">
            @foreach (['list', 'kanban', 'gantt', 'scrum', 'workload'] as $v)
                <a href="{{ route('workspace.index', ['view' => $v]) }}"
                   class="badge-{{ $activeView === $v ? 'blue' : 'gray' }}">{{ ucfirst($v) }} View</a>
            @endforeach
        </div>
    </div>

    <div class="mt-6 grid gap-6 lg:grid-cols-2">
        <div class="card">
            <h3 class="text-sm font-bold">1. Omnichannel Inbox &amp; Duplicate Detection</h3>
            <form method="POST" action="{{ route('workspace.store') }}" class="mt-3 space-y-2">
                @csrf <input type="hidden" name="action" value="ingest_message">
                <div class="grid gap-2 sm:grid-cols-2">
                    <label class="text-xs">Channel
                        <select name="channel" class="input mt-1 w-full">
                            @foreach (['web_form', 'whatsapp', 'email', 'instagram', 'facebook', 'voip'] as $ch)
                                <option value="{{ $ch }}">{{ strtoupper(str_replace('_', ' ', $ch)) }}</option>
                            @endforeach
                        </select>
                    </label>
                    <label class="text-xs">Contact Email<input name="contact_email" type="email" class="input mt-1 w-full"></label>
                </div>
                <label class="text-xs">Message<textarea name="body" required class="input mt-1 w-full"></textarea></label>
                <button class="btn-accent">Record Message</button>
            </form>
            <ul class="mt-3 space-y-1 text-xs text-ink-500">
                @forelse ($messages as $m)
                    <li>{{ strtoupper($m->channel) }} · {{ $m->contact_email ?? 'No email' }} · {{ Str::limit($m->body, 70) }}</li>
                @empty
                    <li>No channel messages yet.</li>
                @endforelse
            </ul>
        </div>

        <div class="card">
            <h3 class="text-sm font-bold">2. No-Code IFTTT Robots &amp; 3. Smart Process Automation</h3>
            <form method="POST" action="{{ route('workspace.store') }}" class="mt-3 space-y-2">
                @csrf <input type="hidden" name="action" value="create_robot">
                <label class="text-xs">Robot Name<input name="name" required class="input mt-1 w-full"></label>
                <div class="grid gap-2 sm:grid-cols-2">
                    <label class="text-xs">Trigger
                        <select name="trigger_event" class="input mt-1 w-full">
                            <option value="deal_stage_changed">Deal stage changed</option>
                            <option value="order_stage_changed">Order stage changed</option>
                        </select>
                    </label>
                    <label class="text-xs">Stage<input name="trigger_stage" value="qualified" required class="input mt-1 w-full"></label>
                </div>
                <label class="text-xs">Actions (comma-separated)<input name="actions" value="whatsapp_template,follow_up_task" required class="input mt-1 w-full"></label>
                <button class="btn-secondary">Save Robot</button>
            </form>
            <form method="POST" action="{{ route('workspace.store') }}" class="mt-3">
                @csrf <input type="hidden" name="action" value="seed_spa">
                <button class="btn-accent">Enable Vendor Onboarding / Warranty Claims / Customs Clearance SPA</button>
            </form>
            <ul class="mt-3 space-y-1 text-xs text-ink-500">
                @forelse ($spaDefinitions as $def)
                    <li>SPA: {{ $def->name }} ({{ implode(' → ', $def->stages) }})</li>
                @empty
                    <li>No SPA pipelines seeded yet.</li>
                @endforelse
                @foreach ($robots as $robot)
                    <li>Robot: {{ $robot->name }} — {{ $robot->trigger_stage }} → {{ implode(', ', array_map(fn ($a) => is_array($a) ? $a['type'] : $a, $robot->actions)) }}</li>
                @endforeach
            </ul>
        </div>

        <div class="card">
            <h3 class="text-sm font-bold">4. Five-View Tasks &amp; Projects ({{ $taskCount }} tasks)</h3>
            <form method="POST" action="{{ route('workspace.store') }}" class="mt-3 space-y-2">
                @csrf <input type="hidden" name="action" value="create_task">
                <label class="text-xs">Title<input name="title" required class="input mt-1 w-full"></label>
                <div class="grid gap-2 sm:grid-cols-3">
                    <label class="text-xs">Kanban Stage
                        <select name="kanban_stage" class="input mt-1 w-full"><option>To Do</option><option>In Progress</option><option>Done</option></select>
                    </label>
                    <label class="text-xs">Start<input name="start_date" type="date" class="input mt-1 w-full"></label>
                    <label class="text-xs">Due<input name="due_date" type="date" class="input mt-1 w-full"></label>
                </div>
                <div class="grid gap-2 sm:grid-cols-2">
                    <label class="text-xs">Linked Type
                        <select name="linked_type" class="input mt-1 w-full"><option value="">None</option><option value="deal">Deal</option><option value="order">Order</option><option value="ticket">Ticket</option></select>
                    </label>
                    <label class="text-xs">Linked ID<input name="linked_id" type="number" min="1" class="input mt-1 w-full"></label>
                </div>
                <button class="btn-accent">Create Task</button>
            </form>
            <div class="mt-3 space-y-1 text-xs text-ink-500">
                @foreach ($taskBoard['tasks'] ?? ($taskBoard['bars'] ?? []) as $task)
                    <li>#{{ $task['id'] }} {{ $task['title'] }} @isset($task['start']) ({{ $task['start'] }} → {{ $task['end'] }}) @endisset</li>
                @endforeach
                @foreach ($taskBoard['grouped'] ?? [] as $group)
                    @foreach ($group as $task)<li>[{{ $task->kanban_stage }}] {{ $task->title }}</li>@endforeach
                @endforeach
                @foreach ($taskBoard['by_assignee'] ?? [] as $bucket)
                    <li>Assignee {{ $bucket['assignee_id'] ?? 'Unassigned' }}: {{ $bucket['minutes'] }} min, {{ count($bucket['tasks']) }} tasks</li>
                @endforeach
            </div>
        </div>

        <div class="card">
            <h3 class="text-sm font-bold">5. Activity Feed, Chat, Calendar &amp; Company Drive</h3>
            <form method="POST" action="{{ route('workspace.store') }}" class="mt-3 space-y-2">
                @csrf <input type="hidden" name="action" value="post_feed">
                <label class="text-xs">Type
                    <select name="type" class="input mt-1 w-full"><option>announcement</option><option>poll</option><option>badge</option><option>post</option></select>
                </label>
                <label class="text-xs">Title<input name="title" required class="input mt-1 w-full"></label>
                <label class="text-xs">Poll options (comma-separated)<input name="options" class="input mt-1 w-full"></label>
                <button class="btn-secondary">Publish to Feed</button>
            </form>
            <ul class="mt-3 space-y-1 text-xs text-ink-500">
                @forelse ($feed as $item)
                    <li>{{ strtoupper($item->type) }}: {{ $item->title }}</li>
                @empty
                    <li>No feed items yet.</li>
                @endforelse
            </ul>
        </div>

        <div class="card">
            <h3 class="text-sm font-bold">6. HR Attendance, Time Logs, Expenses &amp; Org Chart</h3>
            <div class="mt-2 text-xs text-ink-500">
                Today: {{ $timeReport['entries'] }} entries · {{ $timeReport['total_minutes'] }} minutes · {{ $timeReport['pending_approval'] }} pending approval
            </div>
            <form method="POST" action="{{ route('workspace.store') }}" class="mt-3 space-y-2">
                @csrf <input type="hidden" name="action" value="clock_in">
                <label class="text-xs">Employee ID (optional)<input name="employee_id" type="number" min="1" class="input mt-1 w-full"></label>
                <button class="btn-accent">Clock In</button>
            </form>
            <ul class="mt-3 space-y-1 text-xs text-ink-500">
                @forelse ($orgChart as $person)
                    <li>{{ $person['name'] }} — {{ $person['job_title'] ?? 'Staff' }} (Manager #{{ $person['manager_id'] ?? 'none' }}, {{ $person['currency_code'] }} {{ $person['base_salary'] }})</li>
                @empty
                    <li>No employees yet.</li>
                @endforelse
            </ul>
        </div>

        <div class="card">
            <h3 class="text-sm font-bold">7. VentureX AI CoPilot (offline-safe, deterministic)</h3>
            <form method="POST" action="{{ route('workspace.store') }}" class="mt-3 space-y-2">
                @csrf <input type="hidden" name="action" value="draft_workflow">
                <label class="text-xs">Plain-English Workflow Rule
                    <textarea name="plain_text" rows="3" placeholder="When deal reaches qualified, send WhatsApp template and create a follow-up task" class="input mt-1 w-full"></textarea>
                </label>
                <button class="btn-accent">Draft IFTTT Robot</button>
            </form>
            <ul class="mt-3 space-y-1 text-xs text-ink-500">
                @forelse ($copilotDocs as $doc)
                    <li>{{ $doc->kind }}: {{ $doc->title }}</li>
                @empty
                    <li>No CoPilot drafts yet.</li>
                @endforelse
            </ul>
        </div>
    </div>

    <div class="mt-6 text-center text-xs text-ink-400">{{ config('plans.plg.viral_footer_text') }}</div>
</x-layouts.app>
