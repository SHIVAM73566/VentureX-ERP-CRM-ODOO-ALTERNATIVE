<?php

namespace App\Models\Warehouse;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'company_id', 'grn_id', 'product_id', 'item_name', 'grade', 'category', 'spec',
    'received_qty', 'accepted_qty', 'quarantined_qty', 'unit_cost', 'receipt_date',
    'defect_notes', 'inspected_by',
])]
class GrnInspectionItem extends Model
{
    use BelongsToCompany;

    protected function casts(): array
    {
        return [
            'received_qty' => 'decimal:4',
            'accepted_qty' => 'decimal:4',
            'quarantined_qty' => 'decimal:4',
            'unit_cost' => 'decimal:4',
            'receipt_date' => 'date',
        ];
    }
}
