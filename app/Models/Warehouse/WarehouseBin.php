<?php

namespace App\Models\Warehouse;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'company_id', 'warehouse_id', 'zone', 'rack', 'bin', 'grade', 'category',
    'spec', 'capacity_units', 'status',
])]
class WarehouseBin extends Model
{
    use BelongsToCompany;

    public function label(): string
    {
        return strtoupper($this->zone).' > '.$this->rack.' > '.$this->bin;
    }
}
