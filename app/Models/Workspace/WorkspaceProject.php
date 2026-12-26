<?php

namespace App\Models\Workspace;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['company_id', 'name', 'status', 'start_date', 'due_date', 'owner_id'])]
class WorkspaceProject extends Model
{
    use BelongsToCompany;

    protected $table = 'workspace_projects';

    protected function casts(): array
    {
        return ['start_date' => 'date', 'due_date' => 'date'];
    }
}
