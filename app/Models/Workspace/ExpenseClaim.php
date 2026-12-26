<?php

namespace App\Models\Workspace;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'company_id', 'employee_id', 'amount_usd', 'category', 'description',
    'receipt_ref', 'status', 'approved_by',
])]
class ExpenseClaim extends Model
{
    use BelongsToCompany;

    protected $table = 'workspace_expense_claims';

    protected function casts(): array
    {
        return ['amount_usd' => 'decimal:2'];
    }
}
