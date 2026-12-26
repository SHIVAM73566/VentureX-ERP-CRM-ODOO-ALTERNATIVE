<?php

namespace App\Models\Workspace;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['company_id', 'name', 'kind', 'participant_ids', 'webrtc_enabled'])]
class ChatRoom extends Model
{
    use BelongsToCompany;

    protected $table = 'workspace_chat_rooms';

    protected function casts(): array
    {
        return ['participant_ids' => 'array', 'webrtc_enabled' => 'boolean'];
    }
}
