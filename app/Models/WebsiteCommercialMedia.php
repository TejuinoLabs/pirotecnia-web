<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WebsiteCommercialMedia extends Model
{
    protected $table = 'website_commercial_media';

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['is_cover' => 'boolean', 'is_public' => 'boolean', 'rights_confirmed_at' => 'datetime', 'sort_order' => 'integer'];
    }

    public function profile()
    {
        return $this->belongsTo(WebsiteCommercialProfile::class, 'profile_id');
    }

    public function portfolio()
    {
        return $this->belongsTo(WebsitePortfolioEvent::class, 'portfolio_id');
    }

    public function presentation()
    {
        return $this->belongsTo(ProductPresentation::class, 'presentation_id');
    }

    public function asset()
    {
        return $this->belongsTo(WebsiteMediaAsset::class, 'media_asset_id');
    }
}
