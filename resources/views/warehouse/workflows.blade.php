<x-layouts.app title="Warehouse ERP Workflows" :breadcrumbs="[['label' => 'Inventory'], ['label' => 'Warehouse Workflows']]">
    <div class="card">
        <h2 class="text-base font-bold text-ink-900 dark:text-ink-50">Warehouse ERP — 5 Guided Workflows</h2>
        <p class="mt-1 text-sm text-ink-500 dark:text-ink-400">
            Rules follow <code>SKILL.md</code> (<code>venturex-warehouse-erp-architect</code>): unloading, GRN &amp; QC/quarantine,
            FIFO put-away / pick-lists / returns keeping the original receipt date, Zone &gt; Rack &gt; Bin segregation,
            real-time ledger and cycle counts, and 5S/PPE checklists. Nothing is ever silently deleted.
        </p>
    </div>

    <div class="mt-6 grid gap-6 lg:grid-cols-2">
        <div class="card">
            <h3 class="text-sm font-bold text-ink-900 dark:text-ink-50">1. Unloading → GRN (staging, no saleable stock)</h3>
            <form method="POST" action="{{ route('warehouse.store') }}" class="mt-3 space-y-3">
                @csrf
                <input type="hidden" name="action" value="receive_grn">
                <div class="grid gap-3 sm:grid-cols-2">
                    <label class="text-xs">GRN Number<input name="grn_number" required class="input mt-1 w-full"></label>
                    <label class="text-xs">Warehouse ID<input name="warehouse_id" type="number" min="1" required class="input mt-1 w-full"></label>
                    <label class="text-xs">Received Date<input name="received_date" type="date" value="{{ now()->toDateString() }}" required class="input mt-1 w-full"></label>
                    <label class="text-xs">Vehicle No.<input name="vehicle_number" class="input mt-1 w-full"></label>
                    <label class="text-xs">Item Name<input name="items[0][item_name]" placeholder="Steel Billet" required class="input mt-1 w-full"></label>
                    <label class="text-xs">Received Qty<input name="items[0][received_qty]" type="number" step="0.0001" min="0" required class="input mt-1 w-full"></label>
                    <label class="text-xs">Unit Cost (USD)<input name="items[0][unit_cost]" type="number" step="0.0001" min="0" value="0" class="input mt-1 w-full"></label>
                    <label class="text-xs">Grade<input name="items[0][grade]" value="A" class="input mt-1 w-full"></label>
                </div>
                <div class="flex flex-wrap gap-4 text-xs">
                    <label><input type="checkbox" name="ppe" value="1" required> PPE checked</label>
                    <label><input type="checkbox" name="vehicle_check" value="1" required> Vehicle checked</label>
                    <label><input type="checkbox" name="seal_check" value="1" required> Seal checked</label>
                    <label><input type="checkbox" name="count_confirmed" value="1" required> Count confirmed</label>
                </div>
                <button class="btn-accent">Create GRN</button>
            </form>
        </div>

        <div class="card">
            <h3 class="text-sm font-bold text-ink-900 dark:text-ink-50">2. QC Inspection (accepted + quarantined = received)</h3>
            @if ($grns->where('status', 'received')->isEmpty())
                <p class="mt-3 text-xs text-ink-500">No GRN awaiting QC.</p>
            @else
                @foreach ($grns->where('status', 'received') as $grn)
                    <form method="POST" action="{{ route('warehouse.store') }}" class="mt-3 space-y-3 border-t border-navy-200 pt-3">
                        @csrf
                        <input type="hidden" name="action" value="inspect_grn">
                        <input type="hidden" name="grn_id" value="{{ $grn->id }}">
                        <p class="text-xs font-semibold">{{ $grn->grn_number }} ({{ $grn->received_date->toDateString() }})</p>
                        @foreach ($grn->inspectionItems as $item)
                            <div class="grid gap-2 sm:grid-cols-3">
                                <span class="text-xs">{{ $item->item_name }} — received {{ $item->received_qty }}</span>
                                <label class="text-xs">Accepted<input name="decisions[{{ $item->id }}][accepted_qty]" type="number" step="0.0001" min="0" value="{{ $item->received_qty }}" class="input mt-1 w-full"></label>
                                <label class="text-xs">Quarantined<input name="decisions[{{ $item->id }}][quarantined_qty]" type="number" step="0.0001" min="0" value="0" class="input mt-1 w-full"></label>
                                <label class="text-xs sm:col-span-3">Defect notes (required if quarantined)<input name="decisions[{{ $item->id }}][defect_notes]" class="input mt-1 w-full"></label>
                            </div>
                        @endforeach
                        <button class="btn-secondary">Record QC</button>
                    </form>
                @endforeach
            @endif
        </div>

        <div class="card">
            <h3 class="text-sm font-bold text-ink-900 dark:text-ink-50">3. Zone &gt; Rack &gt; Bin &amp; FIFO pick-list</h3>
            <form method="POST" action="{{ route('warehouse.store') }}" class="mt-3 space-y-3">
                @csrf
                <input type="hidden" name="action" value="create_bin">
                <div class="grid gap-2 sm:grid-cols-4">
                    <label class="text-xs">Zone<input name="zone" required class="input mt-1 w-full"></label>
                    <label class="text-xs">Rack<input name="rack" required class="input mt-1 w-full"></label>
                    <label class="text-xs">Bin<input name="bin" required class="input mt-1 w-full"></label>
                    <label class="text-xs">Capacity<input name="capacity_units" type="number" min="0" required class="input mt-1 w-full"></label>
                    <label class="text-xs">Warehouse ID<input name="warehouse_id" type="number" min="1" required class="input mt-1 w-full"></label>
                    <label class="text-xs">Grade<input name="grade" value="A" class="input mt-1 w-full"></label>
                    <label class="text-xs">Category<input name="category" value="Billet" class="input mt-1 w-full"></label>
                    <label class="text-xs">Spec<input name="spec" value="12m" class="input mt-1 w-full"></label>
                </div>
                <button class="btn-secondary">Create Bin</button>
            </form>
            <form method="POST" action="{{ route('warehouse.store') }}" class="mt-4 space-y-3 border-t border-navy-200 pt-3">
                @csrf
                <input type="hidden" name="action" value="create_pick_list">
                <div class="grid gap-2 sm:grid-cols-3">
                    <label class="text-xs">Warehouse ID<input name="warehouse_id" type="number" min="1" required class="input mt-1 w-full"></label>
                    <label class="text-xs">Item Name<input name="item_name" required class="input mt-1 w-full"></label>
                    <label class="text-xs">Pick Qty<input name="quantity" type="number" step="0.0001" min="0.0001" required class="input mt-1 w-full"></label>
                </div>
                <button class="btn-accent">Generate FIFO Pick List</button>
            </form>
        </div>

        <div class="card">
            <h3 class="text-sm font-bold text-ink-900 dark:text-ink-50">4. Cycle Count &amp; 5. 5S/PPE Checklist</h3>
            <form method="POST" action="{{ route('warehouse.store') }}" class="mt-3 space-y-3">
                @csrf
                <input type="hidden" name="action" value="cycle_count">
                <div class="grid gap-2 sm:grid-cols-3">
                    <label class="text-xs">Warehouse ID<input name="warehouse_id" type="number" min="1" required class="input mt-1 w-full"></label>
                    <label class="text-xs">System Qty<input name="system_qty" type="number" step="0.0001" min="0" required class="input mt-1 w-full"></label>
                    <label class="text-xs">Counted Qty<input name="counted_qty" type="number" step="0.0001" min="0" required class="input mt-1 w-full"></label>
                </div>
                <label class="text-xs">Notes<input name="notes" class="input mt-1 w-full"></label>
                <button class="btn-secondary">Reconcile Cycle Count</button>
            </form>
            <form method="POST" action="{{ route('warehouse.store') }}" class="mt-4 space-y-3 border-t border-navy-200 pt-3">
                @csrf
                <input type="hidden" name="action" value="safety_checklist">
                <input type="hidden" name="checklist_type" value="PPE">
                <label class="text-xs">Warehouse ID<input name="warehouse_id" type="number" min="1" required class="input mt-1 w-full"></label>
                <div class="flex flex-wrap gap-3 text-xs">
                    <label><input type="checkbox" name="items[Helmet]" value="1"> Helmet</label>
                    <label><input type="checkbox" name="items[Steel-toe boots]" value="1"> Steel-toe boots</label>
                    <label><input type="checkbox" name="items[Hi-vis vest]" value="1"> Hi-vis vest</label>
                    <label><input type="checkbox" name="items[Gloves]" value="1"> Gloves</label>
                </div>
                <button class="btn-secondary">Save PPE Checklist</button>
            </form>
        </div>
    </div>

    <div class="card mt-6">
        <h3 class="text-sm font-bold text-ink-900 dark:text-ink-50">FIFO Cost Layers (oldest receipt date first)</h3>
        <div class="mt-3 overflow-x-auto">
            <table class="min-w-full text-xs">
                <thead><tr class="border-b border-navy-200 text-left text-ink-500"><th>ID</th><th>Item</th><th>Grade / Category / Spec</th><th>Original Receipt Date</th><th>Remaining</th><th>Unit Cost</th><th>Bin</th><th>Status</th></tr></thead>
                <tbody>
                    @forelse ($layers as $layer)
                        <tr class="border-b border-navy-100">
                            <td>#{{ $layer->id }}</td>
                            <td>{{ $layer->item_name }}</td>
                            <td>{{ $layer->grade }} / {{ $layer->category }} / {{ $layer->spec }}</td>
                            <td>{{ $layer->original_receipt_date?->toDateString() }}</td>
                            <td>{{ $layer->quantity_remaining }}</td>
                            <td>{{ $layer->unit_cost }}</td>
                            <td>{{ $layer->bin_id ? 'Bin #'.$layer->bin_id : '—' }}</td>
                            <td>{{ $layer->status }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="8" class="py-3 text-ink-500">No FIFO cost layers yet. Receive a GRN and record QC to create one.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>

    <div class="card mt-6">
        <h3 class="text-sm font-bold text-ink-900 dark:text-ink-50">Real-Time Stock Ledger (append-only)</h3>
        <div class="mt-3 overflow-x-auto">
            <table class="min-w-full text-xs">
                <thead><tr class="border-b border-navy-200 text-left text-ink-500"><th>Time</th><th>Movement</th><th>Delta</th><th>Balance After</th><th>Original Receipt Date</th><th>Reference</th></tr></thead>
                <tbody>
                    @forelse ($ledger as $entry)
                        <tr class="border-b border-navy-100">
                            <td>{{ $entry->created_at->format('Y-m-d H:i') }}</td>
                            <td>{{ $entry->movement_type }}</td>
                            <td>{{ $entry->quantity_delta }}</td>
                            <td>{{ $entry->balance_after }}</td>
                            <td>{{ $entry->original_receipt_date?->toDateString() ?? '—' }}</td>
                            <td>{{ $entry->reference_type }} #{{ $entry->reference_id }}</td>
                        </tr>
                    @empty
                        <tr><td colspan="6" class="py-3 text-ink-500">No ledger entries yet.</td></tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </div>
</x-layouts.app>
