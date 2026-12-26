<?php

namespace App\Models\Workspace;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['company_id', 'type', 'title', 'body', 'options', 'votes', 'created_by'])]
class ActivityFeedItem extends Model
{
    use BelongsToCompany;

    protected $table = 'workspace_activity_feed';

    protected function casts(): array
    {
        return ['options' => 'array', 'votes' => 'array'];
    }
}
