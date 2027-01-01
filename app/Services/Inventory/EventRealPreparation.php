<?php

namespace App\Services\Inventory;

use App\Models\Product;
use App\Models\ProductPresentation;
use App\Models\User;
use App\Services\AuthorizationScopes\WarehouseScope;
use App\Services\Mobile\MobileContract;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

/** Manual physical assignments over the existing reservations, pickings and custody ledger. */
final class EventRealPreparation
{
    private ?bool $available = null;

    public const ACTIONS = ['validate_real', 'add_requirement_real', 'allocate_real', 'update_real', 'prepare_real', 'release_real', 'unavailable_real', 'ready_real', 'departure_real', 'reconcile_real'];

    private const LIVE = ['reserved', 'picked', 'dispatched', 'returned', 'consumed'];

    public function available(): bool
    {
        return $this->available ??= Schema::hasColumn('event_requirements', 'original_snapshot');
    }

    public function usesManual(int $event): bool
    {
        if (app(EventRequirementValidation::class)->available() && DB::table('event_requirements')->where('event_id', $event)->where('requires_validation', true)->exists()) {
            return true;
        }

        return $this->available() && DB::table('requirement_allocations')->whereIn('event_requirement_id', DB::table('event_requirements')->where('event_id', $event)->select('id'))->where('manual_assignment', true)->exists();
    }

    public function tracksDispatch(object $item): bool
    {
        if (! $this->available()) {
            return true;
        }

        return (bool) (DB::table('requirement_allocations')->where('id', $item->requirement_allocation_id)->value('stock_tracked') ?? true);
    }

    private function authorize(User $actor, int $event): void
    {
        app(InventoryAccess::class)->authorizeEvent($actor, 'events.preparation.view', $event);
        app(WarehouseScope::class)->event($actor, $event);
    }

    public function locations(User $actor)
    {
        $scope = app(WarehouseScope::class);

        return DB::table('inventory_locations')->where('active', true)->where('type', 'warehouse')
            ->when($scope->restricted($actor), fn ($q) => $q->whereIn('id', $scope->ids($actor)))->orderBy('name')->get(['id', 'name']);
    }

    private function original(object $row): array
    {
        return InventoryData::json($row->original_snapshot ?? null) ?: ['provenance' => 'existing_record_not_original_contract', 'observed_at' => null, 'requirement' => InventoryData::json($row->snapshot)];
    }

    private function freeze(object $row): void
    {
        if (! $row->original_snapshot) {
            InventoryData::update('event_requirements', $row->id, ['original_snapshot' => ['provenance' => 'existing_record_at_adoption', 'observed_at' => now()->toIso8601String(), 'requirement' => InventoryData::json($row->snapshot)]]);
        }
    }

    public function search(User $actor, int $event, array $input): array
    {
        $this->authorize($actor, $event);
        abort_unless($this->available(), 503, 'Actualiza el esquema para utilizar asignaciones reales.');
        $v = Validator::make($input, ['q' => 'nullable|string|max:255', 'scan_code' => 'nullable|string|max:255', 'scan_format' => 'nullable|in:exact,ean_13,upc_a,upc_e', 'warehouse_location_id' => 'required|integer|exists:inventory_locations,id', 'page' => 'sometimes|integer|min:1'])->validate();
        app(WarehouseScope::class)->assert($actor, $v['warehouse_location_id']);
        $location = InventoryData::get('inventory_locations', $v['warehouse_location_id']);
        InventoryData::assert($location->active && $location->type === 'warehouse', 'Selecciona un almacén activo.');
        $query = Product::where('active', true)->where('is_event_usable', true);
        $identity = null;
        if (! empty($v['scan_code'])) {
            $identity = app(ProductIdentifierLookup::class)->resolve($v['scan_code'], $v['scan_format'] ?? 'exact');
            if ($identity['status'] !== 'recognized') {
                return ['products' => [], 'identity' => $identity, 'page' => 1, 'last_page' => 1];
            }
            $query->whereKey($identity['identity']['product_id']);
        } else {
            $query = app(\App\Services\Products\ProductSearch::class)->apply($query, $v['q'] ?? '');
        }
        $page = $query->orderBy('id')->paginate(15);
        $products = $page->getCollection();
        $presentations = ProductPresentation::whereIn('inventory_product_id', $products->pluck('id'))->where('is_active', true)->orderBy('id')->get()->groupBy('inventory_product_id');
        app(ProductMatcherService::class)->loadAttributes($products);
        $context = app(InventoryAvailabilityService::class)->context($location->id, productIds: $products->pluck('id'));
        $photos = app(\App\Services\Admin\AdminMediaService::class)->productPhotoSources($products);

        return ['products' => $products->map(function ($p) use ($location, $context, $presentations, $photos, $identity) {
            $stock = app(InventoryAvailabilityService::class)->stock($p, $location->id, demandProjection: [], context: $context);

            return ['id' => $p->id, 'name' => $p->display_name, 'sku' => $p->sku, 'unit' => $p->unit, 'image_url' => app(\App\Services\Admin\AdminMediaService::class)->present($photos[$p->id] ?? null),
                'presentations' => ($presentations[$p->id] ?? collect())->map(fn ($v) => ['id' => $v->id, 'name' => $v->name, 'sku' => $v->sku])->values()->all(),
                'identified_presentation_id' => $identity['identity']['presentation_id'] ?? null, 'warehouse' => ['id' => $location->id, 'name' => $location->name],
                'quantity_precision' => app(\App\Services\Mobile\MobileDispatchService::class)->precision($p), 'tracks_inventory' => (bool) $p->tracks_inventory, 'requires_asset_identity' => (bool) ($p->tracks_individual_assets || $p->hybrid_asset_tracking),
                'inventory_verified' => $p->tracks_inventory && $stock['physical_stock_known'] && ! $stock['needs_reconciliation'],
                'physical' => $p->tracks_inventory && $stock['physical_stock_known'] ? number_format($stock['physical_stock'], 3, '.', '') : null,
                'reserved' => $p->tracks_inventory ? number_format($stock['reserved_stock'], 3, '.', '') : null,
                'available' => $p->tracks_inventory && $stock['physical_stock_known'] && ! $stock['needs_reconciliation'] ? number_format($stock['available_stock'], 3, '.', '') : null,
                'warning' => $p->tracks_inventory ? null : 'Sin control de inventario: disponibilidad no verificada. No crea existencias ni reservas físicas.'];
        })->all(), 'identity' => $identity, 'page' => $page->currentPage(), 'last_page' => $page->lastPage()];
    }

