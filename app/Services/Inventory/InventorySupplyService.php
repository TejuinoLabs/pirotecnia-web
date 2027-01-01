<?php

namespace App\Services\Inventory;

use App\Models\Event;
use App\Models\Product;
use Illuminate\Support\Facades\DB;

/** Actual reservations; expected purchases are never used to claim physical coverage. */
class InventorySupplyService
{
    public function policy(): object
    {
        return InventoryData::get('inventory_supply_control', 1);
    }

    private function ordered($query, bool $reverse = false)
    {
        $direction = $reverse ? 'desc' : 'asc';
        if ($this->policy()->priority === 'created_date') {
            $query->orderBy('events.created_at', $direction);
        }

        return $query->orderBy('events.event_date', $direction)->orderBy('events.created_at', $direction)->orderBy('events.id', $direction);
    }

    public function synchronize(Event $event, int $actor, ?int $location = null): array
    {
        return app(InventoryTransaction::class)->run(function () use ($event, $actor, $location) {
            $current = InventoryData::activeEvent($event->id);
            if (app(\App\Services\Packages\PackageEditions::class)->available() && DB::table('event_package')->where('event_id', $event->id)->whereNotNull('package_version_id')->exists()) {
                app(EventRequirementService::class)->snapshot($event, $actor);
                InventoryData::update('events', $event->id, ['inventory_automation' => false]);

                return $this->event($event->id);
            }
            InventoryData::assert(! app(EventRealPreparation::class)->usesManual($event->id), 'El evento tiene asignaciones reales. Gestiona sus reservas y cambios desde la preparación del evento.', 'ACTUAL_ASSIGNMENTS_REQUIRE_REVIEW');
            InventoryData::assert(! in_array($current->status, ['draft', 'quotation', 'quote'], true), 'Las cotizaciones y borradores no reservan mercancía.');
            if ($location !== null) {
                app(InventoryLocationService::class)->assertStorage(InventoryData::get('inventory_locations', $location));
                app(\App\Services\AuthorizationScopes\WarehouseScope::class)->assert(\App\Models\User::findOrFail($actor), $location);
            }
            app(EventRequirementService::class)->snapshot($event, $actor);
            $oldLocation = $current->inventory_location_id;
            if ($location !== null && $location !== $oldLocation) {
                foreach (DB::table('requirement_allocations')->whereIn('event_requirement_id', DB::table('event_requirements')->where('event_id', $event->id)->select('id'))->whereIn('status', ['reserved', 'picked'])->where('warehouse_location_id', '!=', $location)->get() as $allocation) {
                    app(\App\Services\AuthorizationScopes\WarehouseScope::class)->assert(\App\Models\User::findOrFail($actor), $allocation->warehouse_location_id);
                    $this->release($allocation, (float) $allocation->quantity, $actor, 'Cambió el almacén de abastecimiento.');
                }
            }
            InventoryData::update('events', $event->id, ['inventory_automation' => true, 'inventory_location_id' => $location ?? $oldLocation, 'inventory_requested_by' => $current->inventory_requested_by ?? $actor]);
            foreach ($this->locations($location ?? $oldLocation) as $storage) {
                foreach (DB::table('inventory_balances')->where('location_id', $storage->id)->pluck('product_id') as $product) {
                    app(InventoryTransaction::class)->stock((int) $product, $storage->id, $actor);
                }
            }
            $changes = [];
            foreach ($this->locations($location ?? $oldLocation) as $storage) {
                foreach (DB::table('inventory_balances')->where('location_id', $storage->id)->pluck('product_id') as $product) {
                    $changes[] = ['product_id' => (int) $product, 'location_id' => $storage->id, 'actor_id' => $actor];
                }
            }
            if ($changes) {
                $this->refresh($changes);
            }
            $supply = $this->event($event->id);
            if ($supply['required'] > $supply['delivered'] && in_array($current->logistics_status, ['dispatched', 'in_operation'], true) && DB::table('event_dispatches')->where('event_id', $event->id)->whereIn('status', ['confirmed', 'received', 'closed'])->exists()) {
                InventoryData::update('events', $event->id, ['logistics_status' => 'preparing']);
                DB::table('event_preparations')->where('event_id', $event->id)->update(['status' => 'in_progress', 'completed_at' => null, 'updated_at' => now()]);
                app(\App\Services\Mobile\DeparturePassService::class)->invalidate($event->id, $actor, 'Hay requerimientos adicionales pendientes de entregar.');
            }
            app(InventoryAlertService::class)->event($event->id);

            return $supply;
        });
    }

