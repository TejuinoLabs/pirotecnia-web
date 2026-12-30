<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WebsitePortfolioEvent extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['performed_on' => 'date', 'featured' => 'boolean', 'revision' => 'integer'];
    }

    public function event()
    {
        return $this->belongsTo(Event::class);
    }

    public function eventType()
    {
        return $this->belongsTo(EventType::class);
    }

    public function media()
    {
        return $this->hasMany(WebsiteCommercialMedia::class, 'portfolio_id')->orderBy('sort_order')->orderBy('id');
    }
}
