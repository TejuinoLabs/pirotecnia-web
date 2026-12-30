<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WebsiteEventRequest extends Model
{
    public function eventType()
    {
        return $this->belongsTo(EventType::class);
    }

    public function package()
    {
        return $this->belongsTo(Package::class);
    }

    public function portfolio()
    {
        return $this->belongsTo(WebsitePortfolioEvent::class);
    }

    public function quotationPublication()
    {
        return $this->hasOne(WebsiteQuotationPublication::class, 'request_id');
    }

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['expires_at' => 'datetime', 'last_activity_at' => 'datetime', 'assigned_to' => 'integer', 'revision' => 'integer', 'user_id' => 'integer', 'client_id' => 'integer', 'event_id' => 'integer', 'contact' => 'encrypted:array', 'details' => 'encrypted:array', 'requested_date' => 'date'];
    }
}
