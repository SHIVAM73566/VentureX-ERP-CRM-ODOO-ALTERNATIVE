<?php

namespace App\Models\Warehouse;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'company_id', 'warehouse_id', 'grn_number', 'supplier_id', 'purchase_order_id',
    'received_date', 'vehicle_number', 'unloading_checklist', 'status', 'notes', 'created_by',
])]
class GoodsReceiptNote extends Model
{
    use BelongsToCompany;

    protected function casts(): array
    {
        return ['unloading_checklist' => 'array', 'received_date' => 'date'];
    }

    public function inspectionItems(): HasMany
    {
        return $this->hasMany(GrnInspectionItem::class, 'grn_id');
    }
}