    public function show(User $actor, int $event): array
    {
        $this->authorize($actor, $event);
        abort_unless($this->available(), 503, 'Actualiza el esquema para utilizar asignaciones reales.');
        $row = InventoryData::get('events', $event);
        $data = $this->project($event);
        $can = fn ($permission) => app(InventoryAccess::class)->allowsEvent($actor, $permission, $event);
        $mutable = ! in_array($row->status, ['cancelled', 'closed', 'draft', 'quote', 'quotation']) && $row->logistics_status !== 'closed';
        $data['event'] = ['id' => $row->id, 'name' => $row->client_name, 'date' => $row->event_date ?? $row->date, 'technician_id' => $row->responsible_technician_id, 'technician' => $row->responsible_technician_id ? DB::table('users')->where('id', $row->responsible_technician_id)->value('name') : null, 'departure_id' => $row->active_departure_id, 'commercial_status' => $row->status];
        $data['version'] = $data['ledger_version'];
        unset($data['ledger_version']);
        $data['history'] = $can('events.preparation.history') ? DB::table('inventory_audits as a')->leftJoin('users as u', 'u.id', '=', 'a.actor_id')->where(function ($q) use ($event) {
            $q->where(fn ($q) => $q->where('entity_type', 'event')->where('entity_id', $event))->orWhere(fn ($q) => $q->where('entity_type', 'requirement_allocation')->whereIn('entity_id', DB::table('requirement_allocations')->whereIn('event_requirement_id', DB::table('event_requirements')->where('event_id', $event)->select('id'))->select('id')));
        })->orderByDesc('a.id')->limit(100)->get(['a.id', 'a.action', 'a.entity_type', 'a.entity_id', 'a.created_at', 'a.old_values', 'a.new_values', 'u.name as actor'])->map(fn ($h) => ['id' => $h->id, 'action' => $h->action, 'actor' => $h->actor, 'at' => $h->created_at, 'entity' => $h->entity_id, 'before' => collect(InventoryData::json($h->old_values))->only(['status', 'quantity', 'product_id', 'presentation_id', 'warehouse_location_id'])->all(), 'after' => collect(InventoryData::json($h->new_values))->only(['status', 'quantity', 'covers_quantity', 'product_id', 'presentation_id', 'reason', 'kind'])->all()])->all() : [];
        $data['contracted_services'] = app(\App\Services\Packages\PackageContracts::class)->forEvent($event);
        $data['locations'] = $this->locations($actor)->all();
        $data['allowed_actions'] = [
            'validate_real' => $mutable && $can('events.preparation.finalize'), 'add_requirement_real' => $mutable && $can('events.preparation.extras') && $can('events.preparation.edit'), 'validate_without_products' => $mutable && $can('events.supervise'),
            'update_real' => $mutable && $can('events.preparation.edit') && $can('events.preparation.equipment') && $can('events.preparation.quantities'),
            'allocate_real' => $mutable && $can('events.preparation.edit') && $can('events.preparation.equipment') && $can('events.preparation.quantities'),
            'prepare_real' => $mutable && $can('events.preparation.edit') && $can('events.preparation.quantities'),
            'release_real' => $mutable && $can('events.preparation.edit'), 'unavailable_real' => $mutable && $can('events.preparation.shortages'),
            'ready_real' => $mutable && $can('events.preparation.finalize'), 'departure_real' => $mutable && $can('events.preparation.deliver') && $can('events.prepare'),
            'reconcile_real' => $mutable && $can('inventory.return'), 'extras' => $mutable && $can('events.preparation.extras'), 'cancel_requirement' => $mutable && $can('events.manage')];
        $visible = $data['locations'];
        $ids = array_column(array_map(fn ($v) => (array) $v, $visible), 'id');
        foreach ($data['requirements'] as &$requirement) {
            foreach ($requirement['assignments'] as &$assignment) {
                if (! in_array($assignment['warehouse_id'], $ids)) {
                    $assignment['editable'] = false;
                    $assignment['can_prepare'] = false;
                    $assignment['warehouse'] = 'Otro almacén autorizado';
                }
            }
        }
        unset($assignment, $requirement);
        if (app(\App\Services\Authorization\AuthorizationService::class)->canViewCosts($actor)) {
            $data['costs'] = ['planned' => null, 'actual' => null, 'profitability' => null, 'notice' => 'No existe costo histórico por movimiento en este ledger. Consulta los registros financieros autorizados; no se usan precios actuales como costo histórico.'];
        }

        return $data;
    }

