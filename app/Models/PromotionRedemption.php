<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\BelongsTo;

class PromotionRedemption extends Model
{
    public function promotion(): BelongsTo
    {
        return $this->belongsTo(Promotion::class);
    }
}
