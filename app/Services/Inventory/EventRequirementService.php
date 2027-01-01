<?php

namespace App\Services\Inventory;

use App\Models\Event;
use Illuminate\Support\Facades\DB;

class EventRequirementService
{
    public function snapshot(Event $event, int $actor): array
    {
        return app(InventoryTransaction::class)->run(function () use ($event, $actor) {
            InventoryData::get('events', $event->id, true);
            if (DB::table('event_requirements')->where('event_id', $event->id)->exists()) {
                return $this->list($event->id);
            }
            InventoryData::assert(! $event->products()->wherePivot('check_almacen', true)->exists()
                && ! $event->equipments()->wherePivot('check_almacen', true)->exists(), 'Evento con salida anterior: conciliar antes de adoptar la logística nueva.');
            foreach ($this->blueprints($event) as $spec) {
                $this->insert($event->id, $spec['data'], $spec['constraints'], $spec['source']);
            }
            if (\Illuminate\Support\Facades\Schema::hasTable('mobile_event_protocols')) {
                app(\App\Services\Mobile\TechnicianEventService::class)->snapshot($event->id);
            }
            app(AuditService::class)->record($actor, 'requirements_snapshotted', 'event', $event->id);

            return $this->list($event->id);
        });
    }

    public function snapshotNewContract(Event $event, ?int $package, ?int $actor = null): void
    {
        foreach ($this->blueprints($event->fresh()) as $spec) {
            if ($package && (($spec['source']['package_id'] ?? null) !== $package || empty($spec['data']['package_version_id']))) {
                continue;
            }
            $source = $spec['data']['source_package_requirement_id'] ?? null;
            $existing = DB::table('event_requirements')->where('event_id', $event->id)->where('source_package_requirement_id', $source);
            if (! $source) {
                $existing->where('product_id', $spec['data']['product_id'] ?? null)->where('requirement_type', $spec['data']['requirement_type']);
            }
            if ($existing->exists()) {
                continue;
            }
            $this->insert($event->id, $spec['data'], $spec['constraints'], $spec['source']);
        }
        InventoryData::update('events', $event->id, ['inventory_automation' => false]);
        if (\Illuminate\Support\Facades\Schema::hasTable('mobile_event_protocols')) {
            app(\App\Services\Mobile\TechnicianEventService::class)->snapshot($event->id);
        }
        if ($actor) {
            app(AuditService::class)->record($actor, 'versioned_requirements_snapshotted', 'event', $event->id, ['package_id' => $package]);
        }
    }