    /** Read-only reconciliation of the existing ledger, including old allocations. */
    public function project(int $event): array
    {
        $requirements = DB::table('event_requirements')->where('event_id', $event)->orderBy('id')->get();
        $allocations = DB::table('requirement_allocations as a')->join('products as p', 'p.id', '=', 'a.product_id')->join('inventory_locations as l', 'l.id', '=', 'a.warehouse_location_id')
            ->leftJoin('product_presentations as v', 'v.id', '=', 'a.presentation_id')->whereIn('a.event_requirement_id', $requirements->pluck('id'))->orderBy('a.id')
            ->get(['a.*', 'p.name as physical_name', 'p.catalog_name', 'p.sku', 'p.unit', 'p.is_returnable', 'p.tracks_individual_assets', 'l.name as warehouse_name', 'v.name as presentation_name']);
        $picks = DB::table('event_picking_items as i')->join('event_pickings as p', 'p.id', '=', 'i.event_picking_id')->where('p.event_id', $event)->where('p.status', 'completed')->where('i.status', 'confirmed')->orderBy('i.id')->get(['i.*'])->keyBy('requirement_allocation_id');
        $dispatches = DB::table('event_dispatch_items as i')->join('event_dispatches as d', 'd.id', '=', 'i.event_dispatch_id')->where('d.event_id', $event)->whereIn('d.status', ['confirmed', 'received', 'closed'])->orderBy('i.id')->get(['i.*', 'd.status as dispatch_status', 'd.technician_id'])->groupBy('requirement_allocation_id');
        $dispatchIds = $dispatches->flatten()->pluck('id');
        $returns = DB::table('event_return_items as i')->join('event_returns as r', 'r.id', '=', 'i.event_return_id')->where('r.event_id', $event)->where('r.status', 'confirmed')->orderBy('i.id')->get(['i.*'])->groupBy('dispatch_item_id');
        $custody = DB::table('event_custody_movements')->whereIn('dispatch_item_id', $dispatchIds)->orderBy('id')->get()->groupBy('dispatch_item_id');
        $receipts = DB::table('technician_receipt_items')->whereIn('dispatch_item_id', $dispatchIds)->orderBy('id')->get()->groupBy('dispatch_item_id');
        $validationService = app(EventRequirementValidation::class);
        $validations = $validationService->latest($requirements->pluck('id')->all());
        $administrativeOnly = true;
        $rows = [];
        $ready = 0;
        $pendingSettlement = 0;
        $totalDelivered = 0;
        $unavailable = 0;
        $held = 0;
        foreach ($requirements as $r) {
            $assigned = 0;
            $prepared = 0;
            $deliveredCoverage = 0;
            $entries = [];
            foreach ($allocations->where('event_requirement_id', $r->id) as $a) {
                $actualSnapshot = InventoryData::json($a->actual_snapshot);
                $active = in_array($a->status, self::LIVE);
                $q = MobileContract::milli($a->quantity);
                $cover = MobileContract::milli($a->requirement_quantity ?? $a->quantity);
                $delivered = 0;
                $received = 0;
                $consumed = 0;
                $returned = 0;
                $damaged = 0;
                $lost = 0;
                foreach ($dispatches[$a->id] ?? [] as $item) {
                    $delivered += MobileContract::milli($item->quantity);
                    foreach ($receipts[$item->id] ?? [] as $receipt) {
                        $received += MobileContract::milli($receipt->received_quantity);
                    }
                    foreach ($returns[$item->id] ?? [] as $line) {
                        $consumed += MobileContract::milli($line->quantity_consumed);
                        $returned += MobileContract::milli($line->quantity_returned);
                        $damaged += MobileContract::milli($line->quantity_damaged);
                        $lost += MobileContract::milli($line->quantity_lost);
                    }
                    foreach ($custody[$item->id] ?? [] as $move) {
                        $amount = MobileContract::milli($move->quantity);
                        if ($move->to_stage === 'consumption') {
                            $consumed += $amount;
                        } elseif ($move->to_stage === 'storage') {
                            $returned += $amount;
                        } elseif ($move->to_stage === 'quarantine') {
                            $damaged += $amount;
                        } elseif ($move->to_stage === 'loss') {
                            $lost += $amount;
                        }
                    }
                }
                $picked = isset($picks[$a->id]) ? MobileContract::milli($picks[$a->id]->quantity_picked) : 0;
                if ($active) {
                    $assigned += $cover;
                    $prepared += $q > 0 ? MobileContract::portion($cover, min($q, max($picked, $delivered)), $q) : 0;
                    $deliveredCoverage += $q > 0 ? MobileContract::portion($cover, min($q, $delivered), $q) : 0;
                }
                $pending = max(0, $delivered - $consumed - $returned - $damaged - $lost);
                $pendingSettlement += $pending;
                $totalDelivered += $delivered;
                if (in_array($a->status, ['reserved', 'picked'])) {
                    $held++;
                }
                $entries[] = ['id' => $a->id, 'product_id' => $a->product_id, 'presentation_id' => $a->presentation_id, 'name' => $actualSnapshot['name'] ?? ($a->catalog_name ?: $a->physical_name), 'sku' => $actualSnapshot['sku'] ?? $a->sku,
                    'presentation' => $actualSnapshot['presentation'] ?? ($a->presentation_name ?: $a->unit), 'unit' => $actualSnapshot['unit'] ?? $a->unit, 'quantity' => MobileContract::quantity($q), 'covers_quantity' => MobileContract::quantity($cover), 'kind' => $a->assignment_kind ?: 'direct', 'reason' => $a->assignment_reason ?: $a->notes,
                    'reserved' => $a->stock_tracked && in_array($a->status, ['reserved', 'picked']) ? MobileContract::quantity($q) : '0.000', 'prepared' => MobileContract::quantity($active ? max($picked, $delivered) : 0),
                    'delivered' => MobileContract::quantity($delivered), 'received' => MobileContract::quantity($received), 'consumed' => MobileContract::quantity($consumed), 'returned' => MobileContract::quantity($returned), 'damaged' => MobileContract::quantity($damaged), 'lost' => MobileContract::quantity($lost), 'pending_reconciliation' => MobileContract::quantity($pending),
                    'warehouse_id' => $a->warehouse_location_id, 'warehouse' => $a->warehouse_name, 'tracks_inventory' => (bool) $a->stock_tracked, 'returnable' => (bool) $a->is_returnable, 'status' => $a->status, 'editable' => $a->status === 'reserved', 'can_prepare' => $a->status === 'reserved' && ! $a->tracks_individual_assets, 'manual' => (bool) $a->manual_assignment, 'parent_allocation_id' => $a->parent_allocation_id];
            }
            $required = MobileContract::milli($r->quantity_required);
            $cancelled = $r->status === 'cancelled';
            $requiresValidation = (bool) ($r->requires_validation ?? false);
            $validation = $validations[$r->id] ?? null;
            $valid = $requiresValidation && $validation && hash_equals($validation->assignment_fingerprint, $validationService->fingerprint($r, $allocations->where('event_requirement_id', $r->id)));
            $activeEntries = collect($entries)->whereIn('status', self::LIVE);
            $physicallyReady = $activeEntries->isNotEmpty() && ! $activeEntries->contains(fn ($a) => MobileContract::milli($a['prepared']) < MobileContract::milli($a['quantity']));
            $noPhysical = $valid && $validation->no_physical_products && $activeEntries->isEmpty();
            $complete = $cancelled || ($requiresValidation ? ($valid && ($physicallyReady || $noPhysical)) : ($required > 0 && $prepared >= $required));
            if (! $cancelled && ! $noPhysical) {
                $administrativeOnly = false;
            }
            if ($complete) {
                $ready++;
            }
            if ($r->status === 'unavailable') {
                $unavailable++;
            }
            $state = $cancelled ? 'cancelled' : ($r->status === 'unavailable' ? 'unavailable' : ($deliveredCoverage >= $required && $required > 0 ? 'delivered' : ($complete ? 'prepared' : ($assigned >= $required && $required > 0 ? 'assigned' : ($assigned > 0 ? 'partial' : 'pending')))));
            if ($requiresValidation && ! $cancelled && $r->status !== 'unavailable') {
                $state = $complete ? ($activeEntries->isNotEmpty() && ! $activeEntries->contains(fn ($a) => MobileContract::milli($a['delivered']) < MobileContract::milli($a['quantity'])) ? 'delivered' : 'prepared') : ($valid ? 'validated' : ($activeEntries->isNotEmpty() ? 'pending_validation' : 'pending'));
            }
            $original = $this->original($r);
            $originalData = $original['requirement'] ?? $original;
            $rows[] = ['id' => $r->id, 'requires_validation' => $requiresValidation, 'commercial_quantity' => $r->commercial_quantity === null ? null : MobileContract::quantity(MobileContract::milli($r->commercial_quantity)), 'commercial_unit' => $r->commercial_unit ?? null, 'description' => $r->description ?? null, 'validation' => ['valid' => (bool) $valid, 'validated_by' => $validation?->validated_by, 'at' => $validation?->created_at, 'notes' => $validation?->notes, 'no_physical_products' => (bool) $noPhysical], 'references' => InventoryData::json($r->metadata)['references'] ?? [], 'name' => $r->label ?? $originalData['product_name'] ?? $originalData['category_name'] ?? $originalData['profile_name'] ?? 'Requerimiento #'.$r->id,
                'original' => ['provenance' => $original['provenance'] ?? 'contract_snapshot', 'observed_at' => $original['observed_at'] ?? null, 'requirement' => collect($originalData)->only(['product_name', 'product_id', 'category_name', 'profile_name', 'quantity_required', 'unit', 'presentation_name', 'source_package_requirement_id'])->all()], 'required' => $requiresValidation ? ($r->commercial_quantity === null ? null : MobileContract::quantity(MobileContract::milli($r->commercial_quantity))) : $r->quantity_required, 'original_quantity' => $requiresValidation ? ($originalData['commercial_quantity'] ?? null) : ($originalData['quantity_required'] ?? null), 'original_product_id' => $originalData['product_id'] ?? null, 'current_product_id' => $r->product_id,
                'assigned' => $requiresValidation ? null : MobileContract::quantity($assigned), 'prepared' => $requiresValidation ? null : MobileContract::quantity($prepared), 'pending' => $requiresValidation ? ($complete ? '0.000' : ($r->commercial_quantity === null ? null : MobileContract::quantity(MobileContract::milli($r->commercial_quantity)))) : MobileContract::quantity(max(0, $required - $prepared)), 'state' => $state,
                'additional' => (bool) (InventoryData::json($r->snapshot)['operational_addition'] ?? false), 'assignments' => $entries];
        }
        $eventRow = InventoryData::get('events', $event);
        $incidents = DB::table('mobile_incidents')->where('event_id', $event)->whereNotIn('status', ['resolved', 'cancelled', 'dismissed'])->count();
        $missing = count($rows) - $ready;
        $settled = ($totalDelivered > 0 || ($administrativeOnly && count($rows) > 0)) && $pendingSettlement === 0 && $held === 0 && $missing === 0 && $incidents === 0;
        $state = match (true) {
            $eventRow->status === 'cancelled' => 'cancelled', $eventRow->logistics_status === 'closed' && $settled => 'reconciled', $totalDelivered > 0 && ($held > 0 || $missing > 0) => 'partial_delivery', $totalDelivered > 0 => $settled ? 'delivered' : 'pending_reconciliation', $ready === count($rows) && count($rows) > 0 => 'ready', $allocations->whereIn('status', self::LIVE)->isNotEmpty() && $missing > 0 => 'incomplete', $allocations->isNotEmpty() => 'preparing', default => 'pending'
        };

        return ['ledger_version' => hash('sha256', json_encode([app(EventPreparationOperations::class)->version($eventRow), $requirements, $allocations, $picks, $dispatches, $returns, $custody, $receipts, $validations], JSON_THROW_ON_ERROR)), 'requirements' => $rows, 'state' => $state, 'summary' => ['total' => count($rows), 'ready' => $ready, 'pending' => $missing, 'unavailable' => $unavailable, 'incidents' => $incidents, 'percent' => count($rows) ? round($ready * 100 / count($rows), 1) : 0], 'can_reconcile' => $settled,
            'warning' => 'El paquete y el importe contratado no cambian. Las unidades físicas y la cobertura administrativa se registran por separado.'];
    }

