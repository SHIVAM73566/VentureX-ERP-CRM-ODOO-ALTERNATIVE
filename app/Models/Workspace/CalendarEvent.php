<?php

namespace App\Models\Workspace;

use App\Models\Concerns\BelongsToCompany;
use Illuminate\Database\Eloquent\Attributes\Fillable;
use Illuminate\Database\Eloquent\Model;

#[Fillable(['company_id', 'title', 'starts_at', 'ends_at', 'attendees', 'location', 'webrtc_room'])]
class CalendarEvent extends Model
{
    use BelongsToCompany;

    protected $table = 'workspace_calendar_events';

    protected function casts(): array
    {
        return ['starts_at' => 'datetime', 'ends_at' => 'datetime', 'attendees' => 'array', 'webrtc_room' => 'boolean'];
    }
}
