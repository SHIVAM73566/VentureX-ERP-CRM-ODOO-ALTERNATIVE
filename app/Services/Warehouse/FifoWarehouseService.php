<?php

namespace App\Services\Warehouse;

use App\Models\Warehouse\CycleCountReconciliation;
use App\Models\Warehouse\FifoCostLayer;
use App\Models\Warehouse\FifoPickList;
use App\Models\Warehouse\FifoPickListLine;
use App\Models\Warehouse\GoodsReceiptNote;
use App\Models\Warehouse\GrnInspectionItem;
use App\Models\Warehouse\SafetyChecklist;
use App\Models\Warehouse\StockLedgerEntry;
use App\Models\Warehouse\WarehouseBin;
use App\Services\CompanyContext;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/**
 * Deterministic, tenant-scoped implementation of the 5 workflows in
 * SKILL.md (venturex-warehouse-erp-architect).
 *
 * All quantity/cost arithmetic uses bcmath scale 4. All reads and writes are
 * scoped to the current company and fail closed when no company is resolved.
 */
class FifoWarehouseService
{
    private const SCALE = 4;

    private function companyId(): int
    {
        $id = CompanyContext::id();
        abort_if($id === null, 403, 'No company context available.');

        return $id;
    }

    private function assertSameCompany($model, string $label): void
    {
        if ((int) $model->company_id !== $this->companyId()) {
            throw ValidationException::withMessages([$label => 'Cross-tenant record access is forbidden.']);
        }
    }

    private function num(mixed $value, string $field): string
    {
        if (! is_numeric($value) || (float) $value < 0) {
            throw ValidationException::withMessages([$field => 'Must be a non-negative number.']);
        }

        return bcadd((string) $value, '0', self::SCALE);
    }

    private function ledgerBalance(int $warehouseId, ?int $productId): string
    {
        $query = StockLedgerEntry::ofCompany()->where('warehouse_id', $warehouseId);
        if ($productId !== null) {
            $query->where('product_id', $productId);
        }

        return $query->get()->reduce(
            fn (string $carry, StockLedgerEntry $entry) => bcadd($carry, (string) $entry->quantity_delta, self::SCALE),
            '0.0000'
        );
    }

    public function createBin(array $data): WarehouseBin
    {
        $this->companyId();
        foreach (['zone', 'rack', 'bin'] as $field) {
            if (empty($data[$field]) || ! is_string($data[$field])) {
                throw ValidationException::withMessages([$field => 'Required.']);
            }
        }

        return WarehouseBin::create([
            'company_id' => $this->companyId(),
            'warehouse_id' => (int) $data['warehouse_id'],
            'zone' => strtoupper(trim($data['zone'])),
            'rack' => trim($data['rack']),
            'bin' => trim($data['bin']),
            'grade' => trim((string) ($data['grade'] ?? 'UNSPECIFIED')),
            'category' => trim((string) ($data['category'] ?? 'UNSPECIFIED')),
            'spec' => trim((string) ($data['spec'] ?? 'UNSPECIFIED')),
            'capacity_units' => $this->num($data['capacity_units'] ?? 0, 'capacity_units'),
            'status' => in_array($data['status'] ?? 'active', ['active', 'quarantine', 'blocked'], true)
                ? (string) ($data['status'] ?? 'active') : 'active',
        ]);
    }