    /** Reconcile contract deltas without deleting historical requirements or movements. */
    public function reconcile(Event $event, int $actor): array
    {
        return app(InventoryTransaction::class)->run(function () use ($event, $actor) {
            InventoryData::get('events', $event->id, true);
            InventoryData::assert(! app(EventRealPreparation::class)->usesManual($event->id), 'El evento tiene asignaciones reales. Revisa la preparación antes de modificar sus requerimientos comerciales.', 'ACTUAL_ASSIGNMENTS_REQUIRE_REVIEW');
            $existing = DB::table('event_requirements')->where('event_id', $event->id)->orderBy('id')->get()->filter(fn ($r) => $r->status !== 'cancelled' || array_key_exists('operational_quantity_override', InventoryData::json($r->snapshot)))->reject(fn ($r) => (InventoryData::json($r->snapshot)['operational_addition'] ?? false) === true);
            if ($existing->isEmpty() && ! DB::table('event_requirements')->where('event_id', $event->id)->exists()) {
                return $this->snapshot($event, $actor);
            }
            $key = fn ($r) => ! empty($r['source_package_requirement_id']) ? 'package:'.$r['source_package_requirement_id'] : implode(':', [$r['requirement_type'], $r['product_id'] ?? '', $r['category_id'] ?? '', $r['profile_id'] ?? '']);
            $byKey = $existing->groupBy(fn ($r) => $key((array) $r));
            $retained = [];
            foreach ($this->blueprints($event->fresh()) as $spec) {
                $data = $spec['data'];
                $old = ($byKey[$key($data)] ?? collect())->first(fn ($r) => ! isset($retained[$r->id]));
                if (! $old) {
                    $this->insert($event->id, $data, $spec['constraints'], $spec['source']);

                    continue;
                }
                $retained[$old->id] = true;
                $oldSnapshot = InventoryData::json($old->snapshot);
                if (array_key_exists('operational_quantity_override', $oldSnapshot) && (float) $data['quantity_required'] === (float) $oldSnapshot['template_quantity_at_override']) {
                    $data['quantity_required'] = $oldSnapshot['operational_quantity_override'];
                    $spec['source'] += collect($oldSnapshot)->only(['operational_quantity_override', 'template_quantity_at_override', 'last_quantity_reason'])->all();
                }
                $sent = (float) DB::table('event_dispatch_items as i')->join('event_dispatches as d', 'd.id', '=', 'i.event_dispatch_id')->where('i.event_requirement_id', $old->id)->whereIn('d.status', ['confirmed', 'received', 'closed'])->sum('i.quantity');
                $changed = false;
                foreach (['product_id', 'category_id', 'profile_id', 'requirement_type', 'reference_value', 'value_tolerance', 'allow_substitution'] as $field) {
                    if (array_key_exists($field, $data)) {
                        $value = is_bool($data[$field]) ? (int) $data[$field] : $data[$field];
                        if ((string) ($old->$field ?? '') !== (string) ($value ?? '')) {
                            $changed = true;
                        }
                    }
                }
                if (app(PackageRequirementService::class)->constraints('event_requirement', $old->id) != $spec['constraints']) {
                    $changed = true;
                }
                InventoryData::assert(! $changed || $sent <= 0, 'Hay mercancía entregada de este requerimiento. Concilia la devolución antes de sustituirla.');
                $desired = max($sent, (float) $data['quantity_required']);
                $held = DB::table('requirement_allocations')->where('event_requirement_id', $old->id)->whereIn('status', ['reserved', 'picked'])->orderByRaw("CASE WHEN status = 'reserved' THEN 0 ELSE 1 END")->orderByDesc('id')->get();
                $release = $changed ? (float) $held->sum('quantity') : max(0, (float) $held->sum('quantity') + $sent - $desired);
                foreach ($held as $allocation) {
                    if ($release <= 0) {
                        break;
                    }$take = min($release, (float) $allocation->quantity);
                    app(InventorySupplyService::class)->release($allocation, $take, $actor, 'Cambió el requerimiento del evento.');
                    $release = round($release - $take, 3);
                }
                $total = (float) DB::table('requirement_allocations')->where('event_requirement_id', $old->id)->whereIn('status', ['reserved', 'picked', 'dispatched', 'returned', 'consumed'])->sum('quantity');
                $data['quantity_required'] = $desired;
                InventoryData::update('event_requirements', $old->id, $data + ['quantity_allocated' => $total, 'status' => $desired <= 0 ? 'cancelled' : ($total >= $desired ? 'allocated' : ($total > 0 ? 'partially_covered' : 'pending')), 'snapshot' => $data + $spec['source'] + ['constraints' => $spec['constraints'], 'contract_quantity' => $data['quantity_required']]]);
                app(PackageRequirementService::class)->saveConstraints('event_requirement', $old->id, $spec['constraints']);
                DB::table('inventory_reservations')->where('event_requirement_id', $old->id)->update(['quantity' => $desired, 'status' => $desired <= 0 ? 'cancelled' : 'active', 'updated_at' => now()]);
                app(AuditService::class)->record($actor, 'event_requirement_reconciled', 'event_requirement', $old->id, ['quantity' => $desired], (array) $old);
            }
            foreach ($existing as $old) {
                if (isset($retained[$old->id])) {
                    continue;
                }
                foreach (DB::table('requirement_allocations')->where('event_requirement_id', $old->id)->whereIn('status', ['reserved', 'picked'])->get() as $allocation) {
                    app(InventorySupplyService::class)->release($allocation, (float) $allocation->quantity, $actor, 'Se retiró el producto del evento.');
                }
                $sent = (float) DB::table('event_dispatch_items as i')->join('event_dispatches as d', 'd.id', '=', 'i.event_dispatch_id')->where('i.event_requirement_id', $old->id)->whereIn('d.status', ['confirmed', 'received', 'closed'])->sum('i.quantity');
                InventoryData::update('event_requirements', $old->id, $sent > 0 ? ['quantity_required' => $sent, 'quantity_allocated' => $sent, 'status' => 'dispatched'] : ['status' => 'cancelled', 'quantity_allocated' => 0]);
                DB::table('inventory_reservations')->where('event_requirement_id', $old->id)->update(['status' => 'cancelled', 'updated_at' => now()]);
                app(AuditService::class)->record($actor, 'event_requirement_retired', 'event_requirement', $old->id, ['delivered' => $sent], (array) $old);
            }

            return $this->list($event->id);
        });
    }

