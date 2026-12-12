<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WebsiteEventRequest extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'last_activity_at' => 'datetime', 'assigned_to' => 'integer', 'revision' => 'integer', 'user_id' => 'integer', 'client_id' => 'integer', 'event_id' => 'integer', 'contact' => 'encrypted:array', 'details' => 'encrypted:array', 'requested_date' => 'date'];
    }
}