    /** Workflow 1: unloading -> staging GRN (no saleable stock yet). */
    public function receiveGrn(array $data, array $items): GoodsReceiptNote
    {
        $companyId = $this->companyId();
        if (empty($data['grn_number']) || empty($data['received_date'])) {
            throw ValidationException::withMessages(['grn_number' => 'GRN number and received date are required.']);
        }

        $checklist = $data['unloading_checklist'] ?? [];
        foreach (['ppe', 'vehicle_check', 'seal_check', 'count_confirmed'] as $key) {
            if (empty($checklist[$key])) {
                throw ValidationException::withMessages(['unloading_checklist' => "Unloading check '{$key}' is required."]);
            }
        }
        if ($items === []) {
            throw ValidationException::withMessages(['items' => 'At least one received line is required.']);
        }

        return DB::transaction(function () use ($data, $items, $companyId, $checklist) {
            $grn = GoodsReceiptNote::create([
                'company_id' => $companyId,
                'warehouse_id' => (int) $data['warehouse_id'],
                'grn_number' => trim((string) $data['grn_number']),
                'supplier_id' => $data['supplier_id'] ?? null,
                'purchase_order_id' => $data['purchase_order_id'] ?? null,
                'received_date' => $data['received_date'],
                'vehicle_number' => $data['vehicle_number'] ?? null,
                'unloading_checklist' => $checklist,
                'status' => 'received',
                'notes' => $data['notes'] ?? null,
                'created_by' => auth()->id(),
            ]);

            foreach ($items as $item) {
                if (empty($item['item_name'])) {
                    throw ValidationException::withMessages(['items' => 'Every line needs an item_name.']);
                }
                GrnInspectionItem::create([
                    'company_id' => $companyId,
                    'grn_id' => $grn->id,
                    'product_id' => $item['product_id'] ?? null,
                    'item_name' => trim((string) $item['item_name']),
                    'grade' => $item['grade'] ?? 'UNSPECIFIED',
                    'category' => $item['category'] ?? 'UNSPECIFIED',
                    'spec' => $item['spec'] ?? 'UNSPECIFIED',
                    'received_qty' => $this->num($item['received_qty'] ?? 0, 'received_qty'),
                    'accepted_qty' => 0,
                    'quarantined_qty' => 0,
                    'unit_cost' => $this->num($item['unit_cost'] ?? 0, 'unit_cost'),
                    'receipt_date' => $grn->received_date,
                    'defect_notes' => null,
                ]);
            }

            return $grn;
        });
    }

    /**
     * Workflow 2: QC inspection with quarantine routing and cost-layer birth.
     *
     * @param  array<int,array{accepted_qty:mixed,quarantined_qty:mixed,defect_notes?:string}>  $decisions  keyed by inspection item id
     * @return array{grn:GoodsReceiptNote,layers:array<int,FifoCostLayer>}
     */
    public function inspectGrn(GoodsReceiptNote $grn, array $decisions): array
    {
        $this->assertSameCompany($grn, 'grn');
        if ($grn->status !== 'received') {
            throw ValidationException::withMessages(['grn' => 'GRN has already been inspected.']);
        }

        return DB::transaction(function () use ($grn, $decisions) {
            $companyId = $this->companyId();
            $layers = [];
            $totalAccepted = '0.0000';
            $totalQuarantined = '0.0000';

            foreach ($grn->inspectionItems as $item) {
                $decision = $decisions[$item->id] ?? null;
                if (! is_array($decision)) {
                    throw ValidationException::withMessages(['decisions' => 'Missing QC decision for line '.$item->id]);
                }
                $accepted = $this->num($decision['accepted_qty'] ?? 0, 'accepted_qty');
                $quarantined = $this->num($decision['quarantined_qty'] ?? 0, 'quarantined_qty');
                if (bccomp(bcadd($accepted, $quarantined, self::SCALE), (string) $item->received_qty, self::SCALE) !== 0) {
                    throw ValidationException::withMessages(['decisions' => 'Accepted + quarantined must equal received quantity.']);
                }
                if (bccomp($quarantined, '0', self::SCALE) > 0 && empty($decision['defect_notes'])) {
                    throw ValidationException::withMessages(['defect_notes' => 'Quarantined stock requires defect notes.']);
                }

                $item->update([
                    'accepted_qty' => $accepted,
                    'quarantined_qty' => $quarantined,
                    'defect_notes' => $decision['defect_notes'] ?? null,
                    'inspected_by' => auth()->id(),
                ]);

                $base = [
                    'company_id' => $companyId,
                    'warehouse_id' => $grn->warehouse_id,
                    'product_id' => $item->product_id,
                    'grn_id' => $grn->id,
                    'inspection_item_id' => $item->id,
                    'item_name' => $item->item_name,
                    'grade' => $item->grade,
                    'category' => $item->category,
                    'spec' => $item->spec,
                    'receipt_date' => $grn->received_date,
                    'original_receipt_date' => $grn->received_date,
                    'unit_cost' => $item->unit_cost,
                ];

                if (bccomp($accepted, '0', self::SCALE) > 0) {
                    $layers[] = $this->createLayerWithLedger($base + [
                        'quantity_remaining' => $accepted,
                        'status' => 'active',
                    ], 'receipt', $grn->id, 'goods_receipt_note');
                    $totalAccepted = bcadd($totalAccepted, $accepted, self::SCALE);
                }
                if (bccomp($quarantined, '0', self::SCALE) > 0) {
                    $layers[] = $this->createLayerWithLedger($base + [
                        'quantity_remaining' => $quarantined,
                        'status' => 'quarantine',
                    ], 'receipt', $grn->id, 'goods_receipt_note');
                    $totalQuarantined = bcadd($totalQuarantined, $quarantined, self::SCALE);
                }
            }

            $status = match (true) {
                bccomp($totalAccepted, '0', self::SCALE) > 0 && bccomp($totalQuarantined, '0', self::SCALE) > 0 => 'partial',
                bccomp($totalAccepted, '0', self::SCALE) > 0 => 'accepted',
                default => 'quarantined',
            };
            $grn->update(['status' => $status]);

            return ['grn' => $grn->fresh(), 'layers' => $layers];
        });
    }