    private function locations(?int $location = null)
    {
        return DB::table('inventory_locations')->where('active', true)->when($location, fn ($q) => $q->where('id', $location), fn ($q) => $q->where('type', 'warehouse'))->orderBy('id')->get();
    }

    public function refresh(array $changes): void
    {
        $events = [];
        foreach ($changes as $change) {
            $location = InventoryData::get('inventory_locations', $change['location_id']);
            if (! in_array($location->type, ['warehouse', 'stand'], true)) {
                continue;
            }
            foreach ($this->rebalance($change['product_id'], $location->id, $change['actor_id']) as $id) {
                $events[$id] = true;
            }
            $product = Product::findOrFail($change['product_id']);
            $requirements = DB::table('event_requirements')->join('events', 'events.id', '=', 'event_id')
                ->where('events.inventory_automation', true)->whereNotIn('events.status', ['draft', 'quote', 'quotation', 'cancelled', 'closed'])->where('events.logistics_status', '!=', 'closed')
                ->where('events.event_date', '>=', now(config('mobile.event_timezone'))->startOfDay()->toDateTimeString())
                ->whereNotIn('event_requirements.status', ['cancelled', 'closed', 'dispatched'])
                ->where(fn ($q) => $q->where('event_requirements.product_id', $change['product_id'])
                    ->orWhereNull('event_requirements.product_id')
                    ->orWhere(fn ($q) => $q->where('event_requirements.allow_substitution', true)->whereNotNull('event_requirements.category_id')))
                ->where(fn ($q) => $q->whereNull('event_requirements.category_id')
                    ->when($product->category_id !== null, fn ($q) => $q->orWhere('event_requirements.category_id', $product->category_id)))
                ->where(fn ($q) => $q->where('events.inventory_location_id', $location->id)->when($location->type === 'warehouse', fn ($q) => $q->orWhereNull('events.inventory_location_id')));
            if ($product->active && $product->is_event_usable && $product->tracks_inventory) {
                $candidateContext = null;
                foreach ($this->ordered($requirements)->select('event_requirements.*')->get() as $requirement) {
                    if ($this->fillRequirement($requirement, $location->id, $change['actor_id'], $change['product_id'], $candidateContext)) {
                        $events[$requirement->event_id] = true;
                    }
                }
            }
            app(InventoryAlertService::class)->stock($change['product_id'], $location->id, $change['actor_id']);
        }
        foreach (array_keys($events) as $event) {
            app(InventoryAlertService::class)->event($event);
        }
    }

    public function fillEvent(int $event, int $actor): void
    {
        $row = InventoryData::get('events', $event);
        if (! $row->inventory_automation || in_array($row->status, ['cancelled', 'closed', 'draft', 'quote', 'quotation'], true)) {
            return;
        }
        foreach ($this->locations($row->inventory_location_id) as $location) {
            foreach (DB::table('event_requirements')->where('event_id', $event)->whereNotIn('status', ['closed', 'cancelled', 'dispatched'])->orderBy('id')->get() as $requirement) {
                $this->fillRequirement($requirement, $location->id, $actor);
            }
        }
        app(InventoryAlertService::class)->event($event);
    }