    public function addOperational(int $event, array $data, int $actor): array
    {
        return app(InventoryTransaction::class)->run(function () use ($event, $data, $actor) {
            $row = InventoryData::activeEvent($event);
            $product = InventoryData::get('products', $data['product_id']);
            InventoryData::assert($product->active && ($product->tracks_inventory || ! empty($data['manual_assignment'])) && $product->is_event_usable, 'El artículo no puede asignarse al evento.');
            $this->insert($event, ['requirement_type' => 'specific_product', 'product_id' => $product->id, 'quantity_required' => $data['quantity'], 'allow_substitution' => false, 'metadata' => ['operational_addition' => true]], [], ['product_name' => (new \App\Models\Product((array) $product))->display_name, 'operational_addition' => true, 'reason' => $data['reason'] ?? null, 'notes' => $data['notes'] ?? null, 'added_by' => $actor, 'return_suggested' => (bool) $product->is_returnable]);
            $added = (int) DB::table('event_requirements')->where('event_id', $event)->max('id');
            app(AuditService::class)->record($actor, 'event_operational_requirement_added', 'event', $event, $data);

            return (! empty($data['manual_assignment']) ? $this->list($event) : app(InventorySupplyService::class)->synchronize(Event::findOrFail($event), $actor, $row->inventory_location_id)) + ['added_requirement_id' => $added];
        });
    }

    public function changeQuantity(int $event, int $requirement, float $quantity, int $actor, string $reason): array
    {
        return app(InventoryTransaction::class)->run(function () use ($event, $requirement, $quantity, $actor, $reason) {
            InventoryData::activeEvent($event);
            InventoryData::assert(! app(EventRealPreparation::class)->usesManual($event), 'Edita las cantidades físicas desde las asignaciones reales, conservando el requerimiento contratado.', 'ACTUAL_ASSIGNMENTS_REQUIRE_REVIEW');
            $row = InventoryData::get('event_requirements', $requirement, true);
            abort_unless($row->event_id === $event, 404);
            InventoryData::assert(! in_array($row->status, ['cancelled', 'closed'], true), 'El requerimiento ya está cerrado.');
            $sent = (float) DB::table('event_dispatch_items as i')->join('event_dispatches as d', 'd.id', '=', 'i.event_dispatch_id')->where('i.event_requirement_id', $requirement)->whereIn('d.status', ['confirmed', 'received', 'closed'])->sum('i.quantity');
            $desired = max($sent, $quantity);
            $held = DB::table('requirement_allocations')->where('event_requirement_id', $requirement)->whereIn('status', ['reserved', 'picked'])->orderByRaw("CASE WHEN status = 'reserved' THEN 0 ELSE 1 END")->orderByDesc('id')->get();
            $release = max(0, (float) $held->sum('quantity') + $sent - $desired);
            foreach ($held as $a) {
                if ($release <= 0) {
                    break;
                }$take = min($release, (float) $a->quantity);
                app(InventorySupplyService::class)->release($a, $take, $actor, $reason);
                $release = round($release - $take, 3);
            }
            $total = (float) DB::table('requirement_allocations')->where('event_requirement_id', $requirement)->whereIn('status', ['reserved', 'picked', 'dispatched', 'returned', 'consumed'])->sum('quantity');
            InventoryData::update('event_requirements', $requirement, ['quantity_required' => $desired, 'quantity_allocated' => $total, 'status' => $desired <= 0 ? 'cancelled' : ($total >= $desired ? 'allocated' : ($total > 0 ? 'partially_covered' : 'pending')), 'snapshot' => array_merge(InventoryData::json($row->snapshot), ['last_quantity_reason' => $reason, 'contract_quantity' => $quantity, 'operational_quantity_override' => $quantity, 'template_quantity_at_override' => InventoryData::json($row->snapshot)['template_quantity_at_override'] ?? InventoryData::json($row->snapshot)['quantity_required'] ?? $row->quantity_required])]);
            DB::table('inventory_reservations')->where('event_requirement_id', $requirement)->update(['quantity' => $desired, 'status' => $desired <= 0 ? 'cancelled' : 'active', 'updated_at' => now()]);
            app(AuditService::class)->record($actor, 'event_requirement_quantity_changed', 'event_requirement', $requirement, ['requested_quantity' => $quantity, 'delivered' => $sent, 'quantity_required' => $desired, 'reason' => $reason], (array) $row);

            return app(InventorySupplyService::class)->synchronize(Event::findOrFail($event), $actor);
        });
    }