    private function createLayerWithLedger(array $attributes, string $movementType, ?int $referenceId, ?string $referenceType): FifoCostLayer
    {
        $layer = FifoCostLayer::create($attributes);
        $balance = $this->ledgerBalance((int) $layer->warehouse_id, $layer->product_id ? (int) $layer->product_id : null);
        $newBalance = bcadd($balance, (string) $layer->quantity_remaining, self::SCALE);

        StockLedgerEntry::create([
            'company_id' => $layer->company_id,
            'warehouse_id' => $layer->warehouse_id,
            'product_id' => $layer->product_id,
            'bin_id' => $layer->bin_id,
            'cost_layer_id' => $layer->id,
            'movement_type' => $movementType,
            'quantity_delta' => $layer->quantity_remaining,
            'balance_after' => $newBalance,
            'original_receipt_date' => $layer->original_receipt_date,
            'reference_type' => $referenceType,
            'reference_id' => $referenceId,
            'created_by' => auth()->id(),
        ]);

        return $layer;
    }

    /** Workflow 3a: assign an active FIFO layer to a segregated bin. */
    public function putAway(FifoCostLayer $layer, WarehouseBin $bin): FifoCostLayer
    {
        $this->assertSameCompany($layer, 'cost_layer');
        $this->assertSameCompany($bin, 'bin');
        if ($layer->status !== 'active') {
            throw ValidationException::withMessages(['cost_layer' => 'Only accepted active stock can be put away.']);
        }
        if ($bin->status !== 'active' || (int) $bin->warehouse_id !== (int) $layer->warehouse_id) {
            throw ValidationException::withMessages(['bin' => 'Bin must be active in the same warehouse.']);
        }
        foreach (['grade', 'category', 'spec'] as $field) {
            if ($bin->{$field} !== $layer->{$field}) {
                throw ValidationException::withMessages([$field => 'Bin segregation mismatch: grade/category/spec must match.']);
            }
        }
        $usedInBin = FifoCostLayer::ofCompany()->where('bin_id', $bin->id)
            ->where('status', 'active')->get()
            ->sum(fn (FifoCostLayer $l) => (float) $l->quantity_remaining);
        if (bccomp(bcadd((string) $usedInBin, (string) $layer->quantity_remaining, self::SCALE), (string) $bin->capacity_units, self::SCALE) > 0) {
            throw ValidationException::withMessages(['bin' => 'Bin capacity exceeded.']);
        }

        return DB::transaction(function () use ($layer, $bin) {
            $layer->update(['bin_id' => $bin->id]);
            $balance = $this->ledgerBalance((int) $layer->warehouse_id, $layer->product_id ? (int) $layer->product_id : null);

            StockLedgerEntry::create([
                'company_id' => $layer->company_id,
                'warehouse_id' => $layer->warehouse_id,
                'product_id' => $layer->product_id,
                'bin_id' => $bin->id,
                'cost_layer_id' => $layer->id,
                'movement_type' => 'put_away',
                'quantity_delta' => '0.0000',
                'balance_after' => $balance,
                'original_receipt_date' => $layer->original_receipt_date,
                'reference_type' => 'warehouse_bin',
                'reference_id' => $bin->id,
                'created_by' => auth()->id(),
            ]);

            return $layer->fresh();
        });
    }

