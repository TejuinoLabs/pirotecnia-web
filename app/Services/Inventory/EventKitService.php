<?php

namespace App\Services\Inventory;

use App\Models\User;
use App\Services\AuthorizationScopes\WarehouseScope;
use App\Services\Mobile\MobileContract;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class EventKitService
{
    public function heldBy(User $actor, int $loan): bool
    {
        if (! app(InventoryAccess::class)->allows($actor, 'mobile.receive')) {
            return false;
        }

        return collect(app(EventCustodyService::class)->lines($actor, $actor->id))->contains(fn ($line) => (int) ($line['kit_loan_id'] ?? 0) === $loan && $line['stage'] === 'field' && MobileContract::milli($line['quantity']) > 0);
    }

    private function components(array $components): array
    {
        $products = DB::table('products')->whereIn('id', array_column($components, 'product_id'))->get()->keyBy('id');

        return array_map(function ($component) use ($products) {
            $product = $products->get($component['product_id']);
            InventoryData::assert($product && $product->active && $product->is_returnable && $product->tracks_inventory && $product->is_event_usable && ! $product->requires_document_review, 'Los kits admiten equipo reutilizable activo no regulado del catálogo existente.');

            return ['product_id' => $product->id, 'name' => $product->name, 'unit' => $product->unit, 'quantity' => MobileContract::quantity(MobileContract::milli($component['quantity']))];
        }, $components);
    }

    public function templates(User $actor): array
    {
        abort_unless(app(\App\Services\Authorization\EventAccess::class)->any($actor, 'inventory.view') || app(\App\Services\Authorization\EventAccess::class)->any($actor, 'events.prepare'), 403);

        return MobileContract::page(DB::table('event_kit_templates')->orderBy('name')->orderBy('id')->paginate(25), fn ($r) => MobileContract::dates(array_replace((array) $r, ['components' => InventoryData::json($r->components)]))) + ['allowed_actions' => ['create_template' => app(InventoryAccess::class)->operation($actor, 'inventory.kits.manage', 'inventory.adjust'), 'edit_template' => app(InventoryAccess::class)->operation($actor, 'inventory.kits.manage', 'inventory.adjust')]];
    }

    public function template(User $actor, array $data, ?int $id = null): array
    {
        app(InventoryAccess::class)->authorizeOperation($actor, 'inventory.kits.manage', 'inventory.adjust');

        return app(IdempotencyService::class)->run($actor->id, $data['request_id'], 'event-kit-template:'.($id ?? 'create'), $data, function () use ($actor, $data, $id) {
            $components = $this->components($data['components']);
            if ($id) {
                $row = InventoryData::get('event_kit_templates', $id, true);
                MobileContract::conflict((int) $row->version === (int) $data['expected_version'], 'Cambió la plantilla. Revisa su contenido.', 'KIT_TEMPLATE_CONFLICT');
                InventoryData::update('event_kit_templates', $id, ['name' => $data['name'], 'components' => $components, 'version' => $row->version + 1]);
            } else {
                $id = InventoryData::insert('event_kit_templates', ['name' => $data['name'], 'components' => $components, 'created_by' => $actor->id]);
            }
            app(AuditService::class)->record($actor->id, 'kit_template_saved', 'event_kit_template', $id, $data);
            $row = (array) InventoryData::get('event_kit_templates', $id);
            $row['components'] = InventoryData::json($row['components']);

            return $row;
        }, conflictStatus: 409);
    }

    public function create(User $actor, array $data): array
    {
        app(InventoryAccess::class)->authorizeOperation($actor, 'inventory.kits.manage', 'inventory.return', (int) $data['warehouse_location_id']);
        app(WarehouseScope::class)->assert($actor, $data['warehouse_location_id']);

        return app(IdempotencyService::class)->run($actor->id, $data['request_id'], 'event-kit:create', $data, function () use ($actor, $data) {
            InventoryData::get('event_kit_templates', $data['template_id']);
            app(InventoryLocationService::class)->assertStorage(InventoryData::get('inventory_locations', $data['warehouse_location_id']));
            $id = InventoryData::insert('event_kits', ['folio' => 'KIT-'.Str::upper(Str::random(10)), 'template_id' => $data['template_id'], 'components' => $this->components($data['components']), 'warehouse_location_id' => $data['warehouse_location_id'], 'notes' => $data['notes'] ?? null]);
            app(AuditService::class)->record($actor->id, 'kit_registered', 'event_kit', $id, $data);

            return $this->show($actor, $id);
        }, conflictStatus: 409);
    }

    public function page(User $actor, array $filters): array
    {
        abort_unless(app(\App\Services\Authorization\EventAccess::class)->any($actor, 'inventory.view') || app(\App\Services\Authorization\EventAccess::class)->any($actor, 'events.prepare'), 403);
        $q = DB::table('event_kits as k')->join('event_kit_templates as t', 't.id', '=', 'k.template_id')->select('k.*', 't.name')->orderBy('k.id');
        if (empty($filters['history'])) {
            $q->whereNull('active_loan_id');
        }
        if (app(\App\Services\Authorization\AuthorizationService::class)->scoped($actor) || app(WarehouseScope::class)->restricted($actor)) {
            $q->whereIn('k.warehouse_location_id', app(\App\Services\Authorization\AuthorizationService::class)->scoped($actor) ? app(InventoryAccess::class)->warehouseIds($actor) : app(WarehouseScope::class)->ids($actor));
        }

        return MobileContract::page($q->paginate(25), fn ($r) => MobileContract::dates(array_merge((array) $r, ['components' => InventoryData::json($r->components)]))) + ['allowed_actions' => ['create_kit' => app(\App\Services\Authorization\AuthorizationService::class)->scoped($actor) ? count(app(InventoryAccess::class)->warehouseIds($actor, 'inventory.kits.manage')) > 0 : app(InventoryAccess::class)->allows($actor, 'inventory.return')]];
    }

    public function show(User $actor, int $id): array
    {
        $kit = InventoryData::get('event_kits', $id);
        $own = $kit->active_loan_id && DB::table('event_kit_loans as l')->join('event_departures as d', 'd.id', '=', 'l.departure_id')->where('l.id', $kit->active_loan_id)->where('d.technician_id', $actor->id)->exists();
        $own = $own || ($kit->active_loan_id && $this->heldBy($actor, $kit->active_loan_id));
        if (! $own) {
            abort_unless(app(InventoryAccess::class)->allows($actor, 'inventory.view') || app(InventoryAccess::class)->allows($actor, 'events.prepare'), 403);
            app(WarehouseScope::class)->assert($actor, (int) $kit->warehouse_location_id);
        } else {
            app(InventoryAccess::class)->authorize($actor, 'mobile.receive');
        }
        $template = InventoryData::get('event_kit_templates', $kit->template_id);
        $loans = DB::table('event_kit_loans')->where('kit_id', $id)->when($own, fn ($q) => $q->where('id', $kit->active_loan_id))->orderByDesc('id')->limit(25)->get();

        return ['kit' => MobileContract::dates(array_merge((array) $kit, ['components' => InventoryData::json($kit->components)])), 'template' => array_merge((array) $template, ['components' => InventoryData::json($template->components)]), 'loans' => $loans->map(fn ($l) => $this->loan($actor, $l->id))->all(), 'tags' => DB::table('inventory_identity_tags')->where('kit_id', $id)->get(['id', 'kind', 'public_token', 'revoked_at'])->map(fn ($t) => MobileContract::dates((array) $t) + ['qr' => $t->revoked_at ? null : app(\App\Services\Products\ProductLabelCode::class)->geometry($t->public_token, 'qr')]), 'allowed_actions' => ['review' => app(InventoryAccess::class)->operation($actor, 'inventory.kits.manage', 'inventory.return', (int) $kit->warehouse_location_id), 'tag' => app(InventoryAccess::class)->operation($actor, 'inventory.identities.manage', 'inventory.adjust', (int) $kit->warehouse_location_id)]];
    }

    public function loan(User $actor, int $id): array
    {
        $loan = InventoryData::get('event_kit_loans', $id);
        if (! $this->heldBy($actor, $id)) {
            app(EventDepartureService::class)->authorize($actor, InventoryData::get('event_departures', $loan->departure_id));
        }
        $items = DB::table('event_kit_loan_items')->where('loan_id', $id)->get();
        $required = $items->pluck('requirement_id')->filter();
        $sent = DB::table('event_dispatch_items as i')->join('event_dispatches as d', 'd.id', '=', 'i.event_dispatch_id')->where('d.departure_id', $loan->departure_id)->whereIn('i.event_requirement_id', $required)->whereIn('d.status', ['confirmed', 'received', 'closed'])->selectRaw('i.event_requirement_id, SUM(i.quantity) as total')->groupBy('i.event_requirement_id')->pluck('total', 'i.event_requirement_id');
        $received = DB::table('event_intake_items as i')->join('event_dispatch_items as d', 'd.id', '=', 'i.dispatch_item_id')->whereIn('d.event_requirement_id', $required)->selectRaw('d.event_requirement_id, SUM(i.quantity_good + i.quantity_damaged) as total')->groupBy('d.event_requirement_id')->pluck('total', 'd.event_requirement_id');

        $losses = DB::table('event_custody_adjustment_items as i')->join('event_custody_adjustments as a', 'a.id', '=', 'i.adjustment_id')->join('event_dispatch_items as d', 'd.id', '=', 'i.dispatch_item_id')->where('a.kind', 'loss')->whereIn('d.event_requirement_id', $required)->selectRaw('d.event_requirement_id, SUM(i.quantity) as total')->groupBy('d.event_requirement_id')->pluck('total', 'd.event_requirement_id');

        return ['loan' => MobileContract::dates(array_merge((array) $loan, ['snapshot' => InventoryData::json($loan->snapshot)])), 'items' => $items->map(function ($i) use ($sent, $received, $losses) {
            $issued = MobileContract::milli($sent[$i->requirement_id] ?? 0);
            $intaken = MobileContract::milli($received[$i->requirement_id] ?? 0);
            $loss = MobileContract::milli($losses[$i->requirement_id] ?? 0);

            return MobileContract::dates((array) $i) + ['quantity_prior_missing' => MobileContract::quantity(max(0, MobileContract::milli($i->quantity_expected) - MobileContract::milli($i->quantity_existing))), 'quantity_issued' => MobileContract::quantity($issued), 'quantity_intaken' => MobileContract::quantity($intaken), 'quantity_formalized_loss' => MobileContract::quantity($loss), 'quantity_pending_return' => MobileContract::quantity(max(0, $issued - $intaken - $loss))];
        })->all()];
    }

    public function assign(User $actor, object $departure, array $data): void
    {
        app(InventoryAccess::class)->authorize($actor, 'events.prepare');
        $kit = InventoryData::get('event_kits', $data['kit_id'], true);
        app(WarehouseScope::class)->assert($actor, (int) $kit->warehouse_location_id);
        MobileContract::conflict((int) $kit->version === (int) $data['kit_version'], 'Cambió el contenido físico del kit.', 'KIT_VERSION_CONFLICT');
        InventoryData::assert(! $kit->active_loan_id && $kit->condition === 'good' && ! $departure->departed_at, 'El kit ya está prestado, requiere revisión o la salida ya ocurrió.');
        $event = (int) DB::table('event_departure_events')->where('departure_id', $departure->id)->orderBy('event_id')->value('event_id');
        InventoryData::assert((int) InventoryData::get('events', $event)->inventory_location_id === (int) $kit->warehouse_location_id, 'El kit y el evento base necesitan el mismo almacén autorizado.');
        $template = InventoryData::get('event_kit_templates', $kit->template_id);
        $expected = collect(InventoryData::json($template->components))->keyBy('product_id');
        $existing = collect(InventoryData::json($kit->components))->keyBy('product_id');
        $loan = InventoryData::insert('event_kit_loans', ['kit_id' => $kit->id, 'departure_id' => $departure->id, 'assigned_by' => $actor->id, 'snapshot' => ['folio' => $kit->folio, 'template_name' => $template->name, 'template_version' => $template->version, 'kit_version' => $kit->version, 'expected' => $expected->values()->all(), 'existing' => $existing->values()->all(), 'condition' => $kit->condition], 'notes' => $data['notes'] ?? null]);
        foreach ($expected->keys()->merge($existing->keys())->unique() as $product) {
            $actual = $existing[$product]['quantity'] ?? '0.000';
            $requirement = null;
            if (MobileContract::milli($actual) > 0) {
                $result = app(EventRequirementService::class)->addOperational($event, ['product_id' => $product, 'quantity' => $actual, 'reason' => 'Kit compartido '.$kit->folio, 'notes' => $data['notes'] ?? null], $actor->id);
                $requirement = $result['added_requirement_id'];
                $row = InventoryData::get('event_requirements', $requirement);
                InventoryData::update('event_requirements', $requirement, ['snapshot' => InventoryData::json($row->snapshot) + ['shared_departure_id' => $departure->id, 'kit_loan_id' => $loan]]);
            }
            InventoryData::insert('event_kit_loan_items', ['loan_id' => $loan, 'requirement_id' => $requirement, 'product_id' => $product, 'quantity_expected' => $expected[$product]['quantity'] ?? '0.000', 'quantity_existing' => $actual]);
        }
        InventoryData::update('event_kits', $kit->id, ['active_loan_id' => $loan, 'version' => $kit->version + 1]);
        DB::table('events')->where('id', $event)->increment('preparation_version');
        app(AuditService::class)->record($actor->id, 'kit_assigned', 'event_kit_loan', $loan, ['departure_id' => $departure->id, 'kit_id' => $kit->id]);
    }

    public function review(User $actor, int $id, array $data): array
    {
        $kit = InventoryData::get('event_kits', $id);
        app(InventoryAccess::class)->authorizeOperation($actor, 'inventory.kits.manage', 'inventory.return', (int) $kit->warehouse_location_id);
        $kit = InventoryData::get('event_kits', $id);
        app(WarehouseScope::class)->assert($actor, (int) $kit->warehouse_location_id);

        return app(IdempotencyService::class)->run($actor->id, $data['request_id'], 'event-kit:'.$id.':review', $data, function () use ($actor, $id, $data) {
            $kit = InventoryData::get('event_kits', $id, true);
            MobileContract::conflict((int) $kit->version === (int) $data['expected_version'], 'El kit cambió. Revisa su estado.', 'KIT_VERSION_CONFLICT');
            if ($kit->active_loan_id) {
                $loan = $this->loan($actor, $kit->active_loan_id);
                InventoryData::assert(collect($loan['items'])->every(fn ($i) => MobileContract::milli($i['quantity_pending_return']) === 0), 'El kit aún tiene equipo sin ingresar; revisa su custodia antes de reasignarlo.');
                $requirements = DB::table('event_kit_loan_items')->where('loan_id', $kit->active_loan_id)->pluck('requirement_id')->filter();
                InventoryData::assert(! DB::table('requirement_allocations')->whereIn('event_requirement_id', $requirements)->whereIn('status', ['reserved', 'picked'])->exists(), 'El kit todavía tiene componentes preparados sin entregar o liberar.');
                InventoryData::update('event_kit_loans', $kit->active_loan_id, ['status' => 'closed', 'closed_at' => now()]);
            }
            InventoryData::update('event_kits', $id, ['components' => $this->components($data['components']), 'condition' => $data['condition'], 'notes' => $data['notes'], 'active_loan_id' => null, 'version' => $kit->version + 1]);
            app(AuditService::class)->record($actor->id, 'kit_reviewed', 'event_kit', $id, $data, (array) $kit);

            return $this->show($actor, $id);
        }, conflictStatus: 409);
    }
}
