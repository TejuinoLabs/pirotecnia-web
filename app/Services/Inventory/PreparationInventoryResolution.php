<?php

namespace App\Services\Inventory;

use App\Models\Product;
use App\Models\User;
use App\Services\Authorization\AccessContext;
use App\Services\Authorization\AuthorizationService;
use App\Services\AuthorizationScopes\WarehouseScope;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class PreparationInventoryResolution
{
    private function allowed(User $actor, string $permission, int $location): bool
    {
        $auth = app(AuthorizationService::class);

        return $auth->allows($actor, $permission, $auth->scoped($actor) ? AccessContext::resource('warehouse', $location) : null);
    }

    private function context(User $actor, int $event, int $id): array
    {
        app(WarehouseScope::class)->event($actor, $event);
        $e = InventoryData::get('events', $event);
        $r = InventoryData::get('event_requirements', $id);
        abort_unless((int) $r->event_id === $event, 404);
        $location = app(WarehouseScope::class)->location($actor, $e->inventory_location_id);
        $location ??= DB::table('inventory_locations')->where('active', true)->where('type', 'warehouse')->min('id');
        abort_unless($location, 422, 'Asigna un almacén al evento.');
        app(WarehouseScope::class)->assert($actor, (int) $location);

        abort_unless($this->allowed($actor, 'events.preparation.availability', (int) $location), 403);

        return [$e, $r, (int) $location];
    }

    /** Revalidate current grants even when an idempotent response already exists. */
    public function authorizeResolution(User $actor, int $event, int $id, array $input): void
    {
        [,,$location] = $this->context($actor, $event, $id);
        if (($input['action'] ?? null) === 'intervention') {
            return;
        }
        abort_unless($this->allowed($actor, 'inventory.view', $location), 403);
        $permitted = match ($input['action'] ?? null) {
            'count' => $this->allowed($actor, 'inventory.adjust', $location) || $this->allowed($actor, 'inventory.adjustments.request', $location),
            'link' => $this->allowed($actor, 'events.preparation.edit', $location),
            'approve', 'reject' => $this->allowed($actor, 'inventory.adjustments.approve', $location),
            default => true, // Invalid actions are rejected by the payload validator.
        };
        abort_unless($permitted, 403);
    }

    public function show(User $actor, int $event, int $id): array
    {
        [$e,$r,$location] = $this->context($actor, $event, $id);
        abort_unless($this->allowed($actor, 'inventory.view', $location), 403);
        $preparation = app(EventPhysicalPreparation::class)->show($event);
        $physical = collect($preparation['requirements'])->firstWhere('id', $id);
        $product = Product::find($r->product_id ?? $physical['prepared_product_id'] ?? null);
        $balance = $product ? DB::table('inventory_balances')->where('product_id', $product->id)->where('location_id', $location)->first() : null;
        $stock = $product ? app(InventoryAvailabilityService::class)->stock($product, $location, $e, demandProjection: []) : null;
        $state = $stock ? app(EventPreparationOverview::class)->stockState($stock, (float) $r->quantity_required) : ['code' => 'unlinked', 'label' => 'Sin referencia de inventario'];
        if ($product && ! $product->tracks_inventory) {
            $state = ['code' => 'untracked', 'label' => 'Artículo sin control de existencias configurado'];
        }
        $pending = $product ? DB::table('inventory_adjustment_requests')->where('product_id', $product->id)->where('location_id', $location)->where('status', 'pending')->orderByDesc('id')->first(['id', 'status', 'version', 'requested_by', 'quantity', 'expected_quantity']) : null;
        if ($pending) {
            $state = ['code' => 'adjustment_pending', 'label' => 'Ajuste pendiente de autorización'];
        }
        $movements = $product && $this->allowed($actor, 'inventory.view', $location) ? DB::table('inventory_movements')->where('product_id', $product->id)->where(fn ($q) => $q->where('from_location_id', $location)->orWhere('to_location_id', $location))->latest('id')->first(['id', 'movement_type', 'quantity', 'created_at']) : null;
        $actions = ['detail' => true, 'count' => ! $pending && $product && $product->tracks_inventory && ! $product->tracks_individual_assets && ($this->allowed($actor, 'inventory.adjust', $location) || $this->allowed($actor, 'inventory.adjustments.request', $location)),
            'link' => $preparation['mutable'] && ! $product && $this->allowed($actor, 'events.preparation.edit', $location), 'approve' => $pending && (int) $pending->requested_by !== $actor->id && $this->allowed($actor, 'inventory.adjustments.approve', $location),
            'create_product' => app(AuthorizationService::class)->allows($actor, 'products.manage'), 'create_equipment' => app(AuthorizationService::class)->allows($actor, 'equipment.manage')];

        return ['state' => $state, 'name' => $physical['name'], 'unit' => $product?->unit ?? $physical['unit'], 'type' => $r->requirement_type, 'type_label' => $r->requirement_type === 'equipment' ? 'Equipo o herramienta' : ($product?->is_consumable ? 'Consumible' : 'Artículo de inventario'), 'warehouse' => ['id' => $location, 'name' => DB::table('inventory_locations')->where('id', $location)->value('name')],
            'product_id' => $product?->id, 'physical' => $balance ? (float) $balance->quantity : null, 'reserved' => $stock['reserved_stock'] ?? null, 'available' => $state['code'] === 'untracked' ? null : ($stock && $stock['physical_stock_known'] && ! $stock['needs_reconciliation'] ? $stock['available_stock'] : null),
            'required' => (float) $r->quantity_required, 'prepared' => $physical['prepared_quantity'], 'difference' => $stock && $state['code'] !== 'untracked' && $stock['physical_stock_known'] && ! $stock['needs_reconciliation'] ? max(0, (float) $r->quantity_required - $stock['available_stock']) : null,
            'updated_at' => $balance?->updated_at, 'last_movement' => $movements, 'pending_request' => $pending, 'actions' => $actions,
            'action_label' => match ($state['code']) {
                'unknown' => 'Registrar conteo físico','unlinked' => 'Vincular artículo','reserved' => 'Consultar apartados','adjustment_pending' => 'Consultar solicitud','insufficient','zero' => 'Revisar diferencia',default => 'Consultar detalle'
            },
            'reservations' => $product ? DB::table('requirement_allocations as a')->join('event_requirements as r', 'r.id', '=', 'a.event_requirement_id')->where('a.product_id', $product->id)->where('a.warehouse_location_id', $location)->whereIn('a.status', ['reserved', 'picked', 'dispatched'])->get(['a.id', 'r.event_id', 'a.quantity', 'a.status'])->all() : []];
    }

    public function resolve(User $actor, int $event, int $id, array $input): array
    {
        [$e,$r,$location] = $this->context($actor, $event, $id);
        $data = Validator::make($input, ['adjustment_id' => ['required_if:action,approve,reject', 'integer'], 'version' => ['required_if:action,approve,reject', 'integer', 'min:1'], 'expected_physical' => ['present_if:action,count', 'nullable', 'numeric', 'min:0'], 'action' => ['required', 'in:count,link,intervention,approve,reject'], 'quantity' => ['required_if:action,count', 'numeric', 'min:0', 'max:999999999', 'decimal:0,3'], 'product_id' => ['required_if:action,link,count', 'integer', 'exists:products,id'], 'reason' => ['required', 'string', 'min:5', 'max:1000'], 'notes' => ['nullable', 'string', 'max:1000'], 'request_id' => ['required', 'uuid']])->validate();

        return app(InventoryTransaction::class)->run(function () use ($actor, $event, $id, $location, $data) {
            $e = InventoryData::activeEvent($event);
            [,,$currentLocation] = $this->context($actor, $event, $id);
            if ($currentLocation !== $location) {
                throw new InventoryException('El almacén del evento cambió. Consulta de nuevo.', 'INVENTORY_COUNT_CONFLICT', [], 409);
            }
            $r = DB::table('event_requirements')->where('id', $id)->lockForUpdate()->first();
            if ($data['action'] === 'intervention') {
                $sent = 0;
                foreach (User::where('status', 'active')->where('id', '!=', $actor->id)->get() as $recipient) {
                    if (! $this->allowed($recipient, 'inventory.adjust', $location) && ! $this->allowed($recipient, 'inventory.adjustments.approve', $location)) {
                        continue;
                    }
                    if (app(WarehouseScope::class)->restricted($recipient) && ! in_array($location, app(WarehouseScope::class)->ids($recipient), true)) {
                        continue;
                    }
                    app(\App\Services\Mobile\MobileNotificationService::class)->remember($recipient, (string) \Illuminate\Support\Str::uuid(), 'Revisión de inventario solicitada', 'Evento #'.$event.' · partida #'.$id.': '.$data['reason'], $event);
                    $sent++;
                }
                InventoryData::assert($sent > 0, 'No hay un responsable autorizado disponible. Contacta al administrador.');
                app(AuditService::class)->record($actor->id, 'preparation_inventory_intervention', 'event', $event, ['requirement_id' => $id, 'reason' => $data['reason'], 'recipients' => $sent]);

                return ['requested' => true];
            }
            $details = $this->show($actor, $event, $id);
            if (in_array($data['action'], ['approve', 'reject'], true)) {
                abort_unless($details['actions']['approve'] && $details['pending_request'], 403);
                InventoryData::assert((int) $data['adjustment_id'] === (int) $details['pending_request']->id, 'La solicitud cambió. Revisa antes de autorizar.', 'ADJUSTMENT_REQUEST_CONFLICT');
                app(AdjustmentRequestService::class)->decide($actor, $details['pending_request']->id, $data['action'] === 'approve' ? 'approve' : 'reject', ['version' => $data['version'], 'reason' => $data['reason']]);
            } elseif ($data['action'] === 'link') {
                abort_unless($details['actions']['link'], 403);
                InventoryData::assert(! DB::table('requirement_allocations')->where('event_requirement_id', $id)->exists(), 'Revisa las reservas antes de vincular.');
                $candidate = collect(app(EventPreparationOverview::class)->candidates($e, $r, $location))->firstWhere('product_id', (int) $data['product_id']);
                InventoryData::assert($candidate && $candidate['compatible'], 'Selecciona una referencia compatible con el tipo y restricciones del requerimiento.');
                $product = Product::findOrFail($data['product_id']);
                $metadata = InventoryData::json($r->metadata) + (InventoryData::json($r->snapshot)['metadata'] ?? []);
                $unit = fn ($v) => in_array(mb_strtolower(trim((string) $v)), ['pz', 'pza', 'pieza', 'piezas']) ? 'pza' : mb_strtolower(trim((string) $v));
                $equipmentUnit = isset($metadata['legacy_equipment_id']) ? DB::table('equipments')->where('id', $metadata['legacy_equipment_id'])->value('unit') : null;
                if ($equipmentUnit) {
                    InventoryData::assert($unit($equipmentUnit) === $unit($product->unit), 'La unidad del equipo no coincide; configura la equivalencia antes de vincular.');
                }
                if ($r->requirement_type === 'equipment') {
                    InventoryData::assert((int) $product->legacy_equipment_id === (int) ($metadata['legacy_equipment_id'] ?? 0) && $product->legacy_equipment_id, 'Selecciona la referencia del mismo equipo; no se convierte el equipo en producto.');
                }
                app(EventPhysicalPreparation::class)->linkInventoryReference($event, $id, $product);
                app(AuditService::class)->record($actor->id, 'preparation_inventory_linked', 'event', $event, ['requirement_id' => $id, 'product_id' => $product->id, 'reason' => $data['reason']], ['product_id' => $r->product_id]);
            } else {
                abort_unless($details['actions']['count'], 403);
                InventoryData::assert((int) $data['product_id'] === (int) $details['product_id'], 'La referencia cambió. Consulta antes de contar.', 'INVENTORY_COUNT_CONFLICT');
                InventoryData::assert(! $details['pending_request'], 'Ya existe un ajuste pendiente. Consulta la solicitud.');
                Product::whereKey($details['product_id'])->lockForUpdate()->firstOrFail();
                $balance = DB::table('inventory_balances')->where('product_id', $details['product_id'])->where('location_id', $location)->first();
                if (($balance === null) !== ($data['expected_physical'] === null) || ($balance && (float) $balance->quantity !== (float) $data['expected_physical'])) {
                    throw new InventoryException('El saldo cambió desde la consulta. Actualiza antes de contar.', 'INVENTORY_COUNT_CONFLICT', [], 409);
                }
                $count = ['product_id' => $details['product_id'], 'location_id' => $location, 'quantity' => $data['quantity'], 'expected_quantity' => $balance?->quantity ?? 0, 'purpose' => ($balance || DB::table('inventory_movements')->where('product_id', $details['product_id'])->where(fn ($q) => $q->where('from_location_id', $location)->orWhere('to_location_id', $location))->exists()) ? 'correction' : 'initial', 'notes' => 'Evento #'.$event.' · requerimiento #'.$id.' · '.$data['reason'].' '.($data['notes'] ?? ''), 'request_id' => $data['request_id']];
                if ($this->allowed($actor, 'inventory.adjust', $location)) {
                    app(InventoryMovementService::class)->count($count, $actor->id);
                } else {
                    app(AdjustmentRequestService::class)->create($actor, $count);
                }
                app(AuditService::class)->record($actor->id, 'preparation_inventory_count', 'event', $event, ['requirement_id' => $id, 'before' => $balance?->quantity, 'physical_total' => $data['quantity'], 'reason' => $data['reason']]);
            }
            app(InventoryTransaction::class)->flushStock();

            return $this->show($actor, $event, $id);
        });
    }
}