    private function fillRequirement(object $requirement, int $location, int $actor, ?int $onlyProduct = null, ?array &$context = null): bool
    {
        if (($requirement->requires_validation ?? false) || ($requirement->package_version_id ?? null)) {
            return false;
        }
        $event = InventoryData::get('events', $requirement->event_id);
        $allocated = (float) DB::table('requirement_allocations')->where('event_requirement_id', $requirement->id)->whereIn('status', ['reserved', 'picked', 'dispatched', 'returned', 'consumed'])->sum('quantity');
        $remaining = round(max(0, (float) $requirement->quantity_required - $allocated), 3);
        if ($remaining <= 0) {
            return false;
        }
        $matcher = app(ProductMatcherService::class);
        // Internal allocation is scoped by its authorized physical location, not a UI auth cache.
        $context ??= $matcher->candidateContext($location, null, false);
        if ($onlyProduct !== null) {
            $context['products'] = $context['products']->where('id', $onlyProduct);
        }
        $changed = false;
        foreach ($matcher->candidates($event, $requirement, $location, true, null, [], $context) as $candidate) {
            if (! $candidate['compatible'] || ($onlyProduct && $candidate['product_id'] !== $onlyProduct)) {
                continue;
            }
            $take = round(min($remaining, $candidate['available_stock']), 3);
            if ($take <= 0) {
                continue;
            }
            $id = InventoryData::insert('requirement_allocations', ['event_requirement_id' => $requirement->id, 'product_id' => $candidate['product_id'], 'quantity' => $take, 'warehouse_location_id' => $location, 'allocated_by' => $actor, 'allocated_at' => now(), 'notes' => 'Reserva automática: '.$this->policy()->priority]);
            app(AuditService::class)->record($actor, 'inventory_auto_reserved', 'requirement_allocation', $id, ['event_id' => $event->id, 'quantity' => $take, 'priority' => $this->policy()->priority]);
            app(InventoryTransaction::class)->stock($candidate['product_id'], $location, $actor);
            $remaining = round($remaining - $take, 3);
            $allocated += $take;
            $changed = true;
            if ($remaining <= 0) {
                break;
            }
        }
        if ($changed) {
            InventoryData::update('event_requirements', $requirement->id, ['quantity_allocated' => $allocated, 'status' => $remaining > 0 ? 'partially_covered' : 'allocated']);
            $context = null; // Rebuild stock and allocations after every successful reservation.
        }

        return $changed;
    }

    /** A real count may invalidate even picked units; preserve the old picking as cancelled history. */
    public function rebalance(int $product, int $location, int $actor): array
    {
        $physical = (float) (DB::table('inventory_balances')->where('product_id', $product)->where('location_id', $location)->value('quantity') ?? 0);
        $query = DB::table('requirement_allocations as a')->join('event_requirements as r', 'r.id', '=', 'a.event_requirement_id')->join('events', 'events.id', '=', 'r.event_id')
            ->where('a.product_id', $product)->where('a.warehouse_location_id', $location)->whereIn('a.status', ['reserved', 'picked']);
        if (app(EventRealPreparation::class)->available()) {
            $query->where('a.stock_tracked', true);
        }
        $excess = round(max(0, (float) (clone $query)->sum('a.quantity') - $physical), 3);
        $events = [];
        foreach ($this->ordered($query, true)->orderByDesc('a.id')->select('a.*', 'r.event_id')->get() as $allocation) {
            if ($excess <= 0) {
                break;
            }
            $release = round(min($excess, (float) $allocation->quantity), 3);
            $this->release($allocation, $release, $actor, 'El inventario físico ya no respalda esta reserva.');
            $events[$allocation->event_id] = true;
            $excess = round($excess - $release, 3);
        }

        return array_keys($events);
    }

    public function release(object $allocation, float $quantity, int $actor, string $reason): void
    {
        $before = (array) $allocation;
        $remaining = round((float) $allocation->quantity - $quantity, 3);
        $changes = $remaining > 0 ? ['quantity' => $remaining, 'status' => 'reserved'] : ['status' => 'released'];
        if ($remaining > 0 && ! empty($allocation->manual_assignment)) {
            $totalMilli = \App\Services\Mobile\MobileContract::milli($allocation->quantity);
            $kept = \App\Services\Mobile\MobileContract::milli(number_format($remaining, 3, '.', ''));
            $changes['requirement_quantity'] = \App\Services\Mobile\MobileContract::quantity(\App\Services\Mobile\MobileContract::portion(\App\Services\Mobile\MobileContract::milli($allocation->requirement_quantity ?? $allocation->quantity), $kept, $totalMilli));
        }
        InventoryData::update('requirement_allocations', $allocation->id, $changes);
        $requirement = InventoryData::get('event_requirements', $allocation->event_requirement_id);
        $totalQuery = DB::table('requirement_allocations')->where('event_requirement_id', $requirement->id)->whereIn('status', ['reserved', 'picked', 'dispatched', 'returned', 'consumed']);
        $total = app(EventRealPreparation::class)->available() ? (float) $totalQuery->selectRaw('COALESCE(SUM(COALESCE(requirement_quantity,quantity)),0) as total')->value('total') : (float) $totalQuery->sum('quantity');
        InventoryData::update('event_requirements', $requirement->id, ['quantity_allocated' => $total, 'status' => $total > 0 ? 'partially_covered' : 'pending']);
        $this->invalidate($requirement->event_id, $actor, $reason);
        app(AuditService::class)->record($actor, 'inventory_reservation_reduced', 'requirement_allocation', $allocation->id, ['released' => $quantity, 'remaining' => $remaining, 'reason' => $reason], $before);
        app(InventoryTransaction::class)->stock($allocation->product_id, $allocation->warehouse_location_id, $actor);
        $event = InventoryData::get('events', $requirement->event_id);
        if ($event->inventory_automation && ! $event->inventory_location_id) {
            foreach ($this->locations() as $other) {
                if ($other->id !== $allocation->warehouse_location_id) {
                    app(InventoryTransaction::class)->stock($allocation->product_id, $other->id, $actor);
                }
            }
        }
    }

