<?php

namespace App\Services\Inventory;

use App\Models\User;
use App\Services\AuthorizationScopes\WarehouseScope;
use App\Services\Mobile\MobileContract;
use Illuminate\Support\Facades\DB;

/** Quantities owed by people, derived from evidence; warehouse balances remain authoritative. */
class EventCustodyService
{
    public function legacyBalances(?int $owner = null, ?string $cutoff = null, ?int $warehouse = null): array
    {
        $receipts = DB::table('technician_receipt_items as r')->join('technician_receipts as t', 't.id', '=', 'r.technician_receipt_id')->join('event_dispatch_items as i', 'i.id', '=', 'r.dispatch_item_id')->join('event_dispatches as d', 'd.id', '=', 'i.event_dispatch_id')->join('products as p', 'p.id', '=', 'i.product_id')->whereNull('d.departure_id')->when($owner, fn ($q) => $q->where('t.technician_id', $owner))->when($warehouse, fn ($q) => $q->where('d.warehouse_location_id', $warehouse))->when($cutoff, fn ($q) => $q->where('t.received_at', '<=', $cutoff)->where('t.created_at', '<=', $cutoff))->orderBy('r.id')->get(['r.dispatch_item_id', 'r.received_quantity', 't.technician_id', 'd.event_id', 'i.product_id', 'p.name', 'p.unit']);
        $returns = DB::table('event_return_items as i')->join('event_returns as r', 'r.id', '=', 'i.event_return_id')->whereIn('i.dispatch_item_id', $receipts->pluck('dispatch_item_id'))->where('r.status', 'confirmed')->when($cutoff, fn ($q) => $q->where('r.returned_at', '<=', $cutoff)->where('r.created_at', '<=', $cutoff))->groupBy('i.dispatch_item_id')->selectRaw('i.dispatch_item_id, SUM(i.quantity_returned + i.quantity_damaged + i.quantity_consumed + i.quantity_lost) as total')->pluck('total', 'dispatch_item_id');

        return $receipts->map(fn ($r) => ['custodian_id' => (int) $r->technician_id, 'stage' => 'field', 'dispatch_item_id' => $r->dispatch_item_id, 'product_id' => $r->product_id, 'name' => $r->name, 'unit' => $r->unit, 'event_id' => $r->event_id, 'departure_id' => null, 'amount' => max(0, MobileContract::milli($r->received_quantity) - MobileContract::milli($returns[$r->dispatch_item_id] ?? 0))])->all();
    }

    public function authorize(User $actor, int $owner): void
    {
        abort_unless($actor->status === 'active', 403);
        if ($owner === $actor->id && app(\App\Services\Authorization\EventAccess::class)->any($actor, 'mobile.receive')) {
            return;
        }
        abort_unless(app(\App\Services\Authorization\EventAccess::class)->any($actor, 'inventory.return'), 403);
    }