    /** Workflow 3b: FIFO-ordered pick list with exact cost-layer valuation. */
    public function createPickList(array $data): FifoPickList
    {
        $companyId = $this->companyId();
        $qty = $this->num($data['quantity'] ?? 0, 'quantity');
        if (bccomp($qty, '0', self::SCALE) <= 0) {
            throw ValidationException::withMessages(['quantity' => 'Pick quantity must be greater than zero.']);
        }
        $query = FifoCostLayer::ofCompany()
            ->where('warehouse_id', (int) $data['warehouse_id'])
            ->where('status', 'active')
            ->orderBy('original_receipt_date')
            ->orderBy('id');
        if (! empty($data['product_id'])) {
            $query->where('product_id', (int) $data['product_id']);
        } elseif (! empty($data['item_name'])) {
            $query->where('item_name', trim((string) $data['item_name']));
        } else {
            throw ValidationException::withMessages(['item_name' => 'Provide item_name or product_id.']);
        }

        $layers = $query->get();
        $available = $layers->reduce(fn (string $c, FifoCostLayer $l) => bcadd($c, (string) $l->quantity_remaining, self::SCALE), '0.0000');
        if (bccomp($available, $qty, self::SCALE) < 0) {
            throw ValidationException::withMessages(['quantity' => 'Insufficient FIFO stock available.']);
        }

        return DB::transaction(function () use ($data, $qty, $layers, $companyId) {
            $pickList = FifoPickList::create([
                'company_id' => $companyId,
                'warehouse_id' => (int) $data['warehouse_id'],
                'pick_number' => trim((string) ($data['pick_number'] ?? 'PICK-'.now()->format('YmdHis').'-'.random_int(100, 999))),
                'reference_type' => $data['reference_type'] ?? 'sales_order',
                'reference_id' => $data['reference_id'] ?? null,
                'status' => 'picked',
                'fifo_cost_total' => 0,
                'created_by' => auth()->id(),
            ]);

            $remaining = $qty;
            $costTotal = '0.0000';
            foreach ($layers as $layer) {
                if (bccomp($remaining, '0', self::SCALE) <= 0) {
                    break;
                }
                $take = bccomp((string) $layer->quantity_remaining, $remaining, self::SCALE) < 0
                    ? (string) $layer->quantity_remaining : $remaining;
                $left = bcsub((string) $layer->quantity_remaining, $take, self::SCALE);
                $layer->update([
                    'quantity_remaining' => $left,
                    'status' => bccomp($left, '0', self::SCALE) <= 0 ? 'depleted' : 'active',
                ]);
                FifoPickListLine::create([
                    'company_id' => $companyId,
                    'pick_list_id' => $pickList->id,
                    'cost_layer_id' => $layer->id,
                    'original_receipt_date' => $layer->original_receipt_date,
                    'quantity' => $take,
                    'unit_cost' => $layer->unit_cost,
                ]);
                $costTotal = bcadd($costTotal, bcmul($take, (string) $layer->unit_cost, self::SCALE), self::SCALE);

                $balance = $this->ledgerBalance((int) $layer->warehouse_id, $layer->product_id ? (int) $layer->product_id : null);
                $newBalance = bcsub($balance, $take, self::SCALE);
                if (bccomp($newBalance, '0', self::SCALE) < 0) {
                    throw ValidationException::withMessages(['quantity' => 'Ledger balance cannot go negative.']);
                }
                StockLedgerEntry::create([
                    'company_id' => $companyId,
                    'warehouse_id' => $layer->warehouse_id,
                    'product_id' => $layer->product_id,
                    'bin_id' => $layer->bin_id,
                    'cost_layer_id' => $layer->id,
                    'movement_type' => 'pick',
                    'quantity_delta' => bcmul($take, '-1', self::SCALE),
                    'balance_after' => $newBalance,
                    'original_receipt_date' => $layer->original_receipt_date,
                    'reference_type' => 'fifo_pick_list',
                    'reference_id' => $pickList->id,
                    'created_by' => auth()->id(),
                ]);
                $remaining = bcsub($remaining, $take, self::SCALE);
            }

            $pickList->update(['fifo_cost_total' => $costTotal]);

            return $pickList->fresh();
        });
    }

