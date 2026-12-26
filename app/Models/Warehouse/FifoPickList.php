<?php

namespace App\Models\Warehouse;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

#[Fillable([
    'company_id', 'warehouse_id', 'pick_number', 'reference_type', 'reference_id',
    'status', 'fifo_cost_total', 'created_by',
])]
class FifoPickList extends Model
{
    use BelongsToCompany;

    protected function casts(): array
    {
        return ['fifo_cost_total' => 'decimal:4'];
    }

    public function lines(): HasMany
    {
        return $this->hasMany(FifoPickListLine::class, 'pick_list_id');
    }
}
