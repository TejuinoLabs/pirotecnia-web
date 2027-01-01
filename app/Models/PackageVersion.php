<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;

class PackageVersion extends Model
{
    protected $guarded = ['id'];

    protected function casts(): array
    {
        return ['content' => 'array', 'published_at' => 'datetime'];
    }

    public function package()
    {
        return $this->belongsTo(Package::class);
    }

    protected static function booted(): void
    {
        static::updating(function (self $v) {
            abort_if($v->getOriginal('status') !== 'draft', 409, 'Una versión publicada es inmutable. Crea un nuevo borrador.');
        });
        static::deleting(fn () => abort(409, 'Conserva el historial; archiva el paquete.'));
    }
}
