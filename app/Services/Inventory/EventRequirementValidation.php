<?php

namespace App\Services\Inventory;

use App\Models\User;
use App\Services\Mobile\MobileContract;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Administrative acceptance is independent of physical units and picking state. */
final class EventRequirementValidation
{
    private ?bool $available = null;

    public function available(): bool
    {
        return $this->available ??= Schema::hasTable('event_requirement_validations');
    }

    public function fingerprint(object $r, iterable $allocations): string
    {
        $groups = [];
        foreach ($allocations as $a) {
            if (! in_array($a->status, ['reserved', 'picked', 'dispatched', 'returned', 'consumed'])) {
                continue;
            }
            $key = implode(':', [$a->product_id, $a->presentation_id ?? '', $a->warehouse_location_id]);
            $groups[$key] = ($groups[$key] ?? 0) + MobileContract::milli($a->quantity);
        }ksort($groups);

        return hash('sha256', json_encode([$r->id, $r->requirement_type, $r->label, $r->description, $r->commercial_quantity, $r->commercial_unit, $groups], JSON_THROW_ON_ERROR));
    }

    public function latest(array $ids)
    {
        return ! $this->available() ? collect() : DB::table('event_requirement_validations')->whereIn('event_requirement_id', $ids)->orderBy('id')->get()->keyBy('event_requirement_id');
    }

    public function validate(User $actor, object $r, array $data): void
    {
        abort_unless($this->available() && $r->requires_validation, 422, 'Este requerimiento no requiere validación administrativa.');
        $a = DB::table('requirement_allocations')->where('event_requirement_id', $r->id)->whereIn('status', ['reserved', 'picked', 'dispatched', 'returned', 'consumed'])->get();
        foreach ($a as $assignment) {
            app(\App\Services\AuthorizationScopes\WarehouseScope::class)->assert($actor, $assignment->warehouse_location_id);
        }
        if ($a->isEmpty()) {
            app(InventoryAccess::class)->authorizeEvent($actor, 'events.supervise', $r->event_id);
            InventoryData::assert(($data['no_physical_products'] ?? false) && filled($data['reason'] ?? null), 'Para validar sin productos físicos, autoriza y justifica expresamente esa condición.');
        }
        $id = InventoryData::insert('event_requirement_validations', ['event_requirement_id' => $r->id, 'validated_by' => $actor->id, 'assignment_fingerprint' => $this->fingerprint($r, $a), 'no_physical_products' => $a->isEmpty(), 'notes' => $data['reason'] ?? null]);
        app(AuditService::class)->record($actor->id, 'event_requirement_validated', 'event', $r->event_id, ['validation_id' => $id, 'requirement_id' => $r->id, 'no_physical_products' => $a->isEmpty(), 'reason' => $data['reason'] ?? null]);
    }
}
