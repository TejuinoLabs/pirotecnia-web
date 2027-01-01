<?php

namespace App\Services\Inventory;

use App\Models\User;
use App\Services\AuthorizationScopes\WarehouseScope;
use App\Services\Mobile\MobileContract;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class EventCollectionService
{
    private function notify(User $actor, int $id, string $stage): void
    {
        $collection = InventoryData::get('event_collections', $id);
        $event = DB::table('event_collection_items as c')->join('event_dispatch_items as i', 'i.id', '=', 'c.dispatch_item_id')->join('event_dispatches as d', 'd.id', '=', 'i.event_dispatch_id')->where('c.collection_id', $id)->value('d.event_id');
        foreach (array_unique([$collection->custodian_id, $collection->collector_id]) as $person) {
            $recipient = User::where('status', 'active')->find($person);
            if ($recipient && (int) $person !== $actor->id && $event) {
                app(\App\Services\Mobile\MobileNotificationService::class)->eventOperation($recipient, \Ramsey\Uuid\Uuid::uuid5(\Ramsey\Uuid\Uuid::NAMESPACE_URL, 'collection:'.$id.':'.$stage.':'.$person)->toString(), 'Comprobante de recolección o ingreso '.$collection->folio, $event, 'event-collections/'.$id);
            }
        }
    }

    public function collect(User $actor, array $data): array
    {
        $sourceIds = array_column($data['items'], 'dispatch_item_id');
        foreach (['events.preparation.collect', 'inventory.return', ...(isset($data['intake']) ? ['events.preparation.intake'] : [])] as $permission) {
            abort_unless(app(\App\Services\Authorization\EventAccess::class)->items($actor, $permission, $sourceIds), 403);
        }
        app(EventCustodyService::class)->authorize($actor, $data['custodian_id']);

        return app(IdempotencyService::class)->run($actor->id, $data['request_id'], 'event-collection:create', $data, function () use ($actor, $data) {
            app(EventCustodyService::class)->assertVersion($actor, $data['custodian_id'], $data['expected_version']);
            $available = collect(app(EventCustodyService::class)->lines($actor, $data['custodian_id']))->where('stage', 'field')->keyBy('dispatch_item_id');
            $id = InventoryData::insert('event_collections', ['folio' => 'REC-'.Str::upper(Str::random(12)), 'custodian_id' => $data['custodian_id'], 'collector_id' => $actor->id, 'collected_at' => $data['occurred_at'] ?? now(), 'location_note' => $data['location_note'] ?? null, 'notes' => $data['notes'] ?? null]);
            foreach ($data['items'] as $entry) {
                $item = InventoryData::get('event_dispatch_items', $entry['dispatch_item_id'], true);
                $dispatch = InventoryData::get('event_dispatches', $item->event_dispatch_id, true);
                app(WarehouseScope::class)->assert($actor, (int) $dispatch->warehouse_location_id);
                $amount = MobileContract::milli($entry['quantity']);
                if (isset($available[$item->id])) {
                    app(\App\Services\Mobile\MobileDispatchService::class)->validateQuantity((object) $available[$item->id], $amount);
                }
                InventoryData::assert($amount > 0 && $amount <= MobileContract::milli($available[$item->id]['quantity_available'] ?? 0), 'La recolección excede la custodia libre de transferencias pendientes.', 'CUSTODY_INSUFFICIENT');
                InventoryData::assert(! $item->serial_number || $amount === 1000, 'Recoge la unidad identificada completa.');
                InventoryData::insert('event_collection_items', ['collection_id' => $id, 'dispatch_item_id' => $item->id, 'quantity' => MobileContract::quantity($amount), 'condition' => $entry['condition'] ?? 'good', 'notes' => $entry['notes'] ?? null, 'snapshot' => ['product_id' => $item->product_id, 'name' => DB::table('products')->where('id', $item->product_id)->value('name'), 'serial_number' => $item->serial_number, 'departure_id' => $dispatch->departure_id, 'event_id' => $dispatch->event_id]]);
                app(EventCustodyService::class)->move($item->id, 'collection', $data['custodian_id'], $actor->id, 'field', 'transit', $amount, 'event_collection', $id, $actor, $data['occurred_at'] ?? null, notes: $entry['notes'] ?? null);
            }
            $this->notify($actor, $id, 'collected');
            app(AuditService::class)->record($actor->id, 'event_collected', 'event_collection', $id, $data);
            $result = $this->show($actor, $id);
            if (! empty($data['intake'])) {
                $intake = $data['intake'];
                $intake['items'] = collect($result['items'])->map(fn ($item) => ['collection_item_id' => $item['id'], 'quantity_good' => $item['condition'] === 'good' ? $item['quantity'] : '0.000', 'quantity_damaged' => $item['condition'] !== 'good' ? $item['quantity'] : '0.000'])->all();
                $this->intake($actor, $id, ['request_id' => (string) Str::uuid(), 'expected_version' => 1] + $intake);
                $result = $this->show($actor, $id);
            }

            return $result;
        }, conflictStatus: 409);
    }

    public function show(User $actor, int $id): array
    {
        $row = InventoryData::get('event_collections', $id);
        $access = app(\App\Services\Authorization\EventAccess::class);
        $can = fn ($permission) => $access->group($actor, $permission, 'collection', $id);
        $own = in_array($actor->id, [(int) $row->custodian_id, (int) $row->collector_id], true);
        abort_unless($actor->status === 'active' && ($can('inventory.return') || ($own && $can('mobile.receive'))), 403);
        $items = DB::table('event_collection_items as c')->join('event_dispatch_items as i', 'i.id', '=', 'c.dispatch_item_id')->join('event_dispatches as d', 'd.id', '=', 'i.event_dispatch_id')->where('c.collection_id', $id)->get(['c.*', 'd.warehouse_location_id']);
        foreach ($items as $item) {
            app(WarehouseScope::class)->assert($actor, (int) $item->warehouse_location_id);
        }

        return ['collection' => MobileContract::dates((array) $row), 'items' => $items->map(function ($item) {
            $r = (array) $item;
            $r['snapshot'] = InventoryData::json($item->snapshot);
            $r['quantity_pending_intake'] = MobileContract::quantity(MobileContract::milli($item->quantity) - MobileContract::milli($item->quantity_intaken));

            return MobileContract::dates($r);
        })->all(), 'attachments' => app(\App\Services\Mobile\MobileAttachmentService::class)->operationFiles('collection', $id, 'event-collections/'.$id), 'intakes' => DB::table('event_intakes')->where('collection_id', $id)->orderBy('id')->get()->map(fn ($i) => MobileContract::dates((array) $i) + ['attachments' => app(\App\Services\Mobile\MobileAttachmentService::class)->operationFiles('intake', $i->id, 'event-collections/'.$id.'/intakes/'.$i->id)])->all(), 'allowed_actions' => ['upload' => $can('inventory.return') || $can('mobile.attach'), 'intake' => $row->status !== 'received' && $can('inventory.return') && $can('events.preparation.intake'), 'extend' => $row->status !== 'received' && $can('inventory.return')]];
    }

    public function page(User $actor, array $filters): array
    {
        $warehouse = app(\App\Services\Authorization\EventAccess::class)->any($actor, 'inventory.return');
        abort_unless($warehouse || app(\App\Services\Authorization\EventAccess::class)->any($actor, 'mobile.receive'), 403);
        $q = DB::table('event_collections as c')->orderByDesc('c.id');
        if (! $warehouse) {
            $q->where(fn ($q) => $q->where('custodian_id', $actor->id)->orWhere('collector_id', $actor->id));
        }
        if (empty($filters['history'])) {
            $q->where('status', 'pending_intake');
        }
        if (! empty($filters['collector_id'])) {
            $q->where('collector_id', $filters['collector_id']);
        }
        if (app(\App\Services\Authorization\AuthorizationService::class)->scoped($actor)) {
            $access = app(\App\Services\Authorization\EventAccess::class);
            $q->where(function ($q) use ($actor, $access) {
                $q->where(function ($q) use ($actor, $access) {
                    $access->filterGroup($actor, $q, 'collection', 'c.id', 'inventory.return');
                });
                $q->orWhere(function ($q) use ($actor, $access) {
                    $q->where(fn ($q) => $q->where('c.custodian_id', $actor->id)->orWhere('c.collector_id', $actor->id));
                    $access->filterGroup($actor, $q, 'collection', 'c.id', 'mobile.receive');
                });
            });
        } elseif (app(WarehouseScope::class)->restricted($actor)) {
            $q->whereNotExists(fn ($s) => $s->selectRaw('1')->from('event_collection_items as ci')->join('event_dispatch_items as di', 'di.id', '=', 'ci.dispatch_item_id')->join('event_dispatches as d', 'd.id', '=', 'di.event_dispatch_id')->whereColumn('ci.collection_id', 'c.id')->whereNotIn('d.warehouse_location_id', app(WarehouseScope::class)->ids($actor)));
        }

        return MobileContract::page($q->paginate(25), fn ($r) => MobileContract::dates((array) $r));
    }

    public function extend(User $actor, int $id, array $data): array
    {
        abort_unless(app(\App\Services\Authorization\EventAccess::class)->group($actor, 'inventory.return', 'collection', $id), 403);
        $this->show($actor, $id);

        return app(IdempotencyService::class)->run($actor->id, $data['request_id'], 'event-collection:'.$id.':extend', $data, function () use ($actor, $id, $data) {
            $row = InventoryData::get('event_collections', $id, true);
            MobileContract::conflict((int) $row->version === (int) $data['expected_version'], 'Cambió la recolección. Revisa su plazo.', 'COLLECTION_VERSION_CONFLICT');
            InventoryData::assert($row->status === 'pending_intake', 'Esta recolección ya ingresó completamente.');
            InventoryData::update('event_collections', $id, ['intake_due_at' => $data['intake_due_at'], 'version' => $row->version + 1]);
            app(AuditService::class)->record($actor->id, 'collection_deadline_extended', 'event_collection', $id, $data, (array) $row);

            return $this->show($actor, $id);
        }, conflictStatus: 409);
    }

    public function intake(User $actor, int $id, array $data): array
    {
        abort_unless(app(\App\Services\Authorization\EventAccess::class)->group($actor, 'events.preparation.intake', 'collection', $id), 403);
        abort_unless(app(\App\Services\Authorization\EventAccess::class)->group($actor, 'inventory.return', 'collection', $id), 403);
        $this->show($actor, $id);
        if (app(\App\Services\Authorization\AuthorizationService::class)->scoped($actor)) {
            app(InventoryAccess::class)->authorize($actor, 'events.preparation.intake', new \App\Services\Authorization\AccessContext('warehouse', (int) $data['warehouse_location_id']));
        }
        app(WarehouseScope::class)->assert($actor, $data['warehouse_location_id']);

        return app(IdempotencyService::class)->run($actor->id, $data['request_id'], 'event-collection:'.$id.':intake', $data, function () use ($actor, $id, $data) {
            $collection = InventoryData::get('event_collections', $id, true);
            MobileContract::conflict((int) $collection->version === (int) $data['expected_version'], 'Cambió la recolección. Revisa las cantidades pendientes.', 'COLLECTION_VERSION_CONFLICT');
            $warehouse = InventoryData::get('inventory_locations', $data['warehouse_location_id']);
            app(InventoryLocationService::class)->assertStorage($warehouse);
            $intake = InventoryData::insert('event_intakes', ['folio' => 'ING-'.Str::upper(Str::random(12)), 'collection_id' => $id, 'received_by' => $actor->id, 'warehouse_location_id' => $warehouse->id, 'damaged_location_id' => $data['damaged_location_id'] ?? null, 'received_at' => $data['occurred_at'] ?? now(), 'notes' => $data['notes'] ?? null]);
            foreach ($data['items'] as $entry) {
                $line = InventoryData::get('event_collection_items', $entry['collection_item_id'], true);
                abort_unless((int) $line->collection_id === $id, 404);
                $good = MobileContract::milli($entry['quantity_good']);
                $damaged = MobileContract::milli($entry['quantity_damaged']);
                $total = $good + $damaged;
                $source = InventoryData::get('products', InventoryData::get('event_dispatch_items', $line->dispatch_item_id)->product_id);
                app(\App\Services\Mobile\MobileDispatchService::class)->validateQuantity($source, $good);
                app(\App\Services\Mobile\MobileDispatchService::class)->validateQuantity($source, $damaged);
                InventoryData::assert($total > 0 && $total <= MobileContract::milli($line->quantity) - MobileContract::milli($line->quantity_intaken), 'El ingreso excede la recolección pendiente.', 'COLLECTION_INSUFFICIENT');
                $item = InventoryData::get('event_dispatch_items', $line->dispatch_item_id, true);
                $dispatch = InventoryData::get('event_dispatches', $item->event_dispatch_id);
                app(WarehouseScope::class)->assert($actor, (int) $dispatch->warehouse_location_id);
                InventoryData::assert(! $item->serial_number || $total === 1000, 'Ingresa la unidad identificada completa.');
                if ($line->condition !== 'good' && $good > 0) {
                    InventoryData::assert(filled($entry['notes'] ?? null), 'Documenta la revisión que permite ingresar como útil lo recogido con observaciones.');
                }
                if ($damaged) {
                    $destination = InventoryData::get('inventory_locations', $data['damaged_location_id'] ?? 0);
                    InventoryData::assert($destination->active && in_array($destination->type, ['damaged', 'quarantine'], true), 'Selecciona una ubicación de cuarentena o daños.');
                }
                InventoryData::insert('event_intake_items', ['intake_id' => $intake, 'collection_item_id' => $line->id, 'dispatch_item_id' => $item->id, 'product_id' => $item->product_id, 'serial_number' => $item->serial_number, 'quantity_good' => MobileContract::quantity($good), 'quantity_damaged' => MobileContract::quantity($damaged), 'notes' => $entry['notes'] ?? null]);
                if ($damaged) {
                    app(EventOperationIncidentService::class)->detect($dispatch->event_id, 'intake', $intake, 'intake:'.$intake.':item:'.$item->id, 'damaged_item', 'Equipo recibido con daño. La condición requiere revisión y no determina responsabilidad.', $actor->id, item: $item->id);
                }
                foreach (['good' => [$good, $warehouse->id, 'event_return'], 'damaged' => [$damaged, $data['damaged_location_id'] ?? null, 'damage']] as $condition => [$amount, $to, $type]) {
                    if (! $amount) {
                        continue;
                    }
                    $assetId = $item->serial_number ? DB::table('inventory_assets')->where('product_id', $item->product_id)->where(fn ($q) => $q->where('serial_number', $item->serial_number)->orWhere('code', $item->serial_number))->value('id') : null;
                    $movement = app(EventRealPreparation::class)->tracksDispatch($item) ? app(InventoryMovementService::class)->record($item->product_id, $amount / 1000, $dispatch->destination_location_id, $to, $type, $actor->id, $entry['notes'] ?? $data['notes'] ?? 'Ingreso físico de recolección '.$collection->folio, 'event_intake', $intake, assetId: $assetId) : null;
                    app(EventCustodyService::class)->move($item->id, 'intake_'.$condition, $collection->collector_id, null, 'transit', $condition === 'good' ? 'storage' : 'quarantine', $amount, 'event_intake', $intake, $actor, $data['occurred_at'] ?? null, $movement, $entry['notes'] ?? null);
                    if ($item->serial_number) {
                        DB::table('inventory_assets')->where('product_id', $item->product_id)->where(fn ($q) => $q->where('serial_number', $item->serial_number)->orWhere('code', $item->serial_number))->update(['location_id' => $to, 'condition' => $condition === 'good' ? 'good' : 'inspection', 'updated_at' => now()]);
                    }
                }
                InventoryData::update('event_collection_items', $line->id, ['quantity_intaken' => MobileContract::quantity(MobileContract::milli($line->quantity_intaken) + $total)]);
            }
            $pending = DB::table('event_collection_items')->where('collection_id', $id)->whereColumn('quantity', '>', 'quantity_intaken')->exists();
            InventoryData::update('event_collections', $id, ['version' => $collection->version + 1, 'status' => $pending ? 'pending_intake' : 'received']);
            $this->notify($actor, $id, 'intaken:'.$intake);
            app(AuditService::class)->record($actor->id, 'event_intaken', 'event_intake', $intake, $data);

            return $this->show($actor, $id);
        }, conflictStatus: 409);
    }
}
