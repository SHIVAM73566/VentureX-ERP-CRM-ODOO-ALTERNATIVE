<?php

namespace App\Models\Warehouse;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'company_id', 'warehouse_id', 'checklist_type', 'items', 'score', 'status', 'notes', 'completed_by',
])]
class SafetyChecklist extends Model
{
    use BelongsToCompany;

    protected $table = 'safety_5s_checklists';

    protected function casts(): array
    {
        return ['items' => 'array'];
    }
}
