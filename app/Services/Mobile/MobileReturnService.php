<?php

namespace App\Services\Mobile;

use App\Models\Product;
use App\Models\User;
use App\Services\Inventory\AuditService;
use App\Services\Inventory\InventoryData;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

class MobileReturnService
{
    public function reconciliation(int $dispatch): array
    {
        $d = InventoryData::get('event_dispatches', $dispatch);
        if ($d->departure_id || DB::table('event_custody_movements')->whereIn('dispatch_item_id', DB::table('event_dispatch_items')->where('event_dispatch_id', $dispatch)->select('id'))->exists()) {
            return $this->custodyReconciliation($d);
        }
        $receipt = DB::table('technician_receipts')->where('event_dispatch_id', $dispatch)->first();
        $warehouse = DB::table('event_returns')->where('event_dispatch_id', $dispatch)->where('status', 'confirmed')->first();
        $warehouseItems = $warehouse ? DB::table('event_return_items')->where('event_return_id', $warehouse->id)->get()->keyBy('dispatch_item_id') : collect();
        $items = DB::table('event_dispatch_items')->where('event_dispatch_id', $dispatch)->orderBy('id')->get()->map(function ($item) use ($receipt, $warehouse, $warehouseItems) {
            $received = $receipt ? DB::table('technician_receipt_items')->where('technician_receipt_id', $receipt->id)->where('dispatch_item_id', $item->id)->value('received_quantity') : '0';
            $totals = ['consumed' => 0, 'returned' => 0, 'damaged' => 0, 'lost' => 0];
            foreach (DB::table('mobile_return_declaration_items')->where('dispatch_item_id', $item->id)->get() as $declared) {
                foreach ($totals as $key => $total) {
                    $totals[$key] += MobileContract::milli($declared->{'quantity_'.$key});
                }
            }

            $verified = $warehouseItems->get($item->id);
            $physical = $verified ? collect(['consumed', 'returned', 'damaged', 'lost'])->mapWithKeys(fn ($field) => ['quantity_'.$field => MobileContract::quantity(MobileContract::milli($verified->{'quantity_'.$field}))])->all() : null;

            return ['dispatch_item_id' => $item->id, 'product_id' => $item->product_id, 'serial_number' => $item->serial_number, 'is_returnable' => (bool) $item->is_returnable, 'quantity_dispatched' => MobileContract::quantity(MobileContract::milli($item->quantity)), 'quantity_received' => MobileContract::quantity(MobileContract::milli($received)),
                'quantity_pending' => MobileContract::quantity($warehouse ? 0 : max(0, MobileContract::milli($received) - array_sum($totals))),
                'warehouse_quantities' => $physical, ...collect($totals)->mapWithKeys(fn ($total, $key) => ['quantity_'.$key => MobileContract::quantity($total)])->all()];
        })->all();

        return ['dispatch_id' => $dispatch, 'revision' => $d->mobile_return_revision, 'warehouse_confirmed_at' => MobileContract::utc($warehouse?->returned_at), 'warehouse_return_id' => $warehouse?->id, 'items' => $items];
    }

