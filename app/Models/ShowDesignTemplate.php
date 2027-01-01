<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ShowDesignTemplate extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['composition' => 'array', 'active' => 'boolean'];
    }
}
