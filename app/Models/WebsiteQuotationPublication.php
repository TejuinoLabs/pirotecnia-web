<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WebsiteQuotationPublication extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['snapshot' => 'encrypted:array', 'valid_until' => 'datetime', 'accepted_at' => 'datetime', 'current_version' => 'integer'];
    }

    public function request()
    {
        return $this->belongsTo(WebsiteEventRequest::class, 'request_id');
    }

    public function event()
    {
        return $this->belongsTo(Event::class);
    }

    public function versions()
    {
        return $this->hasMany(WebsiteQuotationVersion::class, 'publication_id')->orderByDesc('number');
    }
}
