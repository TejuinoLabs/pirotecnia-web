<?php

namespace App\Services\Inventory;

use App\Models\User;
use App\Services\AuthorizationScopes\WarehouseScope;
use App\Services\Mobile\MobileContract;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

/** Delivery, independent receipt and physical release are distinct, versioned declarations. */
class EventHandoffService
{
    private function sources(object $departure): void
    {
        foreach (DB::table('event_departure_events')->where('departure_id', $departure->id)->get() as $link) {
            $event = InventoryData::get('events', $link->event_id, true);
            MobileContract::conflict((int) $event->responsible_technician_id === (int) $departure->technician_id && hash_equals($link->source_version, app(EventPreparationOperations::class)->version($event)), 'Cambió el evento o su preparación. Revisa los cambios y actualiza la salida.', 'DEPARTURE_SOURCE_CHANGED');
        }
    }

    private function handoff(object $departure, int $id): object
    {
        $handoff = InventoryData::get('event_departure_handoffs', $id, true);
        abort_unless((int) $handoff->departure_id === (int) $departure->id, 404);
        InventoryData::assert(! in_array($handoff->status, ['released', 'cancelled'], true), 'El acuse ya es inmutable. Corrige mediante una operación vinculada.');

        return $handoff;
    }

    private function revoke(object $handoff, int $actor, string $reason): void
    {
        if ($handoff->pass_id) {
            DB::table('event_departure_passes')->where('id', $handoff->pass_id)->whereNull('revoked_at')->update(['revoked_at' => now(), 'revoked_by' => $actor, 'revocation_reason' => $reason, 'updated_at' => now()]);
        }
    }

    private function status(object $departure, string $status): void
    {
        InventoryData::update('event_departures', $departure->id, ['status' => $departure->departed_at ? 'in_field' : $status]);
    }

    public function apply(object $departure, string $action, array $data, User $actor): void
    {
        if ($action === 'deliver') {
            $this->deliver($departure, $data, $actor);

            return;
        }
        $handoff = $this->handoff($departure, $data['handoff_id']);
        if ($action === 'receive') {
            $this->receive($departure, $handoff, $data, $actor);
        } elseif ($action === 'correct_delivery') {
            $this->correct($departure, $handoff, $data, $actor);
        } elseif ($action === 'cancel_handoff') {
            InventoryData::assert(filled($data['notes'] ?? null), 'Explica por qué cancelas las cantidades no liberadas.');
            $this->revoke($handoff, $actor->id, $data['notes']);
            DB::table('inventory_assets')->whereIn('handoff_item_hold_id', DB::table('event_departure_handoff_items')->where('handoff_id', $handoff->id)->select('id'))->update(['handoff_item_hold_id' => null, 'updated_at' => now()]);
            foreach (DB::table('event_departure_handoff_items')->where('handoff_id', $handoff->id)->get() as $item) {
                InventoryData::update('event_departure_handoff_items', $item->id, ['quantity_cancelled' => MobileContract::quantity(MobileContract::milli($item->quantity_delivered) - MobileContract::milli($item->quantity_released)), 'notes' => $data['notes']]);
            }
            $released = DB::table('event_departure_handoff_items')->where('handoff_id', $handoff->id)->where('quantity_released', '>', 0)->exists();
            InventoryData::update('event_departure_handoffs', $handoff->id, ['status' => $released ? 'released' : 'cancelled', 'version' => $handoff->version + 1]);
            $this->status($departure, 'ready_for_delivery');
        } elseif ($action === 'issue_pass') {
            $this->issue($departure, $handoff, $data, $actor);
        } elseif ($action === 'release') {
            $this->release($departure, $handoff, $actor);
        } else {
            abort(404);
        }
    }

