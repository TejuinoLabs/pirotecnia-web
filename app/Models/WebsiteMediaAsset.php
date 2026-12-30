<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class WebsiteMediaAsset extends Model
{
    public $incrementing = false;

    protected $keyType = 'string';

    protected $guarded = [];

    protected function casts(): array
    {
        return ['revision' => 'integer', 'rights_confirmed_at' => 'datetime', 'archived_at' => 'datetime'];
    }
}
