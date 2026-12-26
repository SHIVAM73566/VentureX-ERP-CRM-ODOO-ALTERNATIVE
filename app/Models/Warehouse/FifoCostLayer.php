<?php

namespace App\Models\Warehouse;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'company_id', 'warehouse_id', 'product_id', 'grn_id', 'inspection_item_id', 'bin_id',
    'item_name', 'grade', 'category', 'spec', 'receipt_date', 'original_receipt_date',
    'quantity_remaining', 'unit_cost', 'status',
])]
class FifoCostLayer extends Model
{
    use BelongsToCompany;

    protected function casts(): array
    {
        return [
            'receipt_date' => 'date',
            'original_receipt_date' => 'date',
            'quantity_remaining' => 'decimal:4',
            'unit_cost' => 'decimal:4',
        ];
    }
}
