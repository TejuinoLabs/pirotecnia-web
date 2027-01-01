<?php

namespace App\Services\Inventory;

use App\Models\Product;
use App\Models\User;
use App\Services\AuthorizationScopes\EventResourceAccess;
use App\Services\AuthorizationScopes\WarehouseScope;
use App\Services\Mobile\MobileContract;
use Illuminate\Support\Facades\DB;

/** Physical checklist only. Does not reserve, count, pick or move inventory. */
class EventPhysicalPreparation
{
    private function fingerprint(array $requirement): string
    {
        return hash('sha256', json_encode(collect($requirement)->only(['id', 'product_id', 'requirement_type', 'quantity_required', 'snapshot', 'constraints'])->all(), JSON_THROW_ON_ERROR));
    }

    /** Link the same native equipment without invalidating its current physical capture. */
    public function linkInventoryReference(int $event, int $id, Product $product): void
    {
        $requirement = collect(app(EventRequirementService::class)->list($event))->firstWhere('id', $id);
        $record = DB::table('event_physical_preparation_items')->where('event_requirement_id', $id)->lockForUpdate()->first();
        $snapshot = $record ? InventoryData::json($record->snapshot) : [];
        $sameEquipment = $product->legacy_equipment_id && (int) $product->legacy_equipment_id === (int) ($requirement['snapshot']['metadata']['legacy_equipment_id'] ?? 0);
        $preserve = $record && hash_equals($record->requirement_fingerprint, $this->fingerprint($requirement))
            && ! $record->prepared_product_id && $sameEquipment && ! $product->tracks_individual_assets && ! ($snapshot['replacement'] ?? false);
        DB::table('event_requirements')->where('id', $id)->update(['product_id' => $product->id, 'updated_at' => now()]);
        if ($preserve) {
            $requirement['product_id'] = $product->id;
            $snapshot['requested_product_id'] = $product->id;
            DB::table('event_physical_preparation_items')->where('id', $record->id)->update([
                'prepared_product_id' => $record->status === 'ready' ? $product->id : null,
                'requirement_fingerprint' => $this->fingerprint($requirement),
                'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR), 'revision' => $record->revision + 1, 'updated_at' => now(),
            ]);
        }
    }

    /** Same fingerprints as the detail, loaded in batches for the daily board. */
    public function summaries(array $ids): array
    {
        $requirements = DB::table('event_requirements')->whereIn('event_id', $ids)->whereNotIn('status', ['cancelled', 'closed'])->orderBy('id')->get();
        $records = DB::table('event_physical_preparation_items')->whereIn('event_requirement_id', $requirements->pluck('id'))->get()->keyBy('event_requirement_id');
        $constraints = app(PackageRequirementService::class)->constraintsFor('event_requirement', $requirements->pluck('id'));
        $products = Product::whereIn('id', $requirements->pluck('product_id')->merge($records->pluck('prepared_product_id'))->filter()->unique())->get(['id', 'tracks_individual_assets'])->keyBy('id');
        $result = array_fill_keys($ids, []);
        foreach ($requirements as $requirement) {
            $row = (array) $requirement;
            $row['snapshot'] = InventoryData::json($requirement->snapshot);
            $row['constraints'] = $constraints[$requirement->id] ?? [];
            $record = $records[$requirement->id] ?? null;
            $current = $record && hash_equals($record->requirement_fingerprint, $this->fingerprint($row));
            $snapshot = $record ? InventoryData::json($record->snapshot) : [];
            $state = $this->state($record, $current, $requirement->quantity_required, $snapshot, (bool) ($products[$record?->prepared_product_id ?? $requirement->product_id] ?? null)?->tracks_individual_assets);
            if (! $record && ! $requirement->product_id && empty($row['snapshot']['metadata']['legacy_equipment_id'])) {
                $state = 'unassigned';
            }
            $result[$requirement->event_id][] = ['preparation_state' => $state];
        }
        foreach ($result as &$rows) {
            $rows = $this->summary($rows);
        }

        return $result;
    }