    /** Workflow 3c: customer return restores original receipt date and cost layer. */
    public function recordReturn(FifoPickList $pickList, float|string $quantity): FifoCostLayer
    {
        $this->assertSameCompany($pickList, 'pick_list');
        $qty = $this->num($quantity, 'quantity');
        $pickedTotal = $pickList->lines->reduce(fn (string $c, FifoPickListLine $l) => bcadd($c, (string) $l->quantity, self::SCALE), '0.0000');
        if (bccomp($qty, '0', self::SCALE) <= 0 || bccomp($qty, $pickedTotal, self::SCALE) > 0) {
            throw ValidationException::withMessages(['quantity' => 'Return quantity exceeds the original pick list.']);
        }

        return DB::transaction(function () use ($pickList, $qty) {
            $remaining = $qty;
            $lastLayer = null;
            foreach ($pickList->lines()->orderBy('original_receipt_date')->orderBy('id')->get() as $line) {
                if (bccomp($remaining, '0', self::SCALE) <= 0) {
                    break;
                }
                $restore = bccomp((string) $line->quantity, $remaining, self::SCALE) < 0
                    ? (string) $line->quantity : $remaining;
                $layer = FifoCostLayer::ofCompany()->findOrFail($line->cost_layer_id);
                // Preserve original_receipt_date and unit_cost verbatim.
                $layer->update([
                    'quantity_remaining' => bcadd((string) $layer->quantity_remaining, $restore, self::SCALE),
                    'status' => 'active',
                ]);
                $balance = $this->ledgerBalance((int) $layer->warehouse_id, $layer->product_id ? (int) $layer->product_id : null);
                StockLedgerEntry::create([
                    'company_id' => $layer->company_id,
                    'warehouse_id' => $layer->warehouse_id,
                    'product_id' => $layer->product_id,
                    'bin_id' => $layer->bin_id,
                    'cost_layer_id' => $layer->id,
                    'movement_type' => 'return',
                    'quantity_delta' => $restore,
                    'balance_after' => bcadd($balance, $restore, self::SCALE),
                    'original_receipt_date' => $layer->original_receipt_date,
                    'reference_type' => 'fifo_pick_list',
                    'reference_id' => $pickList->id,
                    'created_by' => auth()->id(),
                ]);
                $remaining = bcsub($remaining, $restore, self::SCALE);
                $lastLayer = $layer->fresh();
            }
            $pickList->update(['status' => 'returned']);

            return $lastLayer;
        });
    }

