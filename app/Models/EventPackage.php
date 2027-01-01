<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Relations\Pivot;
use Illuminate\Support\Facades\DB;

class EventPackage extends Pivot
{
    protected $table = 'event_package';

    protected $hidden = ['contract_snapshot'];

    protected function casts(): array
    {
        return ['contract_snapshot' => 'array', 'selected_options' => 'array', 'price' => 'decimal:2'];
    }

    public function save(array $options = [])
    {
        return DB::transaction(fn () => parent::save($options));
    }

    protected static function booted(): void
    {
        static::creating(fn (self $p) => app(\App\Services\Packages\PackageContracts::class)->pin($p));
        static::created(function (self $p) {
            if ($p->package_version_id) {
                app(\App\Services\Inventory\EventRequirementService::class)->snapshotNewContract(Event::findOrFail($p->event_id), (int) $p->package_id, request()->user()?->id);
            }
        });
        static::deleting(function (self $p) {
            abort_if($p->contract_snapshot, 409, 'Conserva el servicio contratado y su historia. Gestiona la modificación comercial con autorización.');
        });
        static::updating(function (self $p) {
            if ($p->getOriginal('contract_snapshot')) {
                abort_if($p->isDirty(['price', 'quantity', 'package_version_id', 'selected_options']), 409, 'El vínculo conserva condiciones pactadas. Usa la modificación comercial autorizada; no copies el precio vigente del catálogo.');
            }
        });
    }
}
