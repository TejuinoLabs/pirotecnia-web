<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProductPresentation extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['commercial_content' => 'array', 'is_active' => 'boolean', 'equivalence_verified' => 'boolean', 'price' => 'decimal:2', 'cost' => 'decimal:2'];
    }

    public function product()
    {
        return $this->belongsTo(Product::class);
    }

    public function inventoryProduct()
    {
        return $this->belongsTo(Product::class, 'inventory_product_id');
    }

    public function commercialMedia()
    {
        return $this->hasMany(WebsiteCommercialMedia::class, 'presentation_id')->orderBy('sort_order')->orderBy('id');
    }
}