    private function blueprints(Event $event): array
    {
        $blueprints = [];
        $requirements = app(PackageRequirementService::class);
        $event->load(['packages', 'products', 'equipments']);
        $coveredLegacy = [];
        $coveredQuantities = [];
        foreach ($event->packages as $package) {
            $quantity = (float) ($package->pivot->quantity ?? 1);
            if ($package->pivot->package_version_id) {
                abort_if($quantity < 1 || $quantity > 10000 || floor($quantity) !== $quantity, 422, 'Cantidad de servicios fuera de rango.');
            }
            $versioned = app(\App\Services\Packages\PackageEditions::class)->available();
            $version = $versioned ? ($package->pivot->package_version_id ?? null) : null;
            $contract = $versioned ? InventoryData::json($package->pivot->contract_snapshot) : [];
            $selected = array_column($contract['selected_options'] ?? [], 'key');
            if (! $version && ($contract['provenance'] ?? null) === 'accepted_commercial_quote') {
                continue;
            } // No reliable package version was accepted; regularize explicitly.
            $rows = DB::table('package_requirements')->where('package_id', $package->id)->when($version, fn ($q) => $q->where('package_version_id', $version), fn ($q) => $q->where('active', true)->when($versioned, fn ($q) => $q->whereNull('package_version_id')))->orderBy('sort_order')->get();
            foreach ($rows as $row) {
                if ($version) {
                    abort_if((float) $row->quantity * $quantity > 99999999999.999, 422, 'La cantidad contratada excede el rango.');
                }
                if ($version && ! empty(InventoryData::json($row->metadata)['option_key']) && ! in_array(InventoryData::json($row->metadata)['option_key'], $selected)) {
                    continue;
                }
                if ((InventoryData::json($row->metadata)['required'] ?? true) === false) {
                    if ($row->product_id) {
                        $coveredLegacy[] = $row->product_id;
                        abort_if((float) $row->quantity * $quantity > 99999999999.999, 422, 'La cantidad contratada excede el rango.');
                        $coveredQuantities[$row->product_id] = ($coveredQuantities[$row->product_id] ?? 0) + (float) $row->quantity * $quantity;
                    }

                    continue;
                }
                $constraints = $requirements->constraints('package_requirement', $row->id);
                $categoryId = $row->category_id;
                if ($row->profile_id) {
                    $profile = InventoryData::get('product_profiles', $row->profile_id);
                    InventoryData::assert((bool) $profile->active, 'Perfil inactivo.');
                    $categoryId ??= $profile->category_id;
                    $constraints = array_merge($requirements->constraints('product_profile', $row->profile_id), $constraints);
                }
                $blueprints[] = $this->blueprint([
                    'source_package_requirement_id' => $row->id, 'requirement_type' => $row->requirement_type,
                    ...($version ? ['package_version_id' => $version, 'label' => $row->label, 'description' => $row->description, 'presentation_id' => $row->presentation_id, 'commercial_quantity' => $row->commercial_quantity === null ? null : \App\Services\Mobile\MobileContract::quantity(\App\Services\Mobile\MobileContract::milli($row->commercial_quantity) * (int) $quantity), 'commercial_unit' => $row->commercial_unit, 'requires_validation' => (bool) $row->requires_validation] : []),
                    'product_id' => $row->product_id, 'category_id' => $categoryId, 'profile_id' => $row->profile_id,
                    'quantity_required' => (float) $row->quantity * $quantity, 'reference_value' => $row->reference_value,
                    'value_tolerance' => $row->value_tolerance, 'allow_substitution' => $row->allow_substitution,
                    'selection_strategy' => $row->selection_strategy, 'metadata' => InventoryData::json($row->metadata),
                ], $constraints, ['package_id' => $package->id, 'package_name' => $package->name]);
                if ($row->product_id) {
                    $coveredLegacy[] = $row->product_id;
                    abort_if((float) $row->quantity * $quantity > 99999999999.999, 422, 'La cantidad contratada excede el rango.');
                    $coveredQuantities[$row->product_id] = ($coveredQuantities[$row->product_id] ?? 0) + (float) $row->quantity * $quantity;
                }
            }
        }
        // Preserve custom and old package products; no SKU is inferred from names.
        foreach ($event->products as $product) {
            $required = max(0, (float) $product->pivot->quantity - ($coveredQuantities[$product->id] ?? 0));
            if ($required <= 0) {
                continue;
            }
            $blueprints[] = $this->blueprint([
                'requirement_type' => 'specific_product', 'product_id' => $product->id,
                'quantity_required' => $required, 'allow_substitution' => false,
            ], [], ['product_name' => $product->name, 'legacy_price' => $product->pivot->price]);
        }
        foreach ($event->equipments as $equipment) {
            $product = \App\Models\Product::where('legacy_equipment_id', $equipment->id)->first();
            if ($product && in_array($product->id, $coveredLegacy, true)) {
                continue;
            }
            $blueprints[] = $this->blueprint([
                'requirement_type' => 'equipment', 'product_id' => $product?->id,
                'quantity_required' => (float) $equipment->pivot->quantity, 'allow_substitution' => false,
                'metadata' => ['legacy_equipment_id' => $equipment->id],
            ], [['attribute_code' => 'legacy_equipment_id', 'operator' => '=', 'value' => $equipment->id, 'is_hard_constraint' => true]], ['product_name' => $equipment->name]);
        }

        return $blueprints;
    }