    /** Workflow 4: physical cycle-count reconciliation with append-only adjustment. */
    public function reconcileCycleCount(array $data): CycleCountReconciliation
    {
        $companyId = $this->companyId();
        $systemQty = $this->num($data['system_qty'] ?? 0, 'system_qty');
        $countedQty = $this->num($data['counted_qty'] ?? 0, 'counted_qty');
        $variance = bcsub($countedQty, $systemQty, self::SCALE);

        return DB::transaction(function () use ($data, $companyId, $systemQty, $countedQty, $variance) {
            $reconciliation = CycleCountReconciliation::create([
                'company_id' => $companyId,
                'warehouse_id' => (int) $data['warehouse_id'],
                'bin_id' => $data['bin_id'] ?? null,
                'product_id' => $data['product_id'] ?? null,
                'system_qty' => $systemQty,
                'counted_qty' => $countedQty,
                'variance' => $variance,
                'status' => bccomp($variance, '0', self::SCALE) === 0 ? 'matched' : 'reconciled',
                'notes' => $data['notes'] ?? null,
                'reconciled_by' => auth()->id(),
            ]);

            if (bccomp($variance, '0', self::SCALE) !== 0) {
                $layerQuery = FifoCostLayer::ofCompany()->where('warehouse_id', (int) $data['warehouse_id']);
                if (! empty($data['product_id'])) {
                    $layerQuery->where('product_id', (int) $data['product_id']);
                }
                $layer = $layerQuery->where('status', 'active')->orderBy('original_receipt_date')->orderBy('id')->first();

                if (bccomp($variance, '0', self::SCALE) < 0 && $layer) {
                    $consume = min(abs((float) $variance), (float) $layer->quantity_remaining);
                    $consumeStr = bcadd((string) $consume, '0', self::SCALE);
                    $left = bcsub((string) $layer->quantity_remaining, $consumeStr, self::SCALE);
                    $layer->update([
                        'quantity_remaining' => $left,
                        'status' => bccomp($left, '0', self::SCALE) <= 0 ? 'depleted' : 'active',
                    ]);
                    $delta = bcmul($consumeStr, '-1', self::SCALE);
                    $costLayerId = $layer->id;
                    $receiptDate = $layer->original_receipt_date;
                } else {
                    // Positive variance (or no active layer): create a clearly
                    // labelled excess layer at today's date, never rewriting history.
                    $delta = $variance;
                    $excess = FifoCostLayer::create([
                        'company_id' => $companyId,
                        'warehouse_id' => (int) $data['warehouse_id'],
                        'product_id' => $data['product_id'] ?? null,
                        'bin_id' => $data['bin_id'] ?? null,
                        'item_name' => 'CYCLE_COUNT_EXCESS',
                        'grade' => 'UNSPECIFIED',
                        'category' => 'UNSPECIFIED',
                        'spec' => 'UNSPECIFIED',
                        'receipt_date' => now()->toDateString(),
                        'original_receipt_date' => now()->toDateString(),
                        'quantity_remaining' => $delta,
                        'unit_cost' => $layer ? $layer->unit_cost : '0.0000',
                        'status' => 'active',
                    ]);
                    $costLayerId = $excess->id;
                    $receiptDate = $excess->original_receipt_date;
                }

                $balance = $this->ledgerBalance((int) $data['warehouse_id'], $data['product_id'] ? (int) $data['product_id'] : null);
                StockLedgerEntry::create([
                    'company_id' => $companyId,
                    'warehouse_id' => (int) $data['warehouse_id'],
                    'product_id' => $data['product_id'] ?? null,
                    'bin_id' => $data['bin_id'] ?? null,
                    'cost_layer_id' => $costLayerId,
                    'movement_type' => 'cycle_count_adjustment',
                    'quantity_delta' => $delta,
                    'balance_after' => bcadd($balance, $delta, self::SCALE),
                    'original_receipt_date' => $receiptDate,
                    'reference_type' => 'cycle_count_reconciliation',
                    'reference_id' => $reconciliation->id,
                    'created_by' => auth()->id(),
                ]);
            }

            return $reconciliation;
        });
    }

    /** Workflow 5: 5S / PPE checklist scoring (score < 8 requires supervisor review). */
    public function recordSafetyChecklist(array $data): SafetyChecklist
    {
        $companyId = $this->companyId();
        $type = strtoupper((string) ($data['checklist_type'] ?? ''));
        if (! in_array($type, ['5S', 'PPE'], true)) {
            throw ValidationException::withMessages(['checklist_type' => 'Must be 5S or PPE.']);
        }
        $items = is_array($data['items'] ?? null) ? $data['items'] : [];
        if ($items === []) {
            throw ValidationException::withMessages(['items' => 'At least one checklist item is required.']);
        }
        $passed = 0;
        foreach ($items as $item) {
            if (! empty($item['passed'])) {
                $passed++;
            }
        }
        $score = (int) round(($passed / count($items)) * 10);

        return SafetyChecklist::create([
            'company_id' => $companyId,
            'warehouse_id' => (int) $data['warehouse_id'],
            'checklist_type' => $type,
            'items' => $items,
            'score' => $score,
            'status' => $score >= 8 ? 'completed' : 'review_required',
            'notes' => $data['notes'] ?? null,
            'completed_by' => auth()->id(),
        ]);
    }
}