    public function lines(User $actor, int $owner): array
    {
        $this->authorize($actor, $owner);
        $moves = DB::table('event_custody_movements')->where(fn ($q) => $q->where('from_user_id', $owner)->orWhere('to_user_id', $owner))->orderBy('id')->get();
        $totals = [];
        foreach ($moves as $move) {
            if ((int) $move->to_user_id === $owner && in_array($move->to_stage, ['field', 'transit'], true)) {
                $key = $move->dispatch_item_id.':'.$move->to_stage;
                $totals[$key] = ($totals[$key] ?? 0) + MobileContract::milli($move->quantity);
            }
            if ((int) $move->from_user_id === $owner && in_array($move->from_stage, ['field', 'transit'], true)) {
                $key = $move->dispatch_item_id.':'.$move->from_stage;
                $totals[$key] = ($totals[$key] ?? 0) - MobileContract::milli($move->quantity);
            }
        }
        // Only explicit independent receipts establish legacy custody. Unknown history stays unknown.
        foreach ($this->legacyBalances($owner) as $receipt) {
            $key = $receipt['dispatch_item_id'].':field';
            $totals[$key] = ($totals[$key] ?? 0) + $receipt['amount'];
        }
        $ids = collect(array_keys($totals))->map(fn ($k) => (int) explode(':', $k)[0])->unique();
        $sources = DB::table('event_dispatch_items as i')->join('event_dispatches as d', 'd.id', '=', 'i.event_dispatch_id')->join('products as p', 'p.id', '=', 'i.product_id')->leftJoin('event_requirements as r', 'r.id', '=', 'i.event_requirement_id')->whereIn('i.id', $ids)->get(['i.*', 'd.event_id', 'd.departure_id', 'd.warehouse_location_id', 'd.destination_location_id', 'p.name', 'p.sku', 'p.unit', 'p.requires_document_review', 'p.purchase_cost', 'r.snapshot as requirement_snapshot'])->keyBy('id');
        $holds = DB::table('event_custody_transfer_items as i')->join('event_custody_transfers as t', 't.id', '=', 'i.transfer_id')->where('t.sender_id', $owner)->where('t.status', 'pending')->where('t.expires_at', '>', now())->selectRaw('i.dispatch_item_id, SUM(i.quantity) as held')->groupBy('i.dispatch_item_id')->pluck('held', 'dispatch_item_id');
        $rows = [];
        foreach ($totals as $key => $amount) {
            if ($amount <= 0) {
                continue;
            }
            [$id, $stage] = explode(':', $key);
            $source = $sources->get((int) $id);
            if (! $source) {
                continue;
            }
            if (app(\App\Services\Authorization\AuthorizationService::class)->scoped($actor) && ! (app(InventoryAccess::class)->allowsEvent($actor, 'inventory.return', (int) $source->event_id) || ($owner === $actor->id && app(InventoryAccess::class)->allowsEvent($actor, 'mobile.receive', (int) $source->event_id)))) {
                continue;
            }
            if (! app(\App\Services\Authorization\AuthorizationService::class)->scoped($actor) && app(WarehouseScope::class)->restricted($actor) && ! in_array((int) $source->warehouse_location_id, app(WarehouseScope::class)->ids($actor), true)) {
                continue;
            }
            $held = $stage === 'field' ? MobileContract::milli($holds[$id] ?? 0) : 0;
            $rows[] = ['kit_loan_id' => InventoryData::json($source->requirement_snapshot)['kit_loan_id'] ?? null, 'dispatch_item_id' => (int) $id, 'event_id' => $source->event_id, 'departure_id' => $source->departure_id, 'product_id' => $source->product_id, 'name' => $source->name, 'sku' => $source->sku, 'unit' => $source->unit, 'serial_number' => $source->serial_number, 'is_returnable' => (bool) $source->is_returnable, 'stage' => $stage, 'custodian_id' => $owner, 'quantity' => MobileContract::quantity($amount), 'quantity_held' => MobileContract::quantity($held), 'quantity_available' => MobileContract::quantity(max(0, $amount - $held))];
        }

        usort($rows, fn ($a, $b) => [$a['dispatch_item_id'], $a['stage']] <=> [$b['dispatch_item_id'], $b['stage']]);

        return $rows;
    }