    public function show(int $eventId): array
    {
        $event = InventoryData::get('events', $eventId);
        $actor = auth()->user();
        if ($actor && app(InventoryAccess::class)->allows($actor, 'events.prepare')) {
            app(InventoryAccess::class)->authorize($actor, 'events.preparation.view');
        }
        if ($actor) {
            app(WarehouseScope::class)->event($actor, $eventId);
        }
        $requirements = collect(app(EventRequirementService::class)->list($eventId))->reject(fn ($r) => in_array($r['status'], ['cancelled', 'closed']))->sortBy('id')->values();
        $records = DB::table('event_physical_preparation_items')->whereIn('event_requirement_id', $requirements->pluck('id'))->get()->keyBy('event_requirement_id');
        $products = Product::whereIn('id', $requirements->pluck('product_id')->merge($records->pluck('prepared_product_id'))->filter()->unique())->get()->keyBy('id');
        $legacyIds = $requirements->map(fn ($r) => $r['snapshot']['metadata']['legacy_equipment_id'] ?? null)->filter();
        $equipment = DB::table('equipments')->whereIn('id', $legacyIds)->get()->keyBy('id');
        $roles = DB::table('product_roles')->whereIn('id', $products->pluck('product_role_id'))->pluck('name', 'id');
        $rows = $requirements->map(function ($r) use ($records, $products, $equipment, $roles, $event) {
            $record = $records[$r['id']] ?? null;
            $fingerprint = $this->fingerprint($r);
            $current = $record && hash_equals($record->requirement_fingerprint, $fingerprint);
            $snapshot = $record ? InventoryData::json($record->snapshot) : [];
            $product = $products[$r['product_id']] ?? null;
            $selected = $current ? ($products[$record->prepared_product_id] ?? null) : null;
            $legacyId = $r['snapshot']['metadata']['legacy_equipment_id'] ?? null;
            $legacy = $equipment[$legacyId] ?? null;
            $category = isset($r['snapshot']['kit_loan_id']) ? 'Kits' : ($r['requirement_type'] === 'equipment' ? 'Equipos y herramientas' : ($roles[$product?->product_role_id] ?? 'Productos y consumibles'));
            $needsIdentity = (bool) ($selected ?? $product)?->tracks_individual_assets;
            $state = $this->state($record, $current, $r['quantity_required'], $snapshot, $needsIdentity);
            if (! $record && ! $product && ! $legacy) {
                $state = 'unassigned';
            }
            $prepared = $current ? MobileContract::milli($record->prepared_quantity ?? 0) : 0;
            $extra = ['record_id' => $record?->id, 'record_revision' => $record?->revision ?? 0, 'captured_by' => $record?->prepared_by, 'captured_at' => MobileContract::utc($record?->updated_at), 'evidence_version' => $record?->evidence_version ?? 1,
                'requirement_type' => $r['requirement_type'], 'category' => $category, 'legacy_equipment_id' => $legacy?->id,
                'can_prepare' => (bool) ($product || $selected || $legacy), 'assignment_reason' => $product || $selected || $legacy ? null : 'Selecciona una referencia compatible para registrar lo preparado.',
                'preparation_block_reason' => $state === 'incident' ? (! $current ? 'Cambió el requerimiento. Revisa la partida de nuevo.' : (($snapshot['replacement'] ?? false) ? 'La sustitución necesita revisión antes de completar la preparación.' : 'Selecciona una identidad registrada por cada unidad preparada.')) : null,
                'tracks_individual_assets' => $needsIdentity, 'preparation_state' => $state, 'notes' => $current ? ($snapshot['notes'] ?? '') : '',
                'selected_asset_ids' => $current ? ($snapshot['asset_ids'] ?? []) : [], 'prepared_assets' => $current ? ($snapshot['assets'] ?? []) : [],
                'pending_quantity' => MobileContract::quantity(max(0, MobileContract::milli($r['quantity_required']) - $prepared)),
                'inventory_url' => url('/inventory').'?preparation_event='.$event->id.'&preparation_requirement='.$r['id']];

            return ['id' => $r['id'], 'product_id' => $r['product_id'], 'name' => $product?->display_name ?? $r['snapshot']['product_name'] ?? $r['snapshot']['profile_name'] ?? $r['snapshot']['category_name'] ?? 'Producto por definir', 'quantity' => (float) $r['quantity_required'], 'unit' => ($product ?? $selected)?->unit ?? $legacy?->unit ?? 'unidades', 'status' => $current ? $record->status : 'pending', 'prepared_product_id' => $current ? $record->prepared_product_id : null, 'prepared_name' => $current ? ($snapshot['prepared_name'] ?? null) : null, 'prepared_quantity' => $current && $record->prepared_quantity !== null ? MobileContract::quantity(MobileContract::milli($record->prepared_quantity)) : null, 'replacement' => $current && ($snapshot['replacement'] ?? false), 'expected_fingerprint' => hash('sha256', $fingerprint.':'.($record?->revision ?? 0)), 'needs_review' => $record && ! $current] + $extra;
        })->all();
        $categories = collect($rows)->groupBy('category')->map(fn ($items, $name) => ['name' => $name] + $this->summary($items->all()))->values()->all();

        return ['operations' => app(EventPreparationOperations::class)->context($event, $actor), 'event' => $actor && (! app(InventoryAccess::class)->allowsEvent($actor, 'events.financial.manage', $eventId) || ! app(EventResourceAccess::class)->authorize($actor, $eventId)) ? app(EventResourceAccess::class)->operational($event) : (array) $event, 'requirements' => $rows, 'mutable' => ! in_array($event->status, ['closed', 'cancelled', 'draft', 'quote', 'quotation']) && in_array($event->logistics_status, ['pending', 'reserved', 'preparing', 'ready']), 'summary' => $this->summary($rows), 'categories' => $categories];
    }

