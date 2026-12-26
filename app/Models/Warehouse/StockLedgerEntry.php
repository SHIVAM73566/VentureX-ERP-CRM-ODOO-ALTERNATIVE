<?php

namespace App\Models\Warehouse;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'company_id', 'warehouse_id', 'product_id', 'bin_id', 'cost_layer_id', 'movement_type',
    'quantity_delta', 'balance_after', 'original_receipt_date', 'reference_type',
    'reference_id', 'created_by',
])]
class StockLedgerEntry extends Model
{
    use BelongsToCompany;

    protected function casts(): array
    {
        return [
            'quantity_delta' => 'decimal:4',
            'balance_after' => 'decimal:4',
            'original_receipt_date' => 'date',
        ];
    }
}
