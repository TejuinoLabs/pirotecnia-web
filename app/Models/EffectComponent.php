<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class EffectComponent extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['transform' => 'array', 'gain' => 'float', 'muted' => 'boolean', 'active' => 'boolean', 'loop' => 'boolean'];
    }
}
