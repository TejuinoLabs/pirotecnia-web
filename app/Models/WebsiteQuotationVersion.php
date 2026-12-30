<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WebsiteQuotationVersion extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['snapshot' => 'encrypted:array', 'valid_until' => 'datetime', 'number' => 'integer'];
    }

    public function request()
    {
        return $this->hasOneThrough(WebsiteEventRequest::class, WebsiteQuotationPublication::class, 'id', 'id', 'publication_id', 'request_id');
    }

    public function publication()
    {
        return $this->belongsTo(WebsiteQuotationPublication::class, 'publication_id');
    }
}
