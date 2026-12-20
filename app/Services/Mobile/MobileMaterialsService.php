<?php

namespace App\Services\Mobile;

use App\Models\User;
use Illuminate\Support\Facades\DB;

class MobileMaterialsService
{
    public function summary(int $event, User $actor, bool $withNextAction = true): array
    {
        $dispatches = DB::table('event_dispatches')->where('event_id', $event)->where('technician_id', $actor->id)->where('status', '!=', 'cancelled')->orderBy('id')->get();
        $delivered = $dispatches->whereIn('status', ['confirmed', 'received', 'closed'])->pluck('id');
        $receipts = DB::table('technician_receipts')->whereIn('event_dispatch_id', $delivered)->pluck('id');
        $intelligentPending = DB::table('inventory_capture_custodies')->where('event_id', $event)->where('responsible_id', $actor->id)->whereColumn('quantity', '>', 'returned_quantity')->count();
        $intelligentIncidents = DB::table('inventory_capture_incidents as i')->join('inventory_capture_drafts as d', 'd.id', '=', 'i.draft_id')->where('d.proposal->event_id', $event)->where('i.status', 'open')->count();
        $open = DB::table('mobile_incidents')->where('event_id', $event)->where('status', '!=', 'resolved')->count() + $intelligentIncidents;
        $counts = [
            'intelligent_pending_returns' => $intelligentPending,
            'intelligent_open_incidents' => $intelligentIncidents,
            'required_lines' => DB::table('event_requirements')->where('event_id', $event)->count(),
            'prepared_lines' => DB::table('event_picking_items')->whereIn('event_picking_id', DB::table('event_pickings')->where('event_id', $event)->where('status', '!=', 'cancelled')->select('id'))->where('status', 'confirmed')->whereNotIn('requirement_allocation_id', DB::table('requirement_allocations')->whereIn('status', ['cancelled', 'replaced'])->select('id'))->count(),
            'delivered_lines' => DB::table('event_dispatch_items')->whereIn('event_dispatch_id', $delivered)->count(),
            'verified_lines' => DB::table('technician_receipt_items')->whereIn('technician_receipt_id', $receipts)->count(),
            'open_discrepancies' => $open,
        ];
        $status = 'pending_dispatch';
        if ($intelligentIncidents) {
            $status = 'has_discrepancies';
        } elseif ($intelligentPending) {
            $status = 'awaiting_return';
        } elseif ($dispatches->isNotEmpty() && $dispatches->every(fn ($d) => $d->status === 'closed')) {
            $status = 'reconciled';
        } elseif ($open || DB::table('technician_receipts')->whereIn('id', $receipts)->where('status', 'quantity_mismatch')->exists()) {
            $status = 'has_discrepancies';
        } elseif (DB::table('mobile_return_declarations')->whereIn('dispatch_id', $dispatches->pluck('id'))->whereNull('warehouse_confirmed_at')->exists() || DB::table('event_returns')->whereIn('event_dispatch_id', $dispatches->pluck('id'))->where('status', 'draft')->exists()) {
            $status = 'awaiting_warehouse';
        } elseif (DB::table('events')->where('id', $event)->where('logistics_status', 'awaiting_return')->exists()) {
            $status = 'awaiting_return';
        } elseif (DB::table('event_departure_passes')->where('event_id', $event)->where('technician_id', $actor->id)->exists() && app(DeparturePassService::class)->show($event, $actor)['data']['status'] === 'valid') {
            $status = 'departure_authorized';
        } elseif ($dispatches->contains('status', 'confirmed')) {
            $status = 'ready_to_receive';
        } elseif ($dispatches->isNotEmpty() && $dispatches->every(fn ($d) => $d->status === 'received')) {
            $status = 'received';
        } elseif ($dispatches->isNotEmpty() || DB::table('event_preparations')->where('event_id', $event)->whereIn('status', ['in_progress', 'ready'])->exists() || DB::table('event_pickings')->where('event_id', $event)->exists()) {
            $status = 'preparing';
        }

        $departure = $withNextAction ? DB::table('event_departures as d')->join('event_departure_events as e', 'e.departure_id', '=', 'd.id')->where('e.event_id', $event)->where('d.technician_id', $actor->id)->orderByDesc('d.id')->first(['d.id', 'd.status']) : null;

        return ['materials_status' => $status, 'materials_summary' => $counts, 'materials_next_action' => $departure ? ['kind' => 'departure', 'departure_id' => $departure->id, 'path' => 'event-departures/'.$departure->id, 'label' => in_array($departure->status, ['in_field', 'closed'], true) ? 'Ver mi equipo, regreso y comprobantes' : 'Verificar salida agrupada'] : null];
    }

    public function hasPendingCustody(int $event): bool
    {
        if ($this->hasIntelligentCustody($event) || DB::table('inventory_capture_incidents as i')->join('inventory_capture_drafts as d', 'd.id', '=', 'i.draft_id')->where('d.proposal->event_id', $event)->where('i.status', 'open')->exists()) {
            return true;
        }
        $managed = DB::table('event_custody_movements as m')->join('event_dispatch_items as i', 'i.id', '=', 'm.dispatch_item_id')->join('event_dispatches as d', 'd.id', '=', 'i.event_dispatch_id')->where('d.event_id', $event)->whereNotNull('d.departure_id')->whereNotExists(fn ($q) => $q->selectRaw('1')->from('event_departure_lines as l')->whereColumn('l.departure_id', 'd.departure_id')->whereColumn('l.requirement_id', 'i.event_requirement_id')->where('l.shared', true))->selectRaw("SUM(CASE WHEN m.to_stage IN ('field','transit') THEN m.quantity ELSE 0 END - CASE WHEN m.from_stage IN ('field','transit') THEN m.quantity ELSE 0 END) as pending")->value('pending') ?? 0;
        if ($managed > 0) {
            return true;
        }
        foreach (DB::table('event_dispatches')->where('event_id', $event)->whereNull('departure_id')->where('status', 'received')->pluck('id') as $id) {
            foreach (app(MobileReturnService::class)->reconciliation($id)['items'] as $item) {
                if (MobileContract::milli($item['quantity_pending']) > 0) {
                    return true;
                }
            }
        }

        return DB::table('mobile_incidents')->where('event_id', $event)->whereIn('category', ['missing_item', 'damaged_item', 'quantity_mismatch'])->where('status', '!=', 'resolved')->exists();
    }

    public function hasIntelligentCustody(int $event, ?int $responsible = null): bool
    {
        return DB::table('inventory_capture_custodies')->where('event_id', $event)->when($responsible, fn ($q) => $q->where('responsible_id', $responsible))->whereColumn('quantity', '>', 'returned_quantity')->exists();
    }
}
