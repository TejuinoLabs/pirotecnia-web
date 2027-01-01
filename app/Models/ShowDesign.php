<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class ShowDesign extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['settings' => 'array', 'revision' => 'integer', 'duration_ms' => 'integer'];
    }
}