    /** Bounded batch projection for list cards; physical quantities are never summed across units. */
    public function summaries(array $events): array
    {
        if (! $this->available() || ! $events) {
            return [];
        }
        $requirements = DB::table('event_requirements')->whereIn('event_id', $events)->orderBy('id')->get();
        $allocations = DB::table('requirement_allocations')->whereIn('event_requirement_id', $requirements->pluck('id'))->whereIn('status', self::LIVE)->orderBy('id')->get()->groupBy('event_requirement_id');
        $validations = app(EventRequirementValidation::class)->latest($requirements->pluck('id')->all());
        $manual = DB::table('requirement_allocations as a')->join('event_requirements as r', 'r.id', '=', 'a.event_requirement_id')->whereIn('r.event_id', $events)->where('a.manual_assignment', true)->distinct()->pluck('r.event_id')->all();
        $manual = array_merge($manual, $requirements->filter(fn ($r) => (bool) ($r->requires_validation ?? false))->pluck('event_id')->all());
        $incidents = DB::table('mobile_incidents')->whereIn('event_id', $events)->whereNotIn('status', ['resolved', 'cancelled', 'dismissed'])->selectRaw('event_id, COUNT(*) as total')->groupBy('event_id')->pluck('total', 'event_id');
        $result = [];
        foreach ($requirements->groupBy('event_id') as $event => $rows) {
            if (! in_array($event, $manual)) {
                continue;
            }
            $ready = 0;
            $substitutions = 0;
            $extras = 0;
            foreach ($rows as $r) {
                $coverage = 0;
                foreach ($allocations[$r->id] ?? [] as $a) {
                    if (in_array($a->status, ['picked', 'dispatched', 'returned', 'consumed'])) {
                        $coverage += MobileContract::milli($a->requirement_quantity ?? $a->quantity);
                    }
                    if ($a->assignment_kind === 'substitution') {
                        $substitutions++;
                    }
                }
                $fulfilled = $coverage >= MobileContract::milli($r->quantity_required);
                if ($r->requires_validation ?? false) {
                    $v = $validations[$r->id] ?? null;
                    $at = $allocations[$r->id] ?? collect();
                    $valid = $v && hash_equals($v->assignment_fingerprint, app(EventRequirementValidation::class)->fingerprint($r, $at));
                    $fulfilled = $valid && ($at->isEmpty() ? $v->no_physical_products : ! $at->contains('status', 'reserved'));
                }
                if ($r->status === 'cancelled' || $fulfilled) {
                    $ready++;
                }
                if (InventoryData::json($r->snapshot)['operational_addition'] ?? false) {
                    $extras++;
                }
            }
            $result[$event] = ['total' => $rows->count(), 'ready' => $ready, 'pending' => $rows->count() - $ready, 'incidents' => (int) ($incidents[$event] ?? 0), 'substitutions' => $substitutions, 'additional' => $extras, 'percent' => round($ready * 100 / max(1, $rows->count()), 1), 'basis' => 'actual_products'];
        }

        return $result;
    }