    private function custodyReconciliation(object $dispatch): array
    {
        $rows = DB::table('event_dispatch_items')->where('event_dispatch_id', $dispatch->id)->orderBy('id')->get();
        $moves = DB::table('event_custody_movements')->whereIn('dispatch_item_id', $rows->pluck('id'))->orderBy('id')->get()->groupBy('dispatch_item_id');
        $reports = DB::table('mobile_return_declaration_items as i')->join('mobile_return_declarations as d', 'd.id', '=', 'i.declaration_id')->where('d.dispatch_id', $dispatch->id)->whereNull('d.superseded_by')->get(['i.*'])->groupBy('dispatch_item_id');
        $legacy = $dispatch->departure_id ? collect() : collect(app(\App\Services\Inventory\EventCustodyService::class)->legacyBalances($dispatch->technician_id))->keyBy('dispatch_item_id');
        $items = $rows->map(function ($item) use ($moves, $reports, $legacy) {
            $base = $legacy->get($item->id);
            $pending = $base['amount'] ?? 0;
            $custodians = [];
            if ($base) {
                $custodians[$base['custodian_id'].':field'] = ['custodian_id' => $base['custodian_id'], 'stage' => 'field', 'amount' => $pending];
            }
            foreach ($moves[$item->id] ?? [] as $move) {
                foreach ([[$move->from_user_id, $move->from_stage, -1], [$move->to_user_id, $move->to_stage, 1]] as [$person, $stage, $direction]) {
                    if (! $person || ! in_array($stage, ['field', 'transit'], true)) {
                        continue;
                    }
                    $key = $person.':'.$stage;
                    $custodians[$key] ??= ['custodian_id' => (int) $person, 'stage' => $stage, 'amount' => 0];
                    $custodians[$key]['amount'] += $direction * MobileContract::milli($move->quantity);
                    $pending += $direction * MobileContract::milli($move->quantity);
                }
            }
            // Explicit legacy receipts remain the baseline when the new flow adopted an older dispatch.
            $declared = [];
            foreach (['consumed', 'returned', 'damaged', 'lost'] as $kind) {
                $declared['quantity_'.$kind] = MobileContract::quantity(collect($reports[$item->id] ?? [])->sum(fn ($r) => MobileContract::milli($r->{'quantity_'.$kind})));
            }

            return ['dispatch_item_id' => $item->id, 'product_id' => $item->product_id, 'serial_number' => $item->serial_number, 'is_returnable' => (bool) $item->is_returnable, 'quantity_dispatched' => MobileContract::quantity(MobileContract::milli($item->quantity)), 'quantity_received' => MobileContract::quantity(MobileContract::milli($item->quantity)), 'quantity_pending' => MobileContract::quantity(max(0, $pending)), 'warehouse_quantities' => null, 'custodians' => collect($custodians)->filter(fn ($r) => $r['amount'] > 0)->map(function ($r) {
                $r['quantity'] = MobileContract::quantity($r['amount']);
                unset($r['amount']);

                return $r;
            })->values()->all(), ...$declared];
        })->all();

        return ['dispatch_id' => $dispatch->id, 'revision' => $dispatch->mobile_return_revision, 'warehouse_confirmed_at' => null, 'warehouse_return_id' => null, 'managed_custody' => true, 'operation_path' => 'event-custody', 'items' => $items];
    }