    private function deliver(object $departure, array $data, User $actor): void
    {
        abort_if((int) $departure->technician_id === $actor->id, 403, 'La entrega y la recepción necesitan personas distintas.');
        $this->sources($departure);
        InventoryData::assert(! DB::table('event_departure_handoffs')->where('departure_id', $departure->id)->whereNotIn('status', ['released', 'cancelled'])->exists(), 'Resuelve o cancela expresamente el acuse pendiente antes de registrar otra entrega.');
        $lines = DB::table('event_departure_lines')->where('departure_id', $departure->id)->where('is_active', true)->lockForUpdate()->get()->keyBy('id');
        $id = InventoryData::insert('event_departure_handoffs', ['departure_id' => $departure->id, 'folio' => 'ENT-'.Str::upper(Str::random(10)), 'delivered_by' => $actor->id, 'delivered_at' => $data['occurred_at'] ?? now(), 'notes' => $data['notes'] ?? null]);
        foreach ($data['items'] as $entry) {
            $line = $lines->get($entry['line_id']);
            abort_unless($line, 404);
            $quantity = MobileContract::milli($entry['quantity']);
            InventoryData::assert($quantity > 0 && $quantity <= MobileContract::milli($line->quantity_prepared) - MobileContract::milli($line->quantity_released) - MobileContract::milli($line->quantity_cancelled), 'La entrega excede lo preparado pendiente de esa partida.');
            $snapshot = InventoryData::json($line->snapshot);
            app(\App\Services\Mobile\MobileDispatchService::class)->validateQuantity((object) $snapshot, $quantity);
            app(WarehouseScope::class)->assert($actor, (int) $snapshot['warehouse_location_id']);
            $assets = $entry['asset_ids'] ?? [];
            if (! empty($entry['asset_codes'])) {
                InventoryData::assert(! $assets, 'Usa códigos o selección de activos; no mezcles ambas capturas.');
                $assets = DB::table('inventory_assets')->where('product_id', $line->product_id)->where(fn ($q) => $q->whereIn('code', $entry['asset_codes'])->orWhereIn('serial_number', $entry['asset_codes']))->pluck('id')->all();
                InventoryData::assert(count($assets) === count($entry['asset_codes']), 'Un código no corresponde a una unidad registrada de este artículo.');
            }
            if ($snapshot['tracks_individual_assets']) {
                InventoryData::assert(count($assets) * 1000 === $quantity, 'Identifica cada unidad física de esta entrega.');
            }
            if ($assets) {
                InventoryData::assert(count($assets) * 1000 === $quantity, 'Selecciona una identidad por cada unidad entregada.');
                $found = DB::table('inventory_assets')->whereIn('id', $assets)->where('product_id', $line->product_id)->where('location_id', $snapshot['warehouse_location_id'])->whereNull('responsible_id')->whereNull('handoff_item_hold_id')->where('condition', 'good')->lockForUpdate()->get();
                InventoryData::assert($found->count() === count($assets), 'Un activo no está disponible o no pertenece al artículo y almacén.');
                $snapshot['assets'] = $found->map(fn ($a) => ['id' => $a->id, 'code' => $a->code, 'serial_number' => $a->serial_number])->all();
            }
            $itemId = InventoryData::insert('event_departure_handoff_items', ['handoff_id' => $id, 'line_id' => $line->id, 'quantity_delivered' => MobileContract::quantity($quantity), 'notes' => $entry['notes'] ?? null, 'warehouse_notes' => $entry['notes'] ?? null, 'preparation_revision' => DB::table('event_physical_preparation_items')->where('event_requirement_id', $line->requirement_id)->value('revision'), 'snapshot' => $snapshot]);
            if ($assets) {
                DB::table('inventory_assets')->whereIn('id', $assets)->update(['handoff_item_hold_id' => $itemId, 'updated_at' => now()]);
            }
        }
        $this->status($departure, 'pending_confirmation');
    }

