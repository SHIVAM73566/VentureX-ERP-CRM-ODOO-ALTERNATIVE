<?php

namespace App\Models\Workspace;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'company_id', 'employee_id', 'user_id', 'task_id', 'log_date', 'clock_in', 'clock_out',
    'minutes', 'report_type', 'approval_status', 'notes',
])]
class TimeLog extends Model
{
    use BelongsToCompany;

    protected $table = 'workspace_time_logs';

    protected function casts(): array
    {
        return ['log_date' => 'date', 'clock_in' => 'datetime', 'clock_out' => 'datetime'];
    }
}
