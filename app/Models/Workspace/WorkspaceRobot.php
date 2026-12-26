<?php

namespace App\Models\Workspace;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['company_id', 'name', 'trigger_event', 'trigger_stage', 'conditions', 'actions', 'enabled'])]
class WorkspaceRobot extends Model
{
    use BelongsToCompany;

    protected $table = 'workspace_robots';

    protected function casts(): array
    {
        return ['conditions' => 'array', 'actions' => 'array', 'enabled' => 'boolean'];
    }
}