    public function declare(int $event, array $data, User $actor): array
    {
        return DB::transaction(function () use ($event, $data, $actor) {
            app(TechnicianEventService::class)->authorize($actor, $event, 'mobile.return', true);
            $d = InventoryData::get('event_dispatches', $data['dispatch_id'], true);
            abort_unless($d->event_id === $event && $d->technician_id === $actor->id, 403);
            MobileContract::conflict(! $d->departure_id && ! DB::table('event_custody_movements')->whereIn('dispatch_item_id', DB::table('event_dispatch_items')->where('event_dispatch_id', $d->id)->select('id'))->exists(), 'Esta carga usa la salida compartida. Declara el regreso desde Mi equipo para respetar transferencias, recolecciones e ingresos.', 'EVENT_CUSTODY_FLOW_REQUIRED');
            MobileContract::conflict(app(DispatchIdentityService::class)->matches($d), 'La identidad de la carga cambió; solicita revisión al almacén.', 'DISPATCH_VERSION_CONFLICT');
            MobileContract::conflict($d->status === 'received' && DB::table('technician_receipts')->where('event_dispatch_id', $d->id)->exists(), 'Registra la recepción antes de declarar una devolución.', 'RETURN_RECEIPT_REQUIRED');
            MobileContract::conflict($d->mobile_return_revision === (int) $data['expected_revision'], 'La conciliación cambió.', 'RETURN_REVISION_CONFLICT');
            MobileContract::conflict(! DB::table('event_returns')->where('event_dispatch_id', $d->id)->exists(), 'El almacén ya inició la conciliación física.', 'WAREHOUSE_RETURN_IN_PROGRESS');
            $available = collect($this->reconciliation($d->id)['items'])->keyBy('dispatch_item_id');
            $lines = [];
            foreach ($data['items'] as $item) {
                abort_unless($available->has($item['dispatch_item_id']), 403, 'La línea no pertenece al despacho.');
                $original = $available[$item['dispatch_item_id']];
                $total = 0;
                $product = Product::findOrFail($original['product_id']);
                foreach (['consumed', 'returned', 'damaged', 'lost'] as $field) {
                    $milli = MobileContract::milli($item['quantity_'.$field]);
                    if (app(MobileDispatchService::class)->precision($product) === 0 && $milli % 1000 !== 0) {
                        throw ValidationException::withMessages(['items' => ['El artículo requiere cantidades enteras.']]);
                    }
                    $total += $milli;
                }
                if ($total === 0) {
                    throw ValidationException::withMessages(['items' => ['Cada línea debe declarar una cantidad mayor que cero.']]);
                }
                $dispatchLine = InventoryData::get('event_dispatch_items', $item['dispatch_item_id']);
                app(DispatchIdentityService::class)->validateSerial($dispatchLine, $item['serial_number'] ?? null, $total);
                if (MobileContract::milli($item['quantity_damaged']) + MobileContract::milli($item['quantity_lost']) > 0 && trim($item['notes'] ?? '') === '') {
                    throw ValidationException::withMessages(['items' => 'Explica el daño o extravío en las notas del concepto.']);
                }
                MobileContract::conflict($total <= MobileContract::milli($original['quantity_pending']), 'La declaración excede lo recibido pendiente.', 'RETURN_QUANTITY_CONFLICT');
                if ($original['is_returnable'] && MobileContract::milli($item['quantity_consumed']) > 0) {
                    throw ValidationException::withMessages(['items' => ['El equipo retornable no puede declararse consumido.']]);
                }
                $lines[] = $item + ['quantity_pending' => MobileContract::quantity(MobileContract::milli($original['quantity_pending']) - $total)];
            }
            $id = InventoryData::insert('mobile_return_declarations', array_merge(collect($data)->except(['items', 'expected_revision'])->all(), app(MobileOperationService::class)->times($data), ['event_id' => $event, 'created_by' => $actor->id, 'revision' => $d->mobile_return_revision + 1]));
            foreach ($lines as $line) {
                InventoryData::insert('mobile_return_declaration_items', ['declaration_id' => $id, ...$line]);
            }
            InventoryData::update('event_dispatches', $d->id, ['mobile_return_revision' => $d->mobile_return_revision + 1]);
            InventoryData::update('events', $event, ['logistics_status' => 'awaiting_return']);
            app(AuditService::class)->record($actor->id, 'mobile_return_declared', 'mobile_return_declaration', $id, $data);
            app(DeparturePassService::class)->invalidate($event, $actor->id, 'Se declaró una devolución de la carga.');

            return ['data' => $this->show($id)];
        });
    }

    public function show(int $id): array
    {
        return MobileContract::dates((array) InventoryData::get('mobile_return_declarations', $id)) + ['items' => DB::table('mobile_return_declaration_items')->where('declaration_id', $id)->orderBy('id')->get()->map(fn ($i) => MobileContract::dates((array) $i))->all()];
    }

    public function list(int $event, User $actor): array
    {
        app(TechnicianEventService::class)->authorize($actor, $event);
        $dispatches = DB::table('event_dispatches')->where('event_id', $event)->where('technician_id', $actor->id)->whereIn('status', ['confirmed', 'received', 'closed'])->orderBy('id')->pluck('id');

        return MobileContract::page(DB::table('mobile_return_declarations')->whereIn('dispatch_id', $dispatches)->orderBy('id')->paginate(20), fn ($row) => $this->show($row->id)) + ['reconciliations' => $dispatches->map(fn ($id) => $this->reconciliation($id))->all()];
    }
}