    private function state(?object $record, bool $current, mixed $required, array $snapshot, bool $identified = false): string
    {
        if ($record && ! $current) {
            return 'incident';
        }
        if (! $record || $record->status === 'pending') {
            return 'pending';
        }
        if ($record->status === 'unavailable') {
            return 'missing';
        }
        if ($identified && count($snapshot['asset_ids'] ?? []) * 1000 !== MobileContract::milli($record->prepared_quantity ?? 0)) {
            return 'incident';
        }
        if ($snapshot['replacement'] ?? false) {
            return 'incident';
        }

        return MobileContract::milli($record->prepared_quantity ?? 0) >= MobileContract::milli($required) ? 'prepared' : 'partial';
    }

    private function summary(array $rows): array
    {
        $counts = array_count_values(array_column($rows, 'preparation_state'));
        $total = count($rows);
        $ready = $counts['prepared'] ?? 0;

        return ['total' => $total, 'ready' => $ready, 'pending' => $total - $ready, 'partial' => $counts['partial'] ?? 0, 'missing' => $counts['missing'] ?? 0, 'unassigned' => $counts['unassigned'] ?? 0, 'incidents' => $counts['incident'] ?? 0, 'not_started' => $counts['pending'] ?? 0, 'percent' => $total ? (int) round($ready / $total * 100) : 0];
    }