    public function show(User $actor, int $owner): array
    {
        $lines = $this->lines($actor, $owner);
        $lastMovement = DB::table('event_custody_movements')->where(fn ($q) => $q->where('from_user_id', $owner)->orWhere('to_user_id', $owner))->max('id');
        $transfers = DB::table('event_custody_transfers')->where(fn ($q) => $q->where('sender_id', $owner)->orWhere('recipient_id', $owner))->orderBy('id')->get(['id', 'version', 'status', 'expires_at']);
        $lastReport = DB::table('mobile_return_declarations')->where('custodian_id', $owner)->max('id');
        $version = hash('sha256', json_encode([$lines, $lastMovement, $transfers, $lastReport], JSON_THROW_ON_ERROR));

        $reports = DB::table('mobile_return_declarations as r')->join('event_dispatches as d', 'd.id', '=', 'r.dispatch_id')->where('r.custodian_id', $owner)->where('r.custody_report', true)->when(app(\App\Services\Authorization\AuthorizationService::class)->scoped($actor), fn ($q) => $q->where(function ($q) use ($actor, $owner) {
            $access = app(\App\Services\Authorization\EventAccess::class);
            $q->whereIn('r.event_id', $access->ids($actor, 'inventory.return'));
            if ($owner === $actor->id) {
                $q->orWhereIn('r.event_id', $access->ids($actor, 'mobile.receive'));
            }
        }))->whereNull('r.superseded_by')->when(app(WarehouseScope::class)->restricted($actor), fn ($q) => $q->whereIn('d.warehouse_location_id', app(WarehouseScope::class)->ids($actor)))->orderByDesc('r.id')->limit(25)->get(['r.id', 'r.event_id', 'r.dispatch_id', 'r.status', 'r.notes', 'r.recorded_at']);

        $can = fn ($permission) => collect($lines)->contains(fn ($line) => app(InventoryAccess::class)->allowsEvent($actor, $permission, (int) $line['event_id']));

        return ['custodian_id' => $owner, 'version' => $version, 'lines' => $lines, 'return_reports' => $reports, 'server_timestamp' => MobileContract::utc(now()), 'timezone' => config('event_operations.timezone'), 'allowed_actions' => ['collect' => $can('inventory.return') && $can('events.preparation.collect'), 'report_return' => $actor->id === $owner && $can('mobile.return'), 'consumption' => $can('inventory.return'), 'loss' => app(\App\Services\Authorization\AuthorizationService::class)->scoped($actor) ? $can('inventory.loss.record') : app(InventoryAccess::class)->allows($actor, 'inventory.adjust'), 'transfer' => $actor->id === $owner && app(\App\Services\Authorization\EventAccess::class)->any($actor, 'mobile.receive')]];
    }

    public function assertVersion(User $actor, int $owner, string $version): void
    {
        MobileContract::conflict(hash_equals($this->show($actor, $owner)['version'], $version), 'Cambió la custodia o una reserva de transferencia. Consulta el saldo para comparar tu captura.', 'CUSTODY_VERSION_CONFLICT');
    }

    public function available(User $actor, int $owner, int $item, string $stage = 'field'): int
    {
        $line = collect($this->lines($actor, $owner))->first(fn ($r) => $r['dispatch_item_id'] === $item && $r['stage'] === $stage);

        return $line ? MobileContract::milli($line['quantity_available']) : 0;
    }

    public function move(int $itemId, string $kind, ?int $from, ?int $to, string $fromStage, string $toStage, int $amount, string $source, int $sourceId, User $actor, mixed $occurredAt = null, ?int $stock = null, ?string $notes = null): void
    {
        $item = InventoryData::get('event_dispatch_items', $itemId, true);
        $dispatch = InventoryData::get('event_dispatches', $item->event_dispatch_id);
        InventoryData::insert('event_custody_movements', ['departure_id' => $dispatch->departure_id, 'dispatch_item_id' => $itemId, 'product_id' => $item->product_id, 'kind' => $kind, 'from_user_id' => $from, 'to_user_id' => $to, 'from_stage' => $fromStage, 'to_stage' => $toStage, 'quantity' => MobileContract::quantity($amount), 'source_type' => $source, 'source_id' => $sourceId, 'stock_movement_id' => $stock, 'occurred_at' => $occurredAt ?? now(), 'actor_id' => $actor->id, 'notes' => $notes, 'snapshot' => ['event_id' => $dispatch->event_id, 'serial_number' => $item->serial_number]]);
        if ($item->serial_number) {
            $asset = DB::table('inventory_assets')->where('product_id', $item->product_id)->where(fn ($q) => $q->where('serial_number', $item->serial_number)->orWhere('code', $item->serial_number))->lockForUpdate()->first();
            InventoryData::assert($asset && $amount === 1000 && (int) $asset->responsible_id === $from, 'La identidad física no corresponde al custodio o a una unidad completa.');
            InventoryData::update('inventory_assets', $asset->id, ['responsible_id' => $to, 'version' => $asset->version + 1]);
            app(AuditService::class)->record($actor->id, 'asset_custody_'.$kind, 'inventory_asset', $asset->id, ['from_user_id' => $from, 'to_user_id' => $to, 'from_stage' => $fromStage, 'to_stage' => $toStage, 'source_type' => $source, 'source_id' => $sourceId]);
        }
    }
}
