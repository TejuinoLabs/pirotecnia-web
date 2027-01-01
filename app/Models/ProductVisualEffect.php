<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ProductVisualEffect extends Model
{
    protected $guarded = ['id'];

    public function mediaFiles(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(EffectMediaFile::class, 'effect_id');
    }

    public function components(): \Illuminate\Database\Eloquent\Relations\HasMany
    {
        return $this->hasMany(EffectComponent::class, 'effect_id')->orderBy('position');
    }

    protected function casts(): array
    {
        return ['definition' => 'array', 'version' => 'integer', 'frames' => 'array', 'active' => 'boolean', 'anchor_x' => 'float', 'anchor_y' => 'float', 'default_scale' => 'float'];
    }
}