    public function authorizeCapture(User $actor, array $data, ?int $requirementId = null): void
    {
        $access = app(InventoryAccess::class);
        $eventId = $requirementId ? (int) DB::table('event_requirements')->where('id', $requirementId)->value('event_id') : 0;
        abort_if(request()->route('event') && (int) request()->route('event') !== $eventId, 404);
        $access->authorizeEvent($actor, 'events.preparation.edit', $eventId);
        $old = $requirementId ? DB::table('event_physical_preparation_items')->where('event_requirement_id', $requirementId)->first() : null;
        if (! $requirementId || ($data['status'] ?? 'pending') !== ($old?->status ?? 'pending') || (array_key_exists('quantity', $data) && MobileContract::milli($data['quantity'] ?? 0) !== MobileContract::milli($old?->prepared_quantity ?? 0))) {
            $access->authorizeEvent($actor, 'events.preparation.quantities', $eventId);
        }
        if (($data['status'] ?? null) === 'unavailable') {
            $access->authorizeEvent($actor, 'events.preparation.shortages', $eventId);
        }
        if (array_key_exists('notes', $data)) {
            $access->authorizeEvent($actor, 'events.preparation.notes', $eventId);
        }
        $snapshot = $old ? InventoryData::json($old->snapshot) : [];
        if ((isset($data['product_id']) && (int) $data['product_id'] !== (int) $old?->prepared_product_id) || (isset($data['asset_ids']) && $data['asset_ids'] !== ($snapshot['asset_ids'] ?? [])) || (isset($data['asset_codes']) && $data['asset_codes'] !== array_column($snapshot['assets'] ?? [], 'code'))) {
            $access->authorizeEvent($actor, 'events.preparation.equipment', $eventId);
        }
    }

    public function save(int $eventId, int $requirementId, array $data, User $actor): array
    {
        app(InventoryAccess::class)->authorizeEvent($actor, 'events.preparation.edit', $eventId);
        $this->authorizeCapture($actor, $data, $requirementId);
        app(WarehouseScope::class)->event($actor, $eventId);

        return app(InventoryTransaction::class)->run(function () use ($eventId, $requirementId, $data, $actor) {
            $event = InventoryData::activeEvent($eventId); // Serializes checklist changes for the whole event.
            $current = $this->show($eventId);
            InventoryData::assert($current['mutable'], 'Este evento ya no permite editar la preparación física.');
            $row = collect($current['requirements'])->firstWhere('id', $requirementId);
            abort_unless($row, 404);
            InventoryData::assert(! app(EventRealPreparation::class)->usesManual($eventId) || $row['tracks_individual_assets'], 'Registra este producto desde la preparación real; la captura anterior se conserva como antecedente.', 'ACTUAL_ASSIGNMENTS_REQUIRE_REVIEW');
            InventoryData::assert(hash_equals($row['expected_fingerprint'], $data['expected_fingerprint']), 'El producto o su preparación cambió. Actualiza la pantalla antes de volver a guardar.', 'PHYSICAL_PREPARATION_CHANGED');
            $requirement = collect(app(EventRequirementService::class)->list($eventId))->firstWhere('id', $requirementId);
            $old = DB::table('event_physical_preparation_items')->where('event_requirement_id', $requirementId)->first();
            $productId = $data['status'] === 'ready' ? ($data['product_id'] ?? $row['prepared_product_id'] ?? $row['product_id']) : null;
            $product = $productId ? Product::find($productId) : null;
            $legacy = $row['legacy_equipment_id'];
            InventoryData::assert($data['status'] !== 'ready' || $product !== null || $legacy, 'Selecciona la referencia compatible que preparaste físicamente.');
            InventoryData::assert(! $product || ($product->active && $product->is_event_usable), 'El artículo está inactivo o no está habilitado para eventos.');
            $replacement = $product && (($row['product_id'] && (int) $product->id !== (int) $row['product_id']) || ($legacy && (int) $product->legacy_equipment_id !== (int) $legacy));
            $quantity = $data['status'] === 'ready' ? ($data['quantity'] ?? $row['quantity']) : null;
            InventoryData::assert($quantity === null || MobileContract::milli($quantity) > 0, 'Registra una cantidad preparada mayor que cero.');
            InventoryData::assert($quantity === null || $replacement || MobileContract::milli($quantity) <= MobileContract::milli($row['quantity']), 'La cantidad preparada excede lo requerido; agrega el material adicional con su motivo.');
            $assets = $data['status'] === 'ready' ? $this->selectAssets($event, $requirementId, $product, $quantity, $data, $actor) : [];
            if ($data['status'] === 'ready' && ! $row['product_id'] && ! $legacy) {
                $candidate = collect($this->options($eventId, $requirementId, $actor)['products'])->firstWhere('product_id', $product?->id);
                InventoryData::assert($candidate && $candidate['compatible'], 'La referencia no cumple las reglas de este requerimiento.');
            }
            $previous = $old ? InventoryData::json($old->snapshot) : [];
            $snapshot = ['requested_product_id' => $row['product_id'], 'requested_name' => $row['name'], 'requested_quantity' => $row['quantity'], 'prepared_name' => $product?->display_name ?? ($legacy ? $row['name'] : null), 'replacement' => (bool) $replacement,
                'legacy_equipment_id' => $legacy, 'notes' => $data['notes'] ?? $previous['notes'] ?? '', 'asset_ids' => array_column($assets, 'id'), 'assets' => $assets];
            $values = ['status' => $data['status'], 'prepared_product_id' => $product?->id, 'prepared_quantity' => $quantity, 'requirement_fingerprint' => $this->fingerprint($requirement), 'snapshot' => json_encode($snapshot, JSON_THROW_ON_ERROR), 'prepared_by' => $actor->id, 'revision' => ($old?->revision ?? 0) + 1, 'updated_at' => now()];
            DB::table('event_physical_preparation_items')->updateOrInsert(['event_requirement_id' => $requirementId], $values + ['created_at' => $old?->created_at ?? now()]);
            if ($old && ($old->status !== $values['status'] || (string) $old->prepared_quantity !== (string) $values['prepared_quantity'] || (int) $old->prepared_product_id !== (int) $values['prepared_product_id'] || InventoryData::json($old->snapshot) !== $snapshot)) {
                app(\App\Services\Events\EventTechnicianSheet::class)->invalidate($eventId, $requirementId, $actor, $data['notes'] ?? null);
            }
            app(AuditService::class)->record($actor->id, 'physical_preparation_recorded', 'event_requirement', $requirementId, $values + ['event_id' => $eventId], $old ? (array) $old : []);
            $after = $this->show($eventId);
            $complete = $after['summary']['total'] > 0 && $after['summary']['pending'] === 0;
            $preparation = DB::table('event_preparations')->where('event_id', $eventId)->first();
            DB::table('event_preparations')->updateOrInsert(['event_id' => $eventId], ['status' => $complete ? 'ready' : 'in_progress', 'responsible_id' => $preparation?->responsible_id ?? $actor->id, 'started_at' => $preparation?->started_at ?? now(), 'completed_at' => $complete ? now() : null, 'created_at' => $preparation?->created_at ?? now(), 'updated_at' => now()]);
            InventoryData::update('events', $eventId, ['logistics_status' => $complete ? 'ready' : 'preparing', 'preparation_version' => $event->preparation_version + 1]);

            return $this->show($eventId);
        });
    }