    private function receive(object $departure, object $handoff, array $data, User $actor): void
    {
        abort_unless((int) $departure->technician_id === $actor->id && (int) $handoff->delivered_by !== $actor->id, 403, 'Solo el receptor responsable puede declarar lo que recibió.');
        $sourceEvents = DB::table('event_departure_lines')->whereIn('id', DB::table('event_departure_handoff_items')->where('handoff_id', $handoff->id)->select('line_id'))->pluck('event_id');
        abort_if(DB::table('event_preparations')->whereIn('event_id', $sourceEvents)->where('sealed_by', $actor->id)->exists(), 403, 'El primer llenado y la recepción requieren revisores independientes.');
        $this->revoke($handoff, $actor->id, 'Se actualizó una declaración de recepción.');
        foreach ($data['items'] as $entry) {
            $item = InventoryData::get('event_departure_handoff_items', $entry['item_id'], true);
            abort_unless((int) $item->handoff_id === (int) $handoff->id, 404);
            InventoryData::assert(MobileContract::milli($item->quantity_released) === 0, 'No modifiques recepciones de cantidades que ya salieron físicamente.');
            $line = InventoryData::get('event_departure_lines', $item->line_id);
            $quantity = MobileContract::milli($entry['quantity']);
            InventoryData::assert($quantity >= 0 && $quantity <= MobileContract::milli($line->quantity_prepared), 'La cantidad recibida no puede exceder lo preparado. Reporta material adicional por separado.');
            $snapshot = InventoryData::json($item->snapshot);
            app(\App\Services\Mobile\MobileDispatchService::class)->validateQuantity((object) $snapshot, $quantity);
            $receivedAssets = [];
            if (! empty($snapshot['assets']) && $quantity > 0) {
                $codes = $entry['asset_codes'] ?? [];
                $receivedAssets = collect($snapshot['assets'])->filter(fn ($asset) => in_array($asset['code'], $codes, true) || ($asset['serial_number'] && in_array($asset['serial_number'], $codes, true)))->pluck('id')->values()->all();
                InventoryData::assert(count($receivedAssets) * 1000 === $quantity && count($codes) === count($receivedAssets), 'Verifica independientemente el código de cada unidad que recibiste.');
            }
            if ($quantity !== MobileContract::milli($item->quantity_delivered) || ($entry['condition'] ?? 'good') !== 'good') {
                InventoryData::assert(filled($entry['notes'] ?? null), 'Explica la cantidad diferente o condición observada.');
                app(EventOperationIncidentService::class)->detect($line->event_id, 'handoff', $handoff->id, 'handoff:'.$handoff->id.':item:'.$item->id, 'quantity_mismatch', 'Diferencia entre entrega y recepción independiente. '.$entry['notes'], $actor->id);
            }
            InventoryData::update('event_departure_handoff_items', $item->id, ['quantity_received' => MobileContract::quantity($quantity), 'received_asset_ids' => $receivedAssets, 'condition' => $entry['condition'] ?? 'good', 'notes' => $entry['notes'] ?? null, 'technician_notes' => $entry['notes'] ?? null, 'verified_revision' => $item->delivered_revision, 'received_by' => $actor->id, 'received_at' => $data['occurred_at'] ?? now()]);
            app(AuditService::class)->record($actor->id, 'sheet_line_received', 'handoff_item', $item->id, ['quantity_received' => MobileContract::quantity($quantity), 'condition' => $entry['condition'] ?? 'good', 'technician_notes' => $entry['notes'] ?? null, 'verified_revision' => $item->delivered_revision], (array) $item);
        }
        $all = DB::table('event_departure_handoff_items')->where('handoff_id', $handoff->id)->get();
        $complete = $all->every(fn ($i) => $i->quantity_received !== null && MobileContract::milli($i->quantity_received) === MobileContract::milli($i->quantity_delivered) && $i->condition === 'good');
        InventoryData::update('event_departure_handoffs', $handoff->id, ['status' => $complete ? 'verified' : 'quantity_mismatch', 'received_by' => $actor->id, 'received_at' => $data['occurred_at'] ?? now(), 'pass_id' => null, 'version' => $handoff->version + 1]);
        $this->status($departure, $complete ? 'verified' : 'pending_confirmation');
        foreach (DB::table('event_departure_lines')->whereIn('id', $all->pluck('line_id'))->pluck('event_id')->unique() as $eventId) {
            app(\App\Services\Events\EventTechnicianSheet::class)->notify($eventId, $complete ? 'receive' : 'differences', $handoff->version + 1, (int) $handoff->delivered_by);
        }
    }

    private function correct(object $departure, object $handoff, array $data, User $actor): void
    {
        abort_if((int) $departure->technician_id === $actor->id, 403);
        InventoryData::assert(filled($data['notes'] ?? null), 'Explica la corrección de entrega.');
        $this->revoke($handoff, $actor->id, $data['notes']);
        foreach ($data['items'] as $entry) {
            $item = InventoryData::get('event_departure_handoff_items', $entry['item_id'], true);
            abort_unless((int) $item->handoff_id === (int) $handoff->id, 404);
            $line = InventoryData::get('event_departure_lines', $item->line_id);
            $quantity = MobileContract::milli($entry['quantity']);
            InventoryData::assert($line->is_active && MobileContract::milli($item->quantity_released) === 0 && $quantity > 0 && $quantity <= MobileContract::milli($line->quantity_prepared) - MobileContract::milli($line->quantity_released) - MobileContract::milli($line->quantity_cancelled), 'La cantidad corregida no corresponde al surtido pendiente.');
            app(\App\Services\Mobile\MobileDispatchService::class)->validateQuantity((object) InventoryData::json($item->snapshot), $quantity);
            $assets = InventoryData::json($item->snapshot)['assets'] ?? [];
            InventoryData::assert(! $assets || count($assets) * 1000 === $quantity, 'Para cambiar unidades identificadas, cancela este acuse y registra otro con los códigos correctos.');
            InventoryData::update('event_departure_handoff_items', $item->id, ['quantity_delivered' => MobileContract::quantity($quantity), 'quantity_received' => null, 'condition' => 'good', 'warehouse_notes' => $data['notes'], 'verified_revision' => null, 'delivered_revision' => $item->delivered_revision + 1, 'notes' => $data['notes']]);
            app(AuditService::class)->record($actor->id, 'sheet_line_corrected', 'handoff_item', $item->id, ['quantity_delivered' => MobileContract::quantity($quantity), 'warehouse_notes' => $data['notes'], 'delivered_revision' => $item->delivered_revision + 1, 'quantity_received' => null], (array) $item);
        }
        InventoryData::update('event_departure_handoffs', $handoff->id, ['status' => 'pending_confirmation', 'pass_id' => null, 'version' => $handoff->version + 1]);
        $this->status($departure, 'pending_confirmation');
    }