    public function assertReady(int $event): void
    {
        $data = $this->project($event);
        InventoryData::assert($data['summary']['total'] > 0 && $data['summary']['pending'] === 0 && $data['summary']['unavailable'] === 0, 'Completa o resuelve los requerimientos reales antes de marcar listo.', 'ACTUAL_PREPARATION_INCOMPLETE');
    }

    public function mutate(User $actor, int $eventId, string $action, array $input): array
    {
        $this->authorize($actor, $eventId);
        abort_unless($this->available() && in_array($action, self::ACTIONS), 404);
        $permission = ['validate_real' => 'events.preparation.finalize', 'add_requirement_real' => 'events.preparation.extras', 'update_real' => 'events.preparation.equipment', 'allocate_real' => 'events.preparation.equipment', 'prepare_real' => 'events.preparation.quantities', 'release_real' => 'events.preparation.edit', 'unavailable_real' => 'events.preparation.shortages', 'ready_real' => 'events.preparation.finalize', 'departure_real' => 'events.preparation.deliver', 'reconcile_real' => 'inventory.return'][$action];
        app(InventoryAccess::class)->authorizeEvent($actor, $permission, $eventId);
        if (in_array($action, ['allocate_real', 'update_real', 'prepare_real'])) {
            app(InventoryAccess::class)->authorizeEvent($actor, 'events.preparation.edit', $eventId);
        }
        $rules = ['request_id' => 'required|uuid', 'expected_version' => 'required|string|size:64', 'reason' => 'nullable|string|max:2000'];
        if (in_array($action, ['allocate_real', 'update_real'])) {
            $rules += ['requirement_id' => 'nullable|integer', 'product_id' => 'required|integer|exists:products,id', 'presentation_id' => 'nullable|integer|exists:product_presentations,id', 'warehouse_location_id' => 'required|integer|exists:inventory_locations,id', 'quantity' => 'required|numeric|gt:0|decimal:0,3|max:99999999999.999', 'covers_quantity' => 'nullable|numeric|gt:0|decimal:0,3|max:99999999999.999', 'unverified_inventory_acknowledged' => 'sometimes|boolean', 'override_protection' => 'sometimes|boolean'];
        }
        if ($action === 'validate_real') {
            $rules += ['requirement_id' => 'required|integer', 'no_physical_products' => 'sometimes|boolean'];
        }
        if ($action === 'add_requirement_real') {
            $rules += ['label' => 'required|string|max:255', 'description' => 'nullable|string|max:3000', 'commercial_quantity' => 'nullable|numeric|gt:0|decimal:0,3|max:99999999999.999', 'commercial_unit' => 'nullable|string|max:100'];
        }
        if ($action === 'update_real') {
            $rules += ['allocation_id' => 'required|integer'];
        }
        if (in_array($action, ['prepare_real', 'release_real'])) {
            $rules += ['allocation_id' => 'required|integer', 'quantity' => 'nullable|numeric|gt:0|decimal:0,3|max:99999999999.999'];
        }
        if ($action === 'unavailable_real') {
            $rules += ['requirement_id' => 'required|integer', 'state' => 'required|in:unavailable,cancelled,pending'];
        }
        $v = Validator::make($input, $rules)->validate();
        if ($action === 'prepare_real') {
            Validator::make($v, ['quantity' => 'required'])->validate();
        }

        return app(IdempotencyService::class)->run($actor->id, $v['request_id'], 'event:'.$eventId.':'.$action, $v, function () use ($actor, $eventId, $action, $v) {
            $event = InventoryData::activeEvent($eventId);
            InventoryData::assert(! in_array($event->status, ['draft', 'quote', 'quotation']) && $event->logistics_status !== 'closed', 'El evento no admite preparación operativa.');
            MobileContract::conflict(hash_equals($this->project($eventId)['ledger_version'], $v['expected_version']), 'La preparación cambió. Actualiza y compara tu captura antes de reenviarla.', 'EVENT_PREPARATION_CONFLICT');
            if (in_array($action, ['allocate_real', 'update_real', 'prepare_real', 'release_real', 'unavailable_real'])) {
                InventoryData::update('events', $eventId, ['inventory_automation' => false]);
            }
            if ($action === 'validate_real') {
                $r = InventoryData::get('event_requirements', $v['requirement_id'], true);
                abort_unless((int) $r->event_id === $eventId, 404);
                app(EventRequirementValidation::class)->validate($actor, $r, $v);
            } elseif ($action === 'add_requirement_real') {
                app(InventoryAccess::class)->authorizeEvent($actor, 'events.preparation.edit', $eventId);
                abort_unless(app(EventRequirementValidation::class)->available(), 503);
                InventoryData::assert(! isset($v['commercial_quantity']) || filled($v['commercial_unit'] ?? null), 'Indica la unidad comercial.');
                $snapshot = ['product_name' => $v['label'], 'label' => $v['label'], 'description' => $v['description'] ?? null, 'commercial_quantity' => $v['commercial_quantity'] ?? null, 'commercial_unit' => $v['commercial_unit'] ?? null, 'event_custom_requirement' => true];
                InventoryData::insert('event_requirements', ['event_id' => $eventId, 'requirement_type' => 'custom', 'label' => $v['label'], 'description' => $v['description'] ?? null, 'quantity_required' => $v['commercial_quantity'] ?? 0, 'commercial_quantity' => $v['commercial_quantity'] ?? null, 'commercial_unit' => $v['commercial_unit'] ?? null, 'requires_validation' => true, 'snapshot' => $snapshot, 'original_snapshot' => ['provenance' => 'event_custom_requirement', 'observed_at' => now()->toIso8601String(), 'requirement' => $snapshot]]);
                InventoryData::update('events', $eventId, ['inventory_automation' => false, 'logistics_status' => 'preparing']);
            } elseif ($action === 'allocate_real') {
                $this->allocate($actor, $event, $v);
            } elseif ($action === 'update_real') {
                $old = $this->allocation($actor, $eventId, $v['allocation_id']);
                InventoryData::assert($old->status === 'reserved' && ! DB::table('event_picking_items')->where('requirement_allocation_id', $old->id)->exists(), 'Solo puedes editar asignaciones sin preparación ni entrega.');
                if ((int) $old->product_id !== (int) $v['product_id']) {
                    InventoryData::assert(filled($v['reason'] ?? null), 'Explica la sustitución del producto previamente asignado.');
                }
                $v['replaced_product_id'] = $old->product_id;
                DB::table('products')->whereIn('id', [$old->product_id, $v['product_id']])->orderBy('id')->lockForUpdate()->get();
                InventoryData::update('requirement_allocations', $old->id, ['status' => 'replaced']);
                $v['requirement_id'] = $old->event_requirement_id;
                $v['parent_allocation_id'] = $old->id;
                $this->allocate($actor, $event, $v);
                if ($old->stock_tracked) {
                    app(InventoryTransaction::class)->stock($old->product_id, $old->warehouse_location_id, $actor->id);
                }
                app(AuditService::class)->record($actor->id, 'actual_allocation_replaced', 'requirement_allocation', $old->id, ['event_id' => $eventId, 'status' => 'replaced', 'reason' => $v['reason'] ?? null], (array) $old);
            } elseif ($action === 'prepare_real') {
                $this->prepare($actor, $event, $v);
            } elseif ($action === 'release_real') {
                $a = $this->allocation($actor, $eventId, $v['allocation_id']);
                InventoryData::assert(in_array($a->status, ['reserved', 'picked']), 'Una entrega confirmada se corrige mediante custodia y devolución.');
                InventoryData::assert(filled($v['reason'] ?? null), 'Explica el motivo de la liberación.');
                if ($a->status === 'picked') {
                    app(InventoryAccess::class)->authorizeEvent($actor, 'events.preparation.differences', $eventId);
                }
                InventoryData::assert(! DB::table('event_departure_lines as l')->join('event_departure_handoff_items as i', 'i.line_id', '=', 'l.id')->join('event_departure_handoffs as h', 'h.id', '=', 'i.handoff_id')->where('l.allocation_id', $a->id)->whereNotIn('h.status', ['cancelled'])->exists(), 'Hay una entrega o un acuse en curso. Corrígelo desde la salida.');
                app(InventorySupplyService::class)->release($a, (float) $a->quantity, $actor->id, $v['reason']);
            } elseif ($action === 'unavailable_real') {
                $r = InventoryData::get('event_requirements', $v['requirement_id'], true);
                abort_unless((int) $r->event_id === $eventId, 404);
                InventoryData::assert(filled($v['reason'] ?? null), 'Explica el motivo.');
                if ($v['state'] === 'cancelled') {
                    app(InventoryAccess::class)->authorizeEvent($actor, 'events.manage', $eventId);
                }
                InventoryData::assert(! DB::table('requirement_allocations')->where('event_requirement_id', $r->id)->whereIn('status', self::LIVE)->exists(), 'Libera o concilia primero las asignaciones de este requerimiento.');
                $this->freeze($r);
                InventoryData::update('event_requirements', $r->id, ['status' => $v['state']]);
            } elseif ($action === 'ready_real') {
                $this->confirmNativeEquipment($actor, $eventId);
                $this->assertReady($eventId);
                app(EventPreparationService::class)->transition($eventId, true, $actor->id);
            } elseif ($action === 'departure_real') {
                InventoryData::assert($event->responsible_technician_id && $event->responsible_technician_id !== $actor->id, 'Asigna al técnico receptor; la entrega y la recepción corresponden a personas distintas.');
                if ($event->active_departure_id) {
                    return ['departure_id' => $event->active_departure_id, 'preparation' => $this->show($actor, $eventId)];
                }
                $departure = app(EventDepartureService::class)->create($actor, ['request_id' => $v['request_id'], 'event_ids' => [$eventId], 'expected_versions' => [$eventId => $event->preparation_version], 'technician_id' => $event->responsible_technician_id, 'notes' => $v['reason'] ?? null]);

                return ['departure_id' => $departure['departure']['id'], 'preparation' => $this->show($actor, $eventId)];
            } elseif ($action === 'reconcile_real') {
                InventoryData::assert($this->project($eventId)['can_reconcile'], 'Faltan entregas, devoluciones, declaración explícita de consumo o resolución de incidencias. No se presume consumo.');
                InventoryData::assert(filled($v['reason'] ?? null), 'Documenta la conciliación.');
                InventoryData::update('events', $eventId, ['logistics_status' => 'closed']);
                DB::table('event_requirements')->where('event_id', $eventId)->where('status', '!=', 'cancelled')->update(['status' => 'closed', 'updated_at' => now()]);
                DB::table('event_preparations')->where('event_id', $eventId)->update(['status' => 'closed', 'updated_at' => now()]);
            }
            DB::table('events')->where('id', $eventId)->increment('preparation_version');
            app(AuditService::class)->record($actor->id, 'event_'.$action, 'event', $eventId, collect($v)->except(['request_id', 'expected_version'])->all());

            return $this->show($actor, $eventId);
        }, conflictStatus: 409);
    }