    public function options(int $eventId, int $requirementId, User $actor): array
    {
        if (! app(\App\Services\Authorization\AuthorizationService::class)->scoped($actor)) {
            app(InventoryAccess::class)->authorize($actor, 'events.preparation.availability');
            app(InventoryAccess::class)->authorize($actor, 'events.preparation.view');
        } else {
            app(PreparationInventoryResolution::class)->show($actor, $eventId, $requirementId);
        }
        app(WarehouseScope::class)->event($actor, $eventId);
        $event = InventoryData::get('events', $eventId);
        $requirement = InventoryData::get('event_requirements', $requirementId);
        abort_unless((int) $requirement->event_id === $eventId, 404);
        $location = app(WarehouseScope::class)->location($actor, $event->inventory_location_id);
        $candidates = app(EventPreparationOverview::class)->candidates($event, $requirement, $location);
        $products = collect($candidates)->map(fn ($p) => collect($p)->only(['product_id', 'name', 'sku', 'compatible', 'inventory', 'explanation'])->all())->values()->all();
        $productIds = array_column($products, 'product_id');
        $aliases = DB::table('inventory_product_aliases')->whereIn('product_id', $productIds)->where('active', true)->get(['product_id', 'alias'])->groupBy('product_id');
        $presentations = DB::table('product_presentations')->whereIn('product_id', $productIds)->get(['product_id', 'name', 'sku', 'qr_code'])->groupBy('product_id');
        $families = DB::table('product_family_product as p')->join('product_families as f', 'f.id', '=', 'p.family_id')->whereIn('p.product_id', $productIds)->get(['p.product_id', 'f.name'])->groupBy('product_id');
        $categories = DB::table('products as p')->join('categories as c', 'c.id', '=', 'p.category_id')->whereIn('p.id', $productIds)->pluck('c.name', 'p.id');
        $products = array_map(function ($row) use ($aliases, $presentations, $families, $categories) {
            $id = $row['product_id'];
            $p = $presentations[$id] ?? collect();

            return $row + ['search_terms' => implode(' ', [$categories[$id] ?? '', ...($aliases[$id] ?? collect())->pluck('alias')->all(), ...($families[$id] ?? collect())->pluck('name')->all(), ...$p->pluck('name')->all(), ...$p->pluck('sku')->all(), ...$p->pluck('qr_code')->all()])];
        }, $products);
        $ids = collect($products)->where('compatible', true)->pluck('product_id');
        if ($requirement->product_id) {
            $ids->push($requirement->product_id);
        }
        $assets = DB::table('inventory_assets')->whereIn('product_id', $ids->unique())->where('location_id', $location)->whereNull('responsible_id')->whereNull('handoff_item_hold_id')->where('condition', 'good')->orderBy('code')->limit(200)->get(['id', 'product_id', 'code', 'serial_number'])->map(fn ($a) => (array) $a)->all();

        return ['products' => $products, 'assets' => $assets, 'note' => 'Identificar no registra entrega ni reserva adicional. La disponibilidad se valida de nuevo al guardar y entregar.'];
    }

