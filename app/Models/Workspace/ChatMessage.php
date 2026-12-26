<?php

namespace App\Models\Workspace;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['company_id', 'room_id', 'sender_id', 'body', 'attachment_ref'])]
class ChatMessage extends Model
{
    use BelongsToCompany;

    protected $table = 'workspace_chat_messages';
}
