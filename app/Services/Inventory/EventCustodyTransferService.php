<?php

namespace App\Services\Inventory;

use App\Models\User;
use App\Services\AuthorizationScopes\WarehouseScope;
use App\Services\Mobile\MobileContract;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class EventCustodyTransferService
{
    public function show(User $actor, int $id): array
    {
        $transfer = InventoryData::get('event_custody_transfers', $id);
        $can = fn ($permission) => app(\App\Services\Authorization\EventAccess::class)->group($actor, $permission, 'transfer', $id);
        abort_unless($can('inventory.return') || (in_array($actor->id, [(int) $transfer->sender_id, (int) $transfer->recipient_id], true) && $can('mobile.receive')), 403);
        abort_unless($actor->status === 'active', 403);
        if (! in_array($actor->id, [(int) $transfer->sender_id, (int) $transfer->recipient_id], true)) {
            abort_unless($can('inventory.return'), 403);
        }
        $items = DB::table('event_custody_transfer_items as t')->join('event_dispatch_items as i', 'i.id', '=', 't.dispatch_item_id')->join('event_dispatches as d', 'd.id', '=', 'i.event_dispatch_id')->where('t.transfer_id', $id)->get(['t.*', 'd.warehouse_location_id']);
        foreach ($items as $item) {
            app(WarehouseScope::class)->assert($actor, (int) $item->warehouse_location_id);
        }
        $open = $transfer->status === 'pending' && $transfer->expires_at > now()->toDateTimeString();

        return ['transfer' => MobileContract::dates(array_replace((array) $transfer, ['requires_approval' => (bool) $transfer->requires_approval, 'kit_snapshot' => InventoryData::json($transfer->kit_snapshot)])), 'items' => $items->map(fn ($i) => MobileContract::dates(array_merge((array) $i, ['snapshot' => InventoryData::json($i->snapshot)])))->all(), 'allowed_actions' => ['accept' => $open && $actor->id === (int) $transfer->recipient_id && (! $transfer->requires_approval || $transfer->approved_by), 'reject' => $open && $actor->id === (int) $transfer->recipient_id, 'cancel' => $open && $actor->id === (int) $transfer->sender_id, 'approve' => $open && $transfer->requires_approval && ! $transfer->approved_by && app(InventoryAccess::class)->allows($actor, 'inventory.adjust')]];
    }

    public function page(User $actor, array $filters): array
    {
        $warehouse = app(\App\Services\Authorization\EventAccess::class)->any($actor, 'inventory.return');
        abort_unless($warehouse || app(\App\Services\Authorization\EventAccess::class)->any($actor, 'mobile.receive'), 403);
        $q = DB::table('event_custody_transfers')->orderByDesc('id');
        if (! $warehouse || ! empty($filters['mine'])) {
            $q->where(fn ($q) => $q->where('sender_id', $actor->id)->orWhere('recipient_id', $actor->id));
        }
        if (empty($filters['history'])) {
            $q->where('status', 'pending');
        }
        if (app(\App\Services\Authorization\AuthorizationService::class)->scoped($actor)) {
            $access = app(\App\Services\Authorization\EventAccess::class);
            $q->where(function ($q) use ($actor, $access) {
                $q->where(function ($q) use ($actor, $access) {
                    $access->filterGroup($actor, $q, 'transfer', 't.id', 'inventory.return');
                });
                $q->orWhere(function ($q) use ($actor, $access) {
                    $q->where(fn ($q) => $q->where('t.sender_id', $actor->id)->orWhere('t.recipient_id', $actor->id));
                    $access->filterGroup($actor, $q, 'transfer', 't.id', 'mobile.receive');
                });
            });
        } elseif (app(WarehouseScope::class)->restricted($actor)) {
            $q->whereNotExists(fn ($s) => $s->selectRaw('1')->from('event_custody_transfer_items as ti')->join('event_dispatch_items as di', 'di.id', '=', 'ti.dispatch_item_id')->join('event_dispatches as d', 'd.id', '=', 'di.event_dispatch_id')->whereColumn('ti.transfer_id', 'event_custody_transfers.id')->whereNotIn('d.warehouse_location_id', app(WarehouseScope::class)->ids($actor)));
        }

        return MobileContract::page($q->paginate(25), fn ($r) => MobileContract::dates((array) $r));
    }

    private function notify(int $id, User $actor): void
    {
        $row = InventoryData::get('event_custody_transfers', $id);
        $event = DB::table('event_custody_transfer_items as i')->join('event_dispatch_items as di', 'di.id', '=', 'i.dispatch_item_id')->join('event_dispatches as d', 'd.id', '=', 'di.event_dispatch_id')->where('i.transfer_id', $id)->value('d.event_id');
        foreach ([$row->sender_id, $row->recipient_id] as $person) {
            $recipient = User::where('status', 'active')->find($person);
            if ($recipient && (int) $person !== $actor->id && $event) {
                app(\App\Services\Mobile\MobileNotificationService::class)->eventOperation($recipient, \Ramsey\Uuid\Uuid::uuid5(\Ramsey\Uuid\Uuid::NAMESPACE_URL, 'transfer:'.$id.':'.$row->version.':'.$person)->toString(), 'Transferencia de equipo '.$row->folio, $event, 'event-custody-transfers/'.$id);
            }
        }
    }

    public function create(User $actor, array $data): array
    {
        $ids = array_column($data['items'], 'dispatch_item_id');
        abort_unless(app(\App\Services\Authorization\EventAccess::class)->items($actor, 'mobile.receive', $ids), 403);
        abort_unless(app(\App\Services\Authorization\EventAccess::class)->items(User::findOrFail($data['recipient_id']), 'mobile.receive', $ids), 403);

        return app(IdempotencyService::class)->run($actor->id, $data['request_id'], 'event-custody-transfer:create', $data, function () use ($actor, $data) {
            app(EventCustodyService::class)->assertVersion($actor, $actor->id, $data['expected_version']);
            $available = collect(app(EventCustodyService::class)->lines($actor, $actor->id))->where('stage', 'field')->keyBy('dispatch_item_id');
            $kitSnapshot = null;
            if (! empty($data['kit_loan_id'])) {
                $loan = InventoryData::get('event_kit_loans', $data['kit_loan_id'], true);
                $kit = InventoryData::get('event_kits', $loan->kit_id, true);
                InventoryData::assert((int) $kit->active_loan_id === (int) $loan->id && $loan->status !== 'closed' && $kit->condition === 'good', 'El kit requiere revisión o ya no tiene este préstamo activo.');
                $components = $available->where('kit_loan_id', $loan->id);
                $requested = collect($data['items'])->keyBy('dispatch_item_id');
                InventoryData::assert($components->isNotEmpty() && $components->count() === $requested->count(), 'Incluye todas las partidas del kit completo y ninguna de otra procedencia.');
                $totals = [];
                foreach ($components as $line) {
                    InventoryData::assert($requested->has($line['dispatch_item_id']) && MobileContract::milli($line['quantity_held']) === 0 && MobileContract::milli($requested[$line['dispatch_item_id']]['quantity']) === MobileContract::milli($line['quantity']), 'El kit completo requiere todas sus unidades libres bajo tu custodia.');
                    $totals[$line['product_id']] = ($totals[$line['product_id']] ?? 0) + MobileContract::milli($line['quantity']);
                }
                $kitSnapshot = InventoryData::json($loan->snapshot);
                foreach ($kitSnapshot['existing'] as $component) {
                    InventoryData::assert(($totals[$component['product_id']] ?? 0) === MobileContract::milli($component['quantity']), 'El kit tiene componentes recogidos, transferidos o pendientes. Solicita revisión antes de transferirlo completo.');
                }
                $kitSnapshot += ['condition_at_transfer' => $kit->condition, 'kit_loan_id' => $loan->id];
            }
            $recipient = User::findOrFail($data['recipient_id']);
            InventoryData::assert($recipient->id !== $actor->id && $recipient->status === 'active' && app(\App\Services\Authorization\EventAccess::class)->items($recipient, 'mobile.receive', array_column($data['items'], 'dispatch_item_id')), 'Elige otra persona técnica activa con permiso de recepción.');
            $id = InventoryData::insert('event_custody_transfers', ['folio' => 'TRC-'.Str::upper(Str::random(12)), 'sender_id' => $actor->id, 'recipient_id' => $recipient->id, 'kit_loan_id' => $data['kit_loan_id'] ?? null, 'kit_snapshot' => $kitSnapshot, 'expires_at' => now()->addHours(app(EventOperationSettings::class)->values()['transfer_expiry_hours']), 'notes' => $data['notes']]);
            $approval = false;
            $threshold = app(EventOperationSettings::class)->values()['high_value_threshold_cents'];
            foreach ($data['items'] as $entry) {
                $item = InventoryData::get('event_dispatch_items', $entry['dispatch_item_id'], true);
                $product = InventoryData::get('products', $item->product_id);
                $amount = MobileContract::milli($entry['quantity']);
                app(\App\Services\Mobile\MobileDispatchService::class)->validateQuantity(InventoryData::get('products', InventoryData::get('event_dispatch_items', $item->dispatch_item_id ?? $item->id)->product_id), $amount);
                InventoryData::assert($item->is_returnable && ! $product->requires_document_review, 'Solo se transfiere equipo reutilizable no regulado. Los productos regulados requieren almacén.');
                InventoryData::assert($amount > 0 && $amount <= MobileContract::milli($available[$item->id]['quantity_available'] ?? 0), 'La propuesta excede la custodia libre.', 'CUSTODY_INSUFFICIENT');
                if ($item->serial_number) {
                    $asset = DB::table('inventory_assets')->where('product_id', $item->product_id)->where(fn ($q) => $q->where('serial_number', $item->serial_number)->orWhere('code', $item->serial_number))->first();
                    InventoryData::assert($amount === 1000 && $asset && $asset->condition === 'good' && (int) $asset->responsible_id === $actor->id, 'El equipo identificado requiere una unidad íntegra y en buen estado.');
                }
                $approval = $approval || \App\Services\Commercial\Fixed::parse((string) ($product->purchase_cost ?? 0)) >= $threshold;
                InventoryData::insert('event_custody_transfer_items', ['transfer_id' => $id, 'dispatch_item_id' => $item->id, 'quantity' => MobileContract::quantity($amount), 'snapshot' => ['product_id' => $item->product_id, 'name' => $product->name, 'serial_number' => $item->serial_number]]);
            }
            InventoryData::update('event_custody_transfers', $id, ['requires_approval' => $approval]);
            $this->notify($id, $actor);
            app(AuditService::class)->record($actor->id, 'custody_transfer_proposed', 'event_custody_transfer', $id, $data);

            return $this->show($actor, $id);
        }, conflictStatus: 409);
    }

    public function mutate(User $actor, int $id, string $action, array $data): array
    {
        $this->show($actor, $id);
        $row = InventoryData::get('event_custody_transfers', $id);
        if ($action === 'approve') {
            abort_unless(app(\App\Services\Authorization\EventAccess::class)->group($actor, 'inventory.adjust', 'transfer', $id), 403);
        } else {
            abort_unless($actor->id === (int) ($action === 'cancel' ? $row->sender_id : $row->recipient_id), 403);
            abort_unless(app(\App\Services\Authorization\EventAccess::class)->group($actor, 'mobile.receive', 'transfer', $id), 403);
        }

        return app(IdempotencyService::class)->run($actor->id, $data['request_id'], 'event-custody-transfer:'.$id.':'.$action, $data, function () use ($actor, $id, $action, $data) {
            $row = InventoryData::get('event_custody_transfers', $id, true);
            MobileContract::conflict((int) $row->version === (int) $data['expected_version'], 'La transferencia cambió. Revisa su estado antes de continuar.', 'TRANSFER_VERSION_CONFLICT');
            InventoryData::assert($row->status === 'pending' && $row->expires_at > now()->toDateTimeString(), 'La transferencia venció o ya fue resuelta.', 'TRANSFER_NOT_PENDING');
            $values = ['version' => $row->version + 1];
            if ($action === 'approve') {
                InventoryData::assert($row->requires_approval && ! $row->approved_by, 'Esta propuesta no necesita otra autorización.');
                $values += ['approved_by' => $actor->id, 'approved_at' => now()];
            } elseif ($action === 'accept') {
                InventoryData::assert(! $row->requires_approval || $row->approved_by, 'Falta autorización administrativa para equipo de alto valor.');
                $items = DB::table('event_custody_transfer_items')->where('transfer_id', $id)->lockForUpdate()->get()->keyBy('id');
                InventoryData::assert(count($data['items']) === $items->count(), 'Declara lo aceptado en cada partida; el remanente permanece con quien envía.');
                $accepted = 0;
                foreach ($data['items'] as $entry) {
                    $item = $items->get($entry['item_id']);
                    abort_unless($item, 404);
                    $amount = MobileContract::milli($entry['quantity']);
                    app(\App\Services\Mobile\MobileDispatchService::class)->validateQuantity(InventoryData::get('products', InventoryData::get('event_dispatch_items', $item->dispatch_item_id ?? $item->id)->product_id), $amount);
                    InventoryData::assert(! $row->kit_loan_id || $amount === MobileContract::milli($item->quantity), 'Un kit completo requiere aceptar cada componente. Rechaza la propuesta y solicita revisión si existe alguna diferencia.');
                    InventoryData::assert($amount >= 0 && $amount <= MobileContract::milli($item->quantity), 'La recepción excede lo propuesto.');
                    if ($amount < MobileContract::milli($item->quantity)) {
                        InventoryData::assert(filled($data['notes'] ?? null), 'Explica el remanente que no aceptas.');
                    }
                    if ($amount) {
                        app(EventCustodyService::class)->move($item->dispatch_item_id, 'transfer', $row->sender_id, $row->recipient_id, 'field', 'field', $amount, 'event_custody_transfer', $id, $actor, notes: $data['notes'] ?? null);
                        $accepted += $amount;
                    }
                    InventoryData::update('event_custody_transfer_items', $item->id, ['quantity_accepted' => MobileContract::quantity($amount)]);
                }
                InventoryData::assert($accepted > 0, 'Acepta al menos una unidad o rechaza la propuesta.');
                $values += ['status' => 'accepted', 'resolved_at' => now(), 'resolution_note' => $data['notes'] ?? null];
            } else {
                InventoryData::assert(filled($data['notes'] ?? null), 'Explica el motivo.');
                $values += ['status' => $action === 'reject' ? 'rejected' : 'cancelled', 'resolved_at' => now(), 'resolution_note' => $data['notes']];
            }
            InventoryData::update('event_custody_transfers', $id, $values);
            $this->notify($id, $actor);
            app(AuditService::class)->record($actor->id, 'custody_transfer_'.$action, 'event_custody_transfer', $id, $data, (array) $row);

            return $this->show($actor, $id);
        }, conflictStatus: 409);
    }
}
