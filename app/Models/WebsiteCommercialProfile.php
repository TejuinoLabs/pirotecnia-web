<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WebsiteCommercialProfile extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['experience_draft' => 'array', 'experience_details' => 'array', 'package_projection' => 'array', 'features' => 'array', 'show_price' => 'boolean', 'featured' => 'boolean', 'price_cents' => 'integer', 'revision' => 'integer'];
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function package()
    {
        return $this->belongsTo(Package::class);
    }

    public function media()
    {
        return $this->hasMany(WebsiteCommercialMedia::class, 'profile_id')->orderBy('sort_order')->orderBy('id');
    }

    public function eventTypes()
    {
        return $this->belongsToMany(EventType::class, 'website_profile_event_types', 'profile_id');
    }
}