    public function invalidate(int $event, int $actor, string $reason): void
    {
        $pickings = DB::table('event_pickings')->where('event_id', $event)->whereNotIn('id', DB::table('event_dispatches')->whereIn('status', ['confirmed', 'received', 'closed'])->select('picking_id'))->whereIn('status', ['in_progress', 'completed'])->pluck('id');
        DB::table('event_pickings')->whereIn('id', $pickings)->update(['status' => 'cancelled', 'updated_at' => now()]);
        DB::table('event_dispatches')->whereIn('picking_id', $pickings)->whereIn('status', ['draft', 'preparing', 'prepared'])->update(['status' => 'cancelled', 'updated_at' => now()]);
        DB::table('requirement_allocations')->whereIn('id', DB::table('event_picking_items')->whereIn('event_picking_id', $pickings)->select('requirement_allocation_id'))->where('status', 'picked')->update(['status' => 'reserved', 'updated_at' => now()]);
        DB::table('event_preparations')->where('event_id', $event)->where('status', '!=', 'closed')->update(['status' => 'in_progress', 'completed_at' => null, 'updated_at' => now()]);
        DB::table('events')->where('id', $event)->whereIn('logistics_status', ['reserved', 'preparing', 'ready'])->update(['logistics_status' => 'preparing', 'updated_at' => now()]);
        app(\App\Services\Mobile\DeparturePassService::class)->invalidate($event, $actor, $reason);
    }

    public function event(int $id, bool $media = true): array
    {
        return $this->events([$id], $media)[$id];
    }