    private function selectAssets(object $event, int $requirementId, ?Product $product, mixed $quantity, array $data, User $actor): array
    {
        $ids = $data['asset_ids'] ?? [];
        if (! empty($data['asset_codes'])) {
            InventoryData::assert(! $ids, 'Usa selección o códigos, no ambas capturas.');
            $found = DB::table('inventory_assets')->where('product_id', $product?->id)->where(fn ($q) => $q->whereIn('code', $data['asset_codes'])->orWhereIn('serial_number', $data['asset_codes']))->pluck('id')->all();
            InventoryData::assert(count($found) === count($data['asset_codes']), 'Un código no identifica una unidad única de este artículo.');
            $ids = $found;
        }
        if ($product?->tracks_individual_assets || $ids) {
            InventoryData::assert(count($ids) * 1000 === MobileContract::milli($quantity), 'Selecciona una unidad registrada por cada equipo preparado. Puedes usar sus códigos manuales.');
        }
        if (! $ids) {
            return [];
        }
        $assets = DB::table('inventory_assets')->whereIn('id', $ids)->where('product_id', $product?->id)->where('location_id', app(WarehouseScope::class)->location($actor, $event->inventory_location_id))->whereNull('responsible_id')->whereNull('handoff_item_hold_id')->where('condition', 'good')->lockForUpdate()->get();
        InventoryData::assert($assets->count() === count($ids), 'Una unidad está ocupada, dañada o pertenece a otro artículo o almacén.');
        $others = DB::table('event_physical_preparation_items as p')->join('event_requirements as r', 'r.id', '=', 'p.event_requirement_id')->join('events as e', 'e.id', '=', 'r.event_id')->where('p.event_requirement_id', '!=', $requirementId)->where('p.prepared_product_id', $product->id)->where('p.status', 'ready')->whereNotIn('r.status', ['cancelled', 'closed'])->whereIn('e.logistics_status', ['pending', 'reserved', 'preparing', 'ready'])->get(['p.snapshot']);
        foreach ($others as $other) {
            MobileContract::conflict(! array_intersect($ids, InventoryData::json($other->snapshot)['asset_ids'] ?? []), 'Una unidad está seleccionada en otra preparación. Revisa su asignación.', 'PREPARATION_ASSET_CONFLICT');
        }

        return $assets->map(fn ($a) => collect((array) $a)->only(['id', 'code', 'serial_number'])->all())->all();
    }
}
