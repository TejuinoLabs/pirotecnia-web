<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

/** Immutable editorial history; only the published pointer determines visibility. */
class WebsiteRevision extends Model
{
    public const UPDATED_AT = null;

    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['snapshot' => 'array', 'number' => 'integer'];
    }

    protected static function booted(): void
    {
        static::updating(fn () => throw new \LogicException('Las revisiones editoriales son inmutables.'));
        static::deleting(fn () => throw new \LogicException('Las revisiones editoriales se conservan para trazabilidad.'));
    }

    public function actor()
    {
        return $this->belongsTo(User::class, 'actor_id');
    }
}
