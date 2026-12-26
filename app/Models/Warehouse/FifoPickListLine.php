<?php

namespace App\Models\Warehouse;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'company_id', 'pick_list_id', 'cost_layer_id', 'original_receipt_date', 'quantity', 'unit_cost',
])]
class FifoPickListLine extends Model
{
    use BelongsToCompany;

    protected function casts(): array
    {
        return ['original_receipt_date' => 'date', 'quantity' => 'decimal:4', 'unit_cost' => 'decimal:4'];
    }
}