    private function issue(object $departure, object $handoff, array $data, User $actor): void
    {
        $this->sources($departure);
        InventoryData::assert((int) $handoff->received_by === (int) $departure->technician_id && (int) $handoff->delivered_by !== (int) $departure->technician_id, 'Se necesita una declaración independiente del receptor.');
        $items = DB::table('event_departure_handoff_items')->where('handoff_id', $handoff->id)->whereColumn('quantity_delivered', '>', 'quantity_released')->where('quantity_cancelled', 0)->get();
        $selected = isset($data['item_ids']) ? $items->whereIn('id', $data['item_ids']) : $items;
        InventoryData::assert($selected->isNotEmpty() && (! isset($data['item_ids']) || $selected->count() === count($data['item_ids'])), 'Selecciona partidas pendientes del acuse.');
        InventoryData::assert($selected->count() === $items->count() || ! empty($data['partial_confirmed']), 'Confirma explícitamente que las otras partidas permanecen pendientes.');
        foreach ($selected as $item) {
            $line = InventoryData::get('event_departure_lines', $item->line_id);
            InventoryData::assert($line->is_active && $item->quantity_received !== null && (int) $item->verified_revision === (int) $item->delivered_revision && MobileContract::milli($item->quantity_received) === MobileContract::milli($item->quantity_delivered) && $item->condition === 'good', 'Existen partidas sin recepción, con diferencias o daños. No se puede emitir conformidad completa.');
        }
        $this->revoke($handoff, $actor->id, 'Se emitió una nueva revisión del pase.');
        $event = (int) DB::table('event_departure_events')->where('departure_id', $departure->id)->min('event_id');
        $version = (int) DB::table('event_departure_passes')->where('event_id', $event)->where('technician_id', $departure->technician_id)->max('version') + 1;
        $pass = InventoryData::insert('event_departure_passes', ['departure_id' => $departure->id, 'handoff_id' => $handoff->id, 'event_id' => $event, 'technician_id' => $departure->technician_id, 'folio' => 'PASE-'.Str::upper(Str::random(12)), 'version' => $version, 'dispatches' => [],
            'departure_version' => $departure->version + 1, 'handoff_item_ids' => $selected->pluck('id')->values()->all(), 'handoff_snapshot' => ['folio' => $handoff->folio, 'delivered_by' => $handoff->delivered_by, 'received_by' => $handoff->received_by, 'items' => $selected->values()->all()],
            'issued_by' => $actor->id, 'issued_at' => now(), 'expires_at' => now()->addDay()]);
        InventoryData::update('event_departure_handoffs', $handoff->id, ['status' => 'authorized', 'pass_id' => $pass, 'version' => $handoff->version + 1]);
        $this->status($departure, 'ready_to_depart');
    }

