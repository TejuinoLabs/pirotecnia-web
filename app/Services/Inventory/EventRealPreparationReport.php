<?php

namespace App\Services\Inventory;

use App\Services\Mobile\MobileContract;
use Illuminate\Support\Facades\DB;

/** Batch read model for the existing, event-scoped preparation report. No catalog costs. */
final class EventRealPreparationReport
{
    public function commercial(array $events): array
    {
        if (! app(EventRequirementValidation::class)->available() || ! $events) {
            return [];
        }
        $requirements = DB::table('event_requirements')->whereIn('event_id', $events)->where('requires_validation', true)->orderBy('event_id')->orderBy('id')->get();
        $validations = app(EventRequirementValidation::class)->latest($requirements->pluck('id')->all());
        $allocations = DB::table('requirement_allocations')->whereIn('event_requirement_id', $requirements->pluck('id'))->whereIn('status', ['reserved', 'picked', 'dispatched', 'returned', 'consumed'])->get()->groupBy('event_requirement_id');

        return $requirements->map(function ($r) use ($validations, $allocations) {
            $v = $validations[$r->id] ?? null;

            return ['event_id' => $r->event_id, 'id' => $r->id, 'name' => $r->label, 'quantity' => $r->commercial_quantity, 'unit' => $r->commercial_unit, 'status' => $r->status, 'validated' => (bool) ($v && hash_equals($v->assignment_fingerprint, app(EventRequirementValidation::class)->fingerprint($r, $allocations[$r->id] ?? collect()))), 'validated_by' => $v?->validated_by, 'url' => route('events.preparation', $r->event_id)];
        })->all();
    }

