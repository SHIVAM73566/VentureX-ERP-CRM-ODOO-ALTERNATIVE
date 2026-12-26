<?php

namespace App\Http\Controllers\Warehouse;

use App\Http\Controllers\Controller;
use App\Models\Warehouse\CycleCountReconciliation;
use App\Models\Warehouse\FifoCostLayer;
use App\Models\Warehouse\FifoPickList;
use App\Models\Warehouse\GoodsReceiptNote;
use App\Models\Warehouse\SafetyChecklist;
use App\Models\Warehouse\StockLedgerEntry;
use App\Models\Warehouse\WarehouseBin;
use App\Services\Warehouse\FifoWarehouseService;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Validation\ValidationException;
use Illuminate\View\View;

class WarehouseWorkflowController extends Controller
{
    public function __construct(private readonly FifoWarehouseService $warehouse) {}

    public function index(): View
    {
        return view('warehouse.workflows', [
            'bins' => WarehouseBin::ofCompany()->latest()->limit(25)->get(),
            'grns' => GoodsReceiptNote::ofCompany()->with('inspectionItems')->latest()->limit(10)->get(),
            'layers' => FifoCostLayer::ofCompany()->orderBy('original_receipt_date')->orderBy('id')->limit(30)->get(),
            'pickLists' => FifoPickList::ofCompany()->with('lines')->latest()->limit(10)->get(),
            'ledger' => StockLedgerEntry::ofCompany()->latest()->limit(30)->get(),
            'cycleCounts' => CycleCountReconciliation::ofCompany()->latest()->limit(10)->get(),
            'safety' => SafetyChecklist::ofCompany()->latest()->limit(10)->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $action = (string) $request->input('action', '');
        $data = $request->except(['_token', '_method', 'action']);

        $message = match ($action) {
            'create_bin' => $this->createBinAction($data),
            'receive_grn' => $this->receiveGrnAction($data),
            'inspect_grn' => $this->inspectGrnAction($data),
            'put_away' => $this->putAwayAction($data),
            'create_pick_list' => $this->createPickListAction($data),
            'record_return' => $this->recordReturnAction($data),
            'cycle_count' => $this->cycleCountAction($data),
            'safety_checklist' => $this->safetyAction($data),
            default => throw ValidationException::withMessages(['action' => 'Unknown warehouse action.']),
        };

        return redirect()->route('warehouse.workflows')->with('success', $message);
    }

    private function createBinAction(array $data): string
    {
        $bin = $this->warehouse->createBin($data);

        return 'Bin '.$bin->label().' created.';
    }

    private function receiveGrnAction(array $data): string
    {
        $items = is_array($data['items'] ?? null) ? $data['items'] : [];
        unset($data['items']);
        $checklist = [
            'ppe' => ! empty($data['ppe']),
            'vehicle_check' => ! empty($data['vehicle_check']),
            'seal_check' => ! empty($data['seal_check']),
            'count_confirmed' => ! empty($data['count_confirmed']),
        ];
        $data['unloading_checklist'] = $checklist;
        $grn = $this->warehouse->receiveGrn($data, $items);

        return 'GRN '.$grn->grn_number.' received into staging (no saleable stock yet).';
    }

    private function inspectGrnAction(array $data): string
    {
        $grn = GoodsReceiptNote::ofCompany()->findOrFail((int) ($data['grn_id'] ?? 0));
        $result = $this->warehouse->inspectGrn($grn, is_array($data['decisions'] ?? null) ? $data['decisions'] : []);

        return 'QC recorded for '.$result['grn']->grn_number.' (status: '.$result['grn']->status.').';
    }

    private function putAwayAction(array $data): string
    {
        $this->warehouse->putAway(
            FifoCostLayer::ofCompany()->findOrFail((int) ($data['cost_layer_id'] ?? 0)),
            WarehouseBin::ofCompany()->findOrFail((int) ($data['bin_id'] ?? 0))
        );

        return 'FIFO cost layer put away into segregated bin.';
    }

    private function createPickListAction(array $data): string
    {
        $pick = $this->warehouse->createPickList($data);

        return 'FIFO pick list '.$pick->pick_number.' created; cost of sale USD '.$pick->fifo_cost_total.'.';
    }

    private function recordReturnAction(array $data): string
    {
        $this->warehouse->recordReturn(
            FifoPickList::ofCompany()->findOrFail((int) ($data['pick_list_id'] ?? 0)),
            $data['quantity'] ?? 0
        );

        return 'Return restored to original receipt date and FIFO cost layer.';
    }

    private function cycleCountAction(array $data): string
    {
        $reconciliation = $this->warehouse->reconcileCycleCount($data);

        return 'Cycle count '.$reconciliation->status.'; variance '.$reconciliation->variance.'.';
    }

    private function safetyAction(array $data): string
    {
        $items = [];
        foreach ((array) ($data['items'] ?? []) as $label => $passed) {
            $items[] = ['label' => (string) $label, 'passed' => (bool) $passed];
        }
        $data['items'] = $items;
        $check = $this->warehouse->recordSafetyChecklist($data);

        return $check->checklist_type.' checklist score '.$check->score.'/10 ('.$check->status.').';
    }
}
