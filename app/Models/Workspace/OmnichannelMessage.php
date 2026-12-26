<?php

namespace App\Models\Workspace;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable([
    'company_id', 'channel', 'direction', 'external_ref', 'contact_email', 'contact_phone',
    'subject', 'body', 'timeline_at', 'related_customer_id', 'related_lead_id', 'status',
])]
class OmnichannelMessage extends Model
{
    use BelongsToCompany;

    protected $table = 'workspace_omnichannel_messages';

    protected function casts(): array
    {
        return ['timeline_at' => 'datetime'];
    }
}
