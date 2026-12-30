<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WebsiteCommercialMedia extends Model
{
    protected $table = 'website_commercial_media';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['is_cover' => 'boolean', 'sort_order' => 'integer'];
    }

    public function profile()
    {
        return $this->belongsTo(WebsiteCommercialProfile::class, 'profile_id');
    }

    public function portfolio()
    {
        return $this->belongsTo(WebsitePortfolioEvent::class, 'portfolio_id');
    }
}
