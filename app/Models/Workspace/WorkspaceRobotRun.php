<?php

namespace App\Models\Workspace;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['company_id', 'robot_id', 'subject_type', 'subject_id', 'status', 'actions_taken', 'error'])]
class WorkspaceRobotRun extends Model
{
    use BelongsToCompany;

    protected $table = 'workspace_robot_runs';

    protected function casts(): array
    {
        return ['actions_taken' => 'array'];
    }
}