    /** Event IDs must come from EventPreparationBoard's authorized query. */
    public function rows(array $events): array
    {
        if (! $events || ! app(EventRealPreparation::class)->available()) {
            return [];
        }
        $query = DB::table('requirement_allocations as a')->join('event_requirements as r', 'r.id', '=', 'a.event_requirement_id')->join('products as p', 'p.id', '=', 'a.product_id')->join('inventory_locations as l', 'l.id', '=', 'a.warehouse_location_id')->whereIn('r.event_id', $events);
        abort_if((clone $query)->count() > 10000, 422, 'Reduce el rango para consultar hasta 10,000 asignaciones.');
        $allocations = $query->orderBy('r.event_id')->orderBy('r.id')->orderBy('a.id')->get(['a.*', 'r.event_id', 'r.original_snapshot', 'r.snapshot as requirement_snapshot', 'r.quantity_required', ...(app(EventRequirementValidation::class)->available() ? ['r.requires_validation', 'r.commercial_unit', 'r.commercial_quantity', 'r.label'] : [DB::raw('0 as requires_validation'), DB::raw('NULL as commercial_unit'), DB::raw('NULL as commercial_quantity'), DB::raw('NULL as label')]), 'p.name', 'p.catalog_name', 'p.unit', 'l.name as warehouse']);
        $picks = DB::table('event_picking_items as i')->join('event_pickings as p', 'p.id', '=', 'i.event_picking_id')->whereIn('i.requirement_allocation_id', $allocations->pluck('id'))->where('p.status', 'completed')->where('i.status', 'confirmed')->get(['i.*'])->keyBy('requirement_allocation_id');
        $dispatches = DB::table('event_dispatch_items as i')->join('event_dispatches as d', 'd.id', '=', 'i.event_dispatch_id')->whereIn('i.requirement_allocation_id', $allocations->pluck('id'))->whereIn('d.status', ['confirmed', 'received', 'closed'])->get(['i.*', 'd.technician_id'])->groupBy('requirement_allocation_id');
        $ids = $dispatches->flatten()->pluck('id');
        $returns = DB::table('event_return_items as i')->join('event_returns as r', 'r.id', '=', 'i.event_return_id')->whereIn('i.dispatch_item_id', $ids)->where('r.status', 'confirmed')->get(['i.*'])->groupBy('dispatch_item_id');
        $custody = DB::table('event_custody_movements')->whereIn('dispatch_item_id', $ids)->get()->groupBy('dispatch_item_id');
        $requirements = DB::table('event_requirements')->whereIn('event_id', $events)->get()->keyBy('id');
        $validations = app(EventRequirementValidation::class)->latest($requirements->keys()->all());
        $allAssignments = DB::table('requirement_allocations')->whereIn('event_requirement_id', $requirements->keys())->whereIn('status', ['reserved', 'picked', 'dispatched', 'returned', 'consumed'])->get()->groupBy('event_requirement_id');
        $receipts = DB::table('technician_receipt_items')->whereIn('dispatch_item_id', $ids)->get()->groupBy('dispatch_item_id');

        return $allocations->map(function ($a) use ($picks, $dispatches, $returns, $custody, $receipts, $requirements, $validations, $allAssignments) {
            $amounts = array_fill_keys(['delivered', 'received', 'consumed', 'returned', 'damaged', 'lost'], 0);
            $technicians = [];
            foreach ($dispatches[$a->id] ?? [] as $d) {
                $amounts['delivered'] += MobileContract::milli($d->quantity);
                $technicians[] = $d->technician_id;
                foreach ($receipts[$d->id] ?? [] as $r) {
                    $amounts['received'] += MobileContract::milli($r->received_quantity);
                }
                foreach ($returns[$d->id] ?? [] as $r) {
                    foreach (['consumed', 'returned', 'damaged', 'lost'] as $kind) {
                        $amounts[$kind] += MobileContract::milli($r->{'quantity_'.$kind});
                    }
                }
                foreach ($custody[$d->id] ?? [] as $m) {
                    $key = ['storage' => 'returned', 'consumption' => 'consumed', 'quarantine' => 'damaged', 'loss' => 'lost'][$m->to_stage] ?? null;
                    if ($key) {
                        $amounts[$key] += MobileContract::milli($m->quantity);
                    }
                }
            }
            $amounts['pending_reconciliation'] = max(0, $amounts['delivered'] - $amounts['consumed'] - $amounts['returned'] - $amounts['damaged'] - $amounts['lost']);
            $snapshot = InventoryData::json($a->actual_snapshot);
            $original = InventoryData::json($a->original_snapshot);
            $requirement = $original['requirement'] ?? InventoryData::json($a->requirement_snapshot);
            $active = in_array($a->status, ['reserved', 'picked', 'dispatched', 'returned', 'consumed']);

            return ['event_id' => $a->event_id, 'requirement_id' => $a->event_requirement_id, 'allocation_id' => $a->id, 'commercial_quantity' => $a->commercial_quantity, 'commercial_unit' => $a->commercial_unit, 'requires_validation' => (bool) $a->requires_validation, 'validation_valid' => ! empty($validations[$a->event_requirement_id]) && hash_equals($validations[$a->event_requirement_id]->assignment_fingerprint, app(EventRequirementValidation::class)->fingerprint($requirements[$a->event_requirement_id], $allAssignments[$a->event_requirement_id] ?? collect())), 'original' => $a->label ?? $requirement['product_name'] ?? $requirement['category_name'] ?? $requirement['profile_name'] ?? 'Requerimiento #'.$a->event_requirement_id, 'required' => $a->quantity_required, 'name' => $snapshot['name'] ?? ($a->catalog_name ?: $a->name), 'unit' => $snapshot['unit'] ?? $a->unit, 'presentation' => $snapshot['presentation'] ?? $a->unit, 'warehouse' => $a->warehouse, 'kind' => $a->assignment_kind ?? 'direct', 'status' => $a->status, 'tracks_inventory' => (bool) $a->stock_tracked, 'assigned' => $active ? $a->quantity : '0.000', 'coverage' => $a->requires_validation ? null : ($active ? ($a->requirement_quantity ?? $a->quantity) : '0.000'), 'reserved' => $a->stock_tracked && in_array($a->status, ['reserved', 'picked']) ? $a->quantity : '0.000', 'prepared' => MobileContract::quantity($active ? max(MobileContract::milli($picks[$a->id]->quantity_picked ?? 0), $amounts['delivered']) : 0), 'technicians' => array_values(array_unique($technicians)), 'url' => route('events.preparation', $a->event_id)] + array_map(fn ($value) => MobileContract::quantity($value), $amounts);
        })->all();
    }
}