    /** Identity-bound equipment keeps its native serial selection and verified picking path. */
    private function confirmNativeEquipment(User $actor, int $event): void
    {
        $physical = app(EventPhysicalPreparation::class)->show($event);
        $ids = collect($physical['requirements'])->filter(fn ($r) => $r['tracks_individual_assets'] && $r['status'] === 'ready')->pluck('id');
        if ($ids->isEmpty()) {
            return;
        }
        $overview = app(EventPreparationOverview::class)->build(InventoryData::get('events', $event), app(EventRequirementService::class)->list($event), DB::table('event_preparations')->where('event_id', $event)->first());
        $ids = $ids->filter(fn ($id) => collect($overview['requirements'])->firstWhere('id', $id)['status'] !== 'confirmed')->values()->all();
        if (! $ids) {
            return;
        }
        $confirmation = app(EventPreparationConfirmation::class);
        $fingerprint = $confirmation->options(InventoryData::get('events', $event), $overview)['fingerprint'];
        $confirmation->confirm($event, $ids, $fingerprint, $actor);
    }

    private function allocation(User $actor, int $event, int $id): object
    {
        $a = InventoryData::get('requirement_allocations', $id, true);
        abort_unless(DB::table('event_requirements')->where('id', $a->event_requirement_id)->where('event_id', $event)->exists(), 404);
        app(WarehouseScope::class)->assert($actor, $a->warehouse_location_id);

        return $a;
    }