    private function release(object $departure, object $handoff, User $actor): void
    {
        abort_if((int) $departure->technician_id === $actor->id, 403, 'La liberación física requiere otro operador autorizado de almacén.');
        $this->sources($departure);
        InventoryData::assert($handoff->status === 'authorized' && $handoff->pass_id, 'Primero verifica la recepción y solicita el pase del servidor.');
        $pass = InventoryData::get('event_departure_passes', $handoff->pass_id, true);
        MobileContract::conflict(! $pass->revoked_at && $pass->expires_at >= now()->toDateTimeString() && (int) $pass->departure_version === (int) $departure->version, 'El pase venció o cambió la salida. Solicita otra revisión.', 'DEPARTURE_PASS_CHANGED');
        $items = DB::table('event_departure_handoff_items')->where('handoff_id', $handoff->id)->whereIn('id', InventoryData::json($pass->handoff_item_ids))->orderBy('id')->lockForUpdate()->get();
        foreach ($items as $item) {
            $line = InventoryData::get('event_departure_lines', $item->line_id, true);
            $amount = MobileContract::milli($item->quantity_received);
            InventoryData::assert($amount > 0 && $amount === MobileContract::milli($item->quantity_delivered) && MobileContract::milli($item->quantity_released) === 0, 'La recepción o liberación de esta partida cambió.');
            $taken = app(EventDepartureAllocation::class)->take($line, $amount, $actor->id);
            $dispatch = app(EventDispatchService::class)->create($line->event_id, ['picking_id' => $taken['picking_id'], 'technician_id' => $departure->technician_id, '_departure_id' => $departure->id, '_handoff_id' => $handoff->id, 'notes' => 'Salida consolidada '.$departure->folio], $actor->id)['dispatch'];
            $snapshot = InventoryData::json($item->snapshot);
            app(\App\Services\Mobile\MobileDispatchService::class)->validateQuantity((object) $snapshot, $amount);
            if (! empty($snapshot['assets'])) {
                $dispatchItem = (int) DB::table('event_dispatch_items')->where('event_dispatch_id', $dispatch['id'])->value('id');
                app(EventDispatchService::class)->identify($dispatch['id'], ['expected_version' => $dispatch['version'], 'items' => [['dispatch_item_id' => $dispatchItem, 'serial_numbers' => array_map(fn ($a) => $a['serial_number'] ?: $a['code'], $snapshot['assets'])]]], $actor->id);
            }
            app(EventDispatchService::class)->confirm($dispatch['id'], $actor->id);
            $d = InventoryData::get('event_dispatches', $dispatch['id']);
            $rows = DB::table('event_dispatch_items')->where('event_dispatch_id', $d->id)->get();
            app(TechnicianReceiptService::class)->receive($d->id, ['expected_version' => $d->version, 'items' => $rows->map(fn ($i) => ['dispatch_item_id' => $i->id, 'received_quantity' => $i->quantity, 'status' => 'received', 'notes' => 'Acuse independiente '.$handoff->folio, 'serial_number' => $i->serial_number])->all(), 'notes' => 'Recepción verificada antes de liberar: '.$handoff->folio], $handoff->received_by);
            foreach ($rows as $row) {
                InventoryData::insert('event_custody_movements', ['departure_id' => $departure->id, 'dispatch_item_id' => $row->id, 'product_id' => $row->product_id, 'kind' => 'release', 'from_user_id' => null, 'to_user_id' => $departure->technician_id, 'from_stage' => 'storage', 'to_stage' => 'field', 'quantity' => $row->quantity, 'source_type' => 'event_dispatch', 'source_id' => $d->id, 'stock_movement_id' => $row->dispatch_movement_id, 'occurred_at' => now(), 'actor_id' => $actor->id, 'notes' => $handoff->notes, 'snapshot' => $snapshot + ['serial_number' => $row->serial_number, 'event_id' => $line->event_id, 'shared' => (bool) $line->shared, 'handoff_id' => $handoff->id]]);
            }
            InventoryData::update('event_departure_lines', $line->id, ['quantity_released' => MobileContract::quantity(MobileContract::milli($line->quantity_released) + $amount)]);
            InventoryData::update('event_departure_handoff_items', $item->id, ['quantity_released' => MobileContract::quantity($amount)]);
        }
        $pending = DB::table('event_departure_handoff_items')->where('handoff_id', $handoff->id)->whereRaw('quantity_delivered > quantity_released + quantity_cancelled')->exists();
        InventoryData::update('event_departure_handoffs', $handoff->id, ['status' => $pending ? 'partially_released' : 'released', 'released_by' => $actor->id, 'released_at' => now(), 'version' => $handoff->version + 1]);
        InventoryData::update('event_departures', $departure->id, ['status' => 'in_field', 'departed_at' => $departure->departed_at ?? now()]);
        foreach (DB::table('event_departure_events')->where('departure_id', $departure->id)->get() as $link) {
            DB::table('event_departure_events')->where('id', $link->id)->update(['source_version' => app(EventPreparationOperations::class)->version(InventoryData::get('events', $link->event_id)), 'updated_at' => now()]);
        }
    }
}
