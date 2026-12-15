<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\Relations\HasMany;

class Promotion extends Model
{
    // Keep configuration JSON and scheduling values raw for existing service consumers.
    public function redemptions(): HasMany
    {
        return $this->hasMany(PromotionRedemption::class);
    }
}