    public function events(array $ids, bool $media = true, bool $warningsEnabled = true): array
    {
        if (! $ids) {
            return [];
        }
        $events = DB::table('events')->whereIn('id', $ids)->get()->keyBy('id');
        abort_unless($events->count() === count(array_unique($ids)), 404);
        $requirements = DB::table('event_requirements')->leftJoin('products', 'products.id', '=', 'event_requirements.product_id')->whereIn('event_id', $ids)->where('event_requirements.status', '!=', 'cancelled')->select('event_requirements.*', 'products.name as product_name', 'products.caliber', 'products.image_url', 'products.unit')->orderBy('event_requirements.id')->get();
        $allocations = DB::table('requirement_allocations as a')->join('products as p', 'p.id', '=', 'a.product_id')->join('inventory_locations as l', 'l.id', '=', 'a.warehouse_location_id')->whereIn('event_requirement_id', $requirements->pluck('id'))->whereIn('a.status', ['reserved', 'picked'])->get(['a.id', 'a.event_requirement_id', 'a.product_id', 'p.name', 'a.quantity', ...(app(EventRealPreparation::class)->available() ? ['a.requirement_quantity'] : []), 'a.warehouse_location_id', 'l.name as location', 'a.status']);
        $byRequirement = $allocations->groupBy('event_requirement_id');
        $requirementsByEvent = $requirements->groupBy('event_id');
        $deliveredQuery = DB::table('event_dispatch_items as i')->join('event_dispatches as d', 'd.id', '=', 'i.event_dispatch_id')->whereIn('i.event_requirement_id', $requirements->pluck('id'))->whereIn('d.status', ['confirmed', 'received', 'closed']);
        $delivered = (app(EventRealPreparation::class)->available() ? $deliveredQuery->join('requirement_allocations as a', 'a.id', '=', 'i.requirement_allocation_id')->selectRaw('i.event_requirement_id,SUM(CASE WHEN a.quantity > 0 THEN 1.0 * i.quantity * COALESCE(a.requirement_quantity,a.quantity) / a.quantity ELSE 0 END) as total') : $deliveredQuery->selectRaw('i.event_requirement_id,SUM(i.quantity) as total'))->groupBy('i.event_requirement_id')->pluck('total', 'i.event_requirement_id');
        $products = $warningsEnabled ? \App\Models\Product::whereIn('id', $allocations->pluck('product_id')->unique())->get()->keyBy('id') : collect();
        if ($warningsEnabled) {
            app(ProductMatcherService::class)->loadAttributes($products);
        }
        $low = [];
        foreach (($warningsEnabled ? $allocations : collect())->groupBy('warehouse_location_id') as $location => $at) {
            $context = app(InventoryAvailabilityService::class)->context((int) $location, null, null, $at->pluck('product_id')->unique(), false);
            foreach ($at->pluck('product_id')->unique() as $product) {
                $stock = app(InventoryAvailabilityService::class)->stock($products[$product], (int) $location, demandProjection: [], context: $context);
                if ($stock['available_stock'] <= $stock['minimum_stock']) {
                    $low[$location.':'.$product] = true;
                }
            }
        }
        $result = [];
        foreach ($events as $event) {
            $rows = [];
            $required = 0;
            $reserved = 0;
            $sentTotal = 0;
            $warnings = [];
            foreach ($requirementsByEvent[$event->id] ?? [] as $r) {
                $heldRows = $byRequirement[$r->id] ?? collect();
                $held = (float) $heldRows->sum(fn ($a) => $a->requirement_quantity ?? $a->quantity);
                $sent = (float) ($delivered[$r->id] ?? 0);
                $snapshot = InventoryData::json($r->snapshot);
                $name = $r->product_name ? (new \App\Models\Product(['name' => $r->product_name, 'caliber' => $r->caliber]))->display_name : ($snapshot['profile_name'] ?? $snapshot['category_name'] ?? $snapshot['product_name'] ?? 'Requerimiento #'.$r->id);
                $need = (float) $r->quantity_required;
                $manualValidation = (bool) ($r->requires_validation ?? false);
                if ($manualValidation) {
                    $need = 0;
                    $held = 0;
                    $sent = 0;
                }
                $missing = round(max(0, $need - $held - $sent), 3);
                $rows[] = ['requires_validation' => $manualValidation, 'commercial_quantity' => $r->commercial_quantity ?? null, 'commercial_unit' => $r->commercial_unit ?? null, 'requirement_id' => $r->id, 'product_id' => $r->product_id, 'name' => $name, 'unit' => $r->unit ?? 'unidades', 'image_url' => $media && auth()->user() ? app(\App\Services\Admin\AdminMediaService::class)->present($r->image_url) : null, 'required' => $need, 'reserved' => $held, 'delivered' => $sent, 'missing' => $missing, 'allocations' => $heldRows->values()];
                foreach ($heldRows as $a) {
                    if (isset($low[$a->warehouse_location_id.':'.$a->product_id])) {
                        $warnings[$a->warehouse_location_id.':'.$a->product_id] = ['product_id' => $a->product_id, 'location_id' => $a->warehouse_location_id, 'message' => $a->name.': el inventario disponible queda en el mínimo o por debajo.'];
                    }
                }
                $required += $need;
                $reserved += $held;
                $sentTotal += $sent;
            }
            $covered = min($required, $reserved + $sentTotal);
            $missing = round(max(0, $required - $covered), 3);
            $status = $required <= 0 || in_array($event->status, ['cancelled', 'draft', 'quote', 'quotation'], true) ? 'none' : ($sentTotal >= $required ? 'delivered' : ($missing <= 0 ? 'reserved' : ($covered > 0 ? 'partial' : 'unavailable')));
            $labels = ['none' => 'Sin requerimientos o evento cancelado', 'delivered' => 'Mercancía entregada', 'reserved' => 'Inventario completamente reservado', 'partial' => 'Inventario reservado parcialmente', 'unavailable' => 'Pendiente de abastecimiento'];
            $result[$event->id] = ['event_id' => $event->id, 'event_date' => $event->event_date, 'client_name' => $event->client_name, 'automation' => (bool) $event->inventory_automation, 'location_id' => $event->inventory_location_id, 'status' => $status, 'label' => collect($rows)->contains('requires_validation', true) ? 'Preparación y validación manual por requerimiento' : $labels[$status], 'color' => ['none' => 'gray', 'delivered' => 'blue', 'reserved' => 'green', 'partial' => 'yellow', 'unavailable' => 'red'][$status], 'required' => $required, 'reserved' => $reserved, 'delivered' => $sentTotal, 'missing' => $missing, 'percent' => $required > 0 ? round($covered / $required * 100, 1) : 0, 'requirements' => $rows, 'warnings' => array_values($warnings)];
        }

        return $result;
    }
}