    private function allocate(User $actor, object $event, array $v): void
    {
        app(InventoryAccess::class)->authorizeEvent($actor, 'events.preparation.quantities', $event->id);
        app(WarehouseScope::class)->assert($actor, $v['warehouse_location_id']);
        $location = InventoryData::get('inventory_locations', $v['warehouse_location_id']);
        InventoryData::assert($location->active && $location->type === 'warehouse', 'Selecciona un almacén activo.');
        $p = Product::whereKey($v['product_id'])->lockForUpdate()->firstOrFail();
        InventoryData::assert($p->active && $p->is_event_usable && ! $p->tracks_individual_assets && ! $p->hybrid_asset_tracking, 'El artículo requiere gestión de equipos identificados o no está disponible para eventos. Usa su flujo de equipos.');
        $presentation = ! empty($v['presentation_id']) ? ProductPresentation::whereKey($v['presentation_id'])->where('inventory_product_id', $p->id)->where('is_active', true)->firstOrFail() : null;
        $q = MobileContract::milli($v['quantity']);
        app(\App\Services\Mobile\MobileDispatchService::class)->validateQuantity($p, $q);
        app(ProductMatcherService::class)->loadAttributes(collect([$p]));
        $stock = app(InventoryAvailabilityService::class)->stock($p, $location->id, demandProjection: []);
        InventoryData::assert(! $stock['protection']['excluded'], 'El producto está excluido de asignaciones por las reglas de protección.');
        if (! $p->tracks_inventory) {
            InventoryData::assert(! empty($v['unverified_inventory_acknowledged']), 'Confirma que la disponibilidad no está verificada. No se crearán existencias.');
        } else {
            InventoryData::assert($stock['physical_stock_known'] && ! $stock['needs_reconciliation'], 'Verifica el inventario en el almacén antes de reservar.', 'INVENTORY_NOT_VERIFIED');
            InventoryData::assert($q <= MobileContract::milli(number_format($stock['physical_stock'] - $stock['reserved_stock'], 3, '.', '')), 'No hay existencias libres suficientes.', 'INVENTORY_STOCK_INSUFFICIENT');
            InventoryData::assert(! $stock['protection']['excluded'], 'El producto está excluido de asignaciones por las reglas de protección.');
            if ($q > MobileContract::milli(number_format($stock['available_stock'], 3, '.', ''))) {
                app(InventoryAccess::class)->authorize($actor, 'inventory.override_protected');
                InventoryData::assert(! empty($v['override_protection']) && filled($v['reason'] ?? null), 'La existencia está protegida. Requiere autorización y motivo explícitos.');
                foreach ($stock['protection']['rules'] as $ruleId) {
                    DB::table('allocation_rule_overrides')->insert(['user_id' => $actor->id, 'rule_id' => $ruleId, 'product_id' => $p->id, 'event_id' => $event->id, 'reason' => $v['reason'], 'created_at' => now()]);
                }
            }
        }
        $additional = empty($v['requirement_id']);
        if ($additional) {
            app(InventoryAccess::class)->authorizeEvent($actor, 'events.preparation.extras', $event->id);
            InventoryData::assert(filled($v['reason'] ?? null), 'Explica por qué agregas mercancía adicional.');
            $result = app(EventRequirementService::class)->addOperational($event->id, ['product_id' => $p->id, 'quantity' => MobileContract::quantity($q), 'reason' => 'other', 'notes' => $v['reason'], 'manual_assignment' => true], $actor->id);
            $v['requirement_id'] = $result['added_requirement_id'];
        }
        $r = InventoryData::get('event_requirements', $v['requirement_id'], true);
        abort_unless((int) $r->event_id === (int) $event->id, 404);
        InventoryData::assert(! in_array($r->status, ['closed', 'cancelled']), 'El requerimiento está cerrado o cancelado.');
        $rule = app(AllocationRuleService::class)->evaluate($p, $event, $r, $stock);
        InventoryData::assert(! $rule['excluded'], 'El producto está excluido de este evento por una regla de asignación.');
        $requiresValidation = (bool) ($r->requires_validation ?? false);
        $same = ! $r->product_id || (int) $r->product_id === (int) $p->id;
        if (! empty($v['replaced_product_id']) && (int) $v['replaced_product_id'] !== (int) $p->id) {
            $same = false;
        }
        $kind = ($additional || (InventoryData::json($r->snapshot)['operational_addition'] ?? false)) ? 'additional' : ($same ? 'direct' : 'substitution');
        if (! $same) {
            InventoryData::assert(filled($v['reason'] ?? null), 'Documenta la autorización y el motivo de la sustitución manual.');
        }
        $cover = $requiresValidation ? 0 : ($additional ? $q : MobileContract::milli($v['covers_quantity'] ?? ($same ? $v['quantity'] : 0)));
        InventoryData::assert($requiresValidation || $cover > 0, 'Indica explícitamente qué cantidad del requerimiento cubre esta asignación.');
        $existing = DB::table('requirement_allocations')->where('event_requirement_id', $r->id)->whereIn('status', self::LIVE)->selectRaw('COALESCE(SUM(COALESCE(requirement_quantity,quantity)),0) as total')->value('total');
        InventoryData::assert($requiresValidation || MobileContract::milli($existing) + $cover <= MobileContract::milli($r->quantity_required), 'La cobertura excede el requerimiento. Registra el excedente como adicional.');
        $this->freeze($r);
        $id = InventoryData::insert('requirement_allocations', ['event_requirement_id' => $r->id, 'parent_allocation_id' => $v['parent_allocation_id'] ?? null, 'product_id' => $p->id, 'presentation_id' => $presentation?->id, 'quantity' => MobileContract::quantity($q), 'requirement_quantity' => MobileContract::quantity($cover), 'actual_snapshot' => ['name' => $p->display_name, 'sku' => $p->sku, 'unit' => $p->unit, 'presentation' => $presentation?->name ?? $p->unit, 'at' => now()->toIso8601String()], 'manual_assignment' => true, 'stock_tracked' => (bool) $p->tracks_inventory, 'assignment_kind' => $kind, 'assignment_reason' => $v['reason'] ?? null, 'warehouse_location_id' => $location->id, 'allocated_by' => $actor->id, 'allocated_at' => now()]);
        InventoryData::update('event_requirements', $r->id, ['quantity_allocated' => MobileContract::quantity(MobileContract::milli($existing) + $cover), 'status' => MobileContract::milli($existing) + $cover >= MobileContract::milli($r->quantity_required) ? 'allocated' : 'partially_covered']);
        InventoryData::update('events', $event->id, ['inventory_automation' => false, 'logistics_status' => 'preparing']);
        if ($p->tracks_inventory) {
            app(InventoryTransaction::class)->stock($p->id, $location->id, $actor->id);
        }
        app(AuditService::class)->record($actor->id, 'actual_allocation_created', 'requirement_allocation', $id, ['event_id' => $event->id, 'original_product_id' => $r->product_id, 'product_id' => $p->id, 'presentation_id' => $presentation?->id, 'quantity' => MobileContract::quantity($q), 'covers_quantity' => MobileContract::quantity($cover), 'kind' => $kind, 'status' => 'reserved', 'reason' => $v['reason'] ?? null]);
    }

