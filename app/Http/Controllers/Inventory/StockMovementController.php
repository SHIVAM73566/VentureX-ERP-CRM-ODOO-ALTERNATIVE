<?php

namespace App\Http\Controllers\Inventory;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Models\StockMovement;
use App\Models\Warehouse;
use App\Services\AuditLogger;
use App\Services\CompanyContext;
use Illuminate\Http\RedirectResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\View\View;

class StockMovementController extends Controller
{
    public function index(Request $request): View
    {
        $this->authorize('viewAny', StockMovement::class);

        $movements = StockMovement::ofCompany()
            ->with('product', 'warehouse', 'createdBy')
            ->when($request->filled('q'), function ($q) use ($request) {
                $search = $request->string('q');
                $q->whereHas('product', fn ($p) => $p->where('name', 'like', "%{$search}%")->orWhere('sku', 'like', "%{$search}%"));
            })
            ->when($request->filled('type'), fn ($q) => $q->where('type', $request->string('type')))
            ->when($request->filled('warehouse_id'), fn ($q) => $q->where('warehouse_id', $request->integer('warehouse_id')))
            ->latest()
            ->paginate(15)
            ->withQueryString();

        $summary = [
            'total_in' => (float) StockMovement::ofCompany()->where('type', 'in')->sum('quantity'),
            'total_out' => (float) StockMovement::ofCompany()->where('type', 'out')->sum('quantity'),
            'products' => Product::ofCompany()->count(),
            'adjustments' => StockMovement::ofCompany()->where('type', 'adjustment')->count(),
        ];

        return view('inventory.stock.index', [
            'movements' => $movements,
            'summary' => $summary,
            'warehouses' => Warehouse::ofCompany()->orderBy('name')->get(),
        ]);
    }

    public function create(): View
    {
        $this->authorize('create', StockMovement::class);

        return view('inventory.stock.form', [
            'movement' => new StockMovement,
            'products' => Product::ofCompany()->where('status', 'active')->orderBy('name')->get(),
            'warehouses' => Warehouse::ofCompany()->where('status', 'active')->orderBy('name')->get(),
        ]);
    }

    public function store(Request $request): RedirectResponse
    {
        $this->authorize('create', StockMovement::class);

        $data = $request->validate($this->rules());

        $companyId = (int) CompanyContext::id();
        $base = [
            'company_id' => $companyId,
            'created_by' => auth()->id(),
            ...$data,
        ];

        if ($data['type'] === 'transfer') {
            // A transfer is a balanced pair of postings: it leaves the source
            // warehouse and arrives at the destination. Both rows are written
            // atomically and linked by a shared reference so it audits as one
            // action. StockService::balances() already sums in/out correctly.
            $movement = DB::transaction(function () use ($base, $data) {
                $out = StockMovement::create(array_merge($base, [
                    'type' => 'out',
                    'note' => $this->transferNote($data['note'] ?? null, 'out to', (int) $data['to_warehouse_id']),
                ]));

                $in = StockMovement::create(array_merge($base, [
                    'warehouse_id' => (int) $data['to_warehouse_id'],
                    'to_warehouse_id' => (int) $data['warehouse_id'],
                    'type' => 'in',
                    'note' => $this->transferNote($data['note'] ?? null, 'in from', (int) $data['warehouse_id']),
                ]));

                $referenceId = $out->id;
                $out->update(['reference_type' => StockMovement::class, 'reference_id' => $referenceId]);
                $in->update(['reference_type' => StockMovement::class, 'reference_id' => $referenceId]);

                return $out;
            });

            AuditLogger::log('transfer', 'stock_movements', $movement, null, [
                'product' => $movement->product?->name,
                'quantity' => $movement->quantity,
                'from_warehouse' => $movement->warehouse?->name,
                'to_warehouse' => $movement->toWarehouse?->name,
            ]);
        } else {
            $movement = StockMovement::create($base);

            AuditLogger::log('create', 'stock_movements', $movement, null, [
                'product' => $movement->product?->name,
                'type' => $movement->type,
                'quantity' => $movement->quantity,
                'warehouse' => $movement->warehouse?->name,
            ]);
        }

        return redirect()->route('inventory.stock.index')->with('success', 'Stock movement recorded.');
    }

    protected function rules(): array
    {
        return [
            'product_id' => ['required', CompanyContext::existsInCompany('products')],
            'warehouse_id' => ['required', CompanyContext::existsInCompany('warehouses')],
            'to_warehouse_id' => [
                'nullable',
                CompanyContext::existsInCompany('warehouses'),
                'required_if:type,transfer',
                'different:warehouse_id',
            ],
            'type' => ['required', 'in:in,out,transfer,adjustment'],
            'quantity' => ['required', 'numeric', 'min:0.0001'],
            'unit_cost' => ['nullable', 'numeric', 'min:0'],
            'note' => ['nullable', 'string', 'max:512'],
        ];
    }

    protected function transferNote(?string $note, string $direction, int $warehouseId): string
    {
        $suffix = sprintf('Transfer %s warehouse #%d', $direction, $warehouseId);

        return $note ? $note.' — '.$suffix : $suffix;
    }
}
