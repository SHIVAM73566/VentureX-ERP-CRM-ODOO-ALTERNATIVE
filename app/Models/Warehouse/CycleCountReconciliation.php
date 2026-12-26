<?php

namespace App\Models\Warehouse;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'company_id', 'warehouse_id', 'bin_id', 'product_id', 'system_qty', 'counted_qty',
    'variance', 'status', 'notes', 'reconciled_by',
])]
class CycleCountReconciliation extends Model
{
    use BelongsToCompany;

    protected function casts(): array
    {
        return ['system_qty' => 'decimal:4', 'counted_qty' => 'decimal:4', 'variance' => 'decimal:4'];
    }
}