    private function prepare(User $actor, object $event, array $v): void
    {
        $a = $this->allocation($actor, $event->id, $v['allocation_id']);
        InventoryData::assert($a->status === 'reserved', 'La asignación ya fue preparada, liberada o entregada.');
        InventoryData::assert(! DB::table('event_picking_items')->where('requirement_allocation_id', $a->id)->exists(), 'Esta asignación tiene evidencia de surtido. Usa su flujo de corrección.');
        $product = Product::whereKey($a->product_id)->lockForUpdate()->firstOrFail();
        InventoryData::assert($product->active && ! $product->tracks_individual_assets, 'Revisa el producto o usa la identificación de equipos.');
        if ($a->stock_tracked) {
            $stock = app(InventoryAvailabilityService::class)->stock($product, $a->warehouse_location_id, demandProjection: []);
            InventoryData::assert($stock['physical_stock_known'] && ! $stock['needs_reconciliation'] && $stock['physical_stock'] >= $stock['reserved_stock'], 'La reserva requiere verificar existencias actuales.');
        }
        $amount = MobileContract::milli($v['quantity']);
        $total = MobileContract::milli($a->quantity);
        app(\App\Services\Mobile\MobileDispatchService::class)->validateQuantity($product, $amount);
        InventoryData::assert($amount > 0 && $amount <= $total, 'La cantidad preparada excede la asignación.');
        if ($amount < $total) {
            $cover = MobileContract::milli($a->requirement_quantity ?? $a->quantity);
            $part = MobileContract::portion($cover, $amount, $total);
            InventoryData::update('requirement_allocations', $a->id, ['status' => 'replaced']);
            $values = collect((array) $a)->except(['id', 'created_at', 'updated_at'])->all();
            $values['parent_allocation_id'] = $a->id;
            $id = InventoryData::insert('requirement_allocations', array_replace($values, ['quantity' => MobileContract::quantity($amount), 'requirement_quantity' => MobileContract::quantity($part), 'status' => 'reserved']));
            InventoryData::insert('requirement_allocations', array_replace($values, ['quantity' => MobileContract::quantity($total - $amount), 'requirement_quantity' => MobileContract::quantity($cover - $part), 'status' => 'reserved']));
            $a = InventoryData::get('requirement_allocations', $id);
        }
        $picking = InventoryData::insert('event_pickings', ['event_id' => $event->id, 'warehouse_location_id' => $a->warehouse_location_id, 'status' => 'completed', 'started_by' => $actor->id, 'started_at' => now(), 'completed_by' => $actor->id, 'completed_at' => now()]);
        InventoryData::insert('event_picking_items', ['event_picking_id' => $picking, 'event_requirement_id' => $a->event_requirement_id, 'requirement_allocation_id' => $a->id, 'product_id' => $a->product_id, 'quantity_required' => $a->quantity, 'quantity_picked' => $a->quantity, 'status' => 'confirmed', 'notes' => $v['reason'] ?? null]);
        InventoryData::update('requirement_allocations', $a->id, ['status' => 'picked']);
        InventoryData::update('events', $event->id, ['logistics_status' => 'preparing']);
        app(AuditService::class)->record($actor->id, 'actual_allocation_prepared', 'requirement_allocation', $a->id, ['event_id' => $event->id, 'quantity' => $a->quantity, 'status' => 'picked', 'picking_id' => $picking], ['status' => 'reserved']);
    }
}
