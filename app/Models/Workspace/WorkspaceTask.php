<?php

namespace App\Models\Workspace;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'company_id', 'project_id', 'sprint_id', 'title', 'description', 'status', 'kanban_stage',
    'start_date', 'due_date', 'depends_on_task_id', 'assignee_id', 'linked_type', 'linked_id',
    'estimate_minutes',
])]
class WorkspaceTask extends Model
{
    use BelongsToCompany;

    protected $table = 'workspace_tasks';

    protected function casts(): array
    {
        return ['start_date' => 'date', 'due_date' => 'date'];
    }
}