    private function blueprint(array $data, array $constraints, array $source): array
    {
        return compact('data', 'constraints', 'source');
    }

    private function insert(int $eventId, array $data, array $constraints, array $source): void
    {
        if (! empty($data['category_id'])) {
            $source['category_name'] = InventoryData::get('categories', $data['category_id'])->name;
        }
        if (! empty($data['product_id'])) {
            $source['product_name'] ??= InventoryData::get('products', $data['product_id'])->name;
        }
        if (! empty($data['profile_id'])) {
            $source['profile_name'] = InventoryData::get('product_profiles', $data['profile_id'])->name;
        }
        $snapshot = $data + $source + ['constraints' => $constraints];
        if (! empty($data['label'])) {
            $snapshot['product_name'] = $data['label'];
        }
        $values = $data + ['event_id' => $eventId, 'snapshot' => $snapshot];
        if (app(EventRealPreparation::class)->available()) {
            $values['original_snapshot'] = ['provenance' => ! empty($source['operational_addition']) ? 'declared_operational_addition' : 'contract_snapshot', 'observed_at' => now()->toIso8601String(), 'requirement' => $snapshot];
        }
        $id = InventoryData::insert('event_requirements', $values);
        app(PackageRequirementService::class)->saveConstraints('event_requirement', $id, $constraints);
        InventoryData::insert('inventory_reservations', ['reservation_type' => 'requirement', 'event_id' => $eventId, 'event_requirement_id' => $id, 'quantity' => $data['quantity_required'], 'status' => ! empty($data['requires_validation']) ? 'informational' : 'active']);
    }

    public function list(int $eventId): array
    {
        $rows = DB::table('event_requirements')->where('event_id', $eventId)->orderBy('id')->get();
        $constraints = app(PackageRequirementService::class)->constraintsFor('event_requirement', $rows->pluck('id'));

        return $rows->map(function ($row) use ($constraints) {
            $result = (array) $row;
            $result['snapshot'] = InventoryData::json($row->snapshot);
            $result['constraints'] = $constraints[$row->id] ?? [];

            return $result;
        })->all();
    }
}
