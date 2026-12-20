<?php

namespace App\Services\Inventory;

use App\Models\User;
use App\Services\Mobile\MobileContract;
use Illuminate\Support\Facades\DB;

class EventDepartureResolutionService
{
    public function apply(User $actor, object $departure, string $action, array $data): void
    {
        InventoryData::assert(filled($data['notes'] ?? null), 'Documenta el motivo de esta operación.');
        if ($action === 'extend') {
            InventoryData::update('event_departures', $departure->id, ['return_due_at' => $data['return_due_at']]);

            return;
        }
        if ($action === 'release_pending') {
            foreach ($data['line_ids'] as $id) {
                $line = InventoryData::get('event_departure_lines', $id, true);
                abort_unless((int) $line->departure_id === (int) $departure->id, 404);
                $pending = MobileContract::milli($line->quantity_prepared) - MobileContract::milli($line->quantity_released) - MobileContract::milli($line->quantity_cancelled);
                InventoryData::assert($pending > 0, 'La partida no tiene cantidades pendientes.');
                InventoryData::assert(! DB::table('event_departure_handoff_items as i')->join('event_departure_handoffs as h', 'h.id', '=', 'i.handoff_id')->where('i.line_id', $id)->whereNotIn('h.status', ['released', 'cancelled'])->exists(), 'Cancela o resuelve expresamente el acuse pendiente de esta partida.');
                $allocation = InventoryData::get('requirement_allocations', $line->allocation_id, true);
                if (in_array($allocation->status, ['reserved', 'picked'], true)) {
                    InventoryData::assert(MobileContract::milli($allocation->quantity) === $pending, 'La reserva cambió; revisa nuevamente la preparación.');
                    app(InventorySupplyService::class)->release($allocation, $pending / 1000, $actor->id, $data['notes']);
                }
                InventoryData::update('event_departure_lines', $id, ['quantity_cancelled' => MobileContract::quantity(MobileContract::milli($line->quantity_cancelled) + $pending), 'is_active' => false]);
            }

            return;
        }
        InventoryData::assert($action === 'close', 'Acción inválida.');
        InventoryData::assert(! DB::table('event_departure_handoffs')->where('departure_id', $departure->id)->whereNotIn('status', ['released', 'cancelled'])->exists(), 'Hay acuses pendientes o liberaciones parciales sin resolver.');
        InventoryData::assert(! DB::table('event_departure_lines')->where('departure_id', $departure->id)->where('is_active', true)->whereRaw('quantity_prepared > quantity_released + quantity_cancelled')->exists(), 'Hay cantidades preparadas sin entregar o liberar.');
        $pending = DB::table('event_custody_movements')->where('departure_id', $departure->id)->selectRaw("SUM(CASE WHEN to_stage IN ('field','transit') THEN quantity ELSE 0 END - CASE WHEN from_stage IN ('field','transit') THEN quantity ELSE 0 END) as total")->value('total') ?? 0;
        InventoryData::assert(MobileContract::milli($pending) === 0, 'Todavía hay equipo bajo custodia en campo o pendiente de ingreso.');
        InventoryData::assert(! DB::table('event_kit_loans')->where('departure_id', $departure->id)->where('status', '!=', 'closed')->exists(), 'Revisa físicamente los kits y cierra su préstamo antes de cerrar la salida.');
        $handoffs = DB::table('event_departure_handoffs')->where('departure_id', $departure->id)->pluck('id');
        $dispatchItems = DB::table('event_dispatch_items as i')->join('event_dispatches as d', 'd.id', '=', 'i.event_dispatch_id')->where('d.departure_id', $departure->id)->pluck('i.id');
        $collections = DB::table('event_collection_items')->whereIn('dispatch_item_id', $dispatchItems)->pluck('collection_id');
        $intakes = DB::table('event_intakes')->whereIn('collection_id', $collections)->pluck('id');
        $transfers = DB::table('event_custody_transfer_items')->whereIn('dispatch_item_id', $dispatchItems)->pluck('transfer_id');
        InventoryData::assert(! DB::table('mobile_incidents')->where('status', '!=', 'resolved')->where(fn ($q) => $q->where(fn ($q) => $q->where('origin_type', 'departure')->where('origin_id', $departure->id))->orWhere(fn ($q) => $q->where('origin_type', 'handoff')->whereIn('origin_id', $handoffs))->orWhere(fn ($q) => $q->where('origin_type', 'collection')->whereIn('origin_id', $collections))->orWhere(fn ($q) => $q->where('origin_type', 'intake')->whereIn('origin_id', $intakes))->orWhere(fn ($q) => $q->where('origin_type', 'transfer')->whereIn('origin_id', $transfers))->orWhereIn('dispatch_item_id', $dispatchItems))->exists(), 'Hay incidencias vinculadas pendientes de revisión o decisión.');
        InventoryData::update('event_departures', $departure->id, ['status' => 'closed', 'closed_at' => now()]);
        foreach (DB::table('event_dispatch_items')->whereIn('id', $dispatchItems)->get() as $item) {
            $returned = DB::table('event_intake_items')->where('dispatch_item_id', $item->id)->whereRaw('quantity_good + quantity_damaged > 0')->exists();
            InventoryData::update('requirement_allocations', $item->requirement_allocation_id, ['status' => $returned ? 'returned' : 'consumed']);
        }
        DB::table('event_dispatches')->where('departure_id', $departure->id)->where('status', 'received')->update(['status' => 'closed', 'updated_at' => now()]);
        foreach (DB::table('event_departure_events')->where('departure_id', $departure->id)->pluck('event_id') as $event) {
            app(EventReturnService::class)->closeReconciledEvent($event, $actor->id);
        }
        DB::table('events')->where('active_departure_id', $departure->id)->update(['active_departure_id' => null, 'updated_at' => now()]);
    }
}
