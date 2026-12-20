<?php

namespace App\Services\Inventory;

use App\Models\User;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class InventoryTransferService
{
    public function visible(User $actor)
    {
        app(InventoryAccess::class)->authorize($actor, 'inventory.view');
        $q = DB::table('inventory_transfers');
        $scope = app(\App\Services\AuthorizationScopes\WarehouseScope::class);
        if ($scope->restricted($actor)) {
            $q->where(fn ($q) => $q->whereIn('from_location_id', $scope->ids($actor))->orWhereIn('to_location_id', $scope->ids($actor)));
        }

        return $q;
    }

    public function show(int $id, User $actor): array
    {
        $row = $this->visible($actor)->where('id', $id)->first();
        abort_unless($row, 404);

        return ['transfer' => $row, 'items' => DB::table('inventory_transfer_items as i')->join('products as p', 'p.id', '=', 'i.product_id')->where('transfer_id', $id)->get(['i.*', 'p.name', 'p.unit'])];
    }

    public function create(User $actor, array $input, ?int $reviewedCapture = null): array
    {

        $data = Validator::make($input, ['request_id' => ['required', 'uuid'], 'from_location_id' => ['required', 'integer', 'exists:inventory_locations,id'], 'to_location_id' => ['required', 'integer', 'different:from_location_id', 'exists:inventory_locations,id'], 'notes' => ['required', 'string', 'min:5', 'max:2000'], 'items' => ['required', 'array', 'min:1', 'max:100'], 'items.*' => ['array:product_id,quantity,asset_ids'], 'items.*.product_id' => ['required', 'integer', 'distinct', 'exists:products,id'], 'items.*.quantity' => ['required', 'numeric', 'gt:0', 'max:999999999', 'decimal:0,3'], 'items.*.asset_ids' => ['sometimes', 'array'], 'items.*.asset_ids.*' => ['required', 'integer', 'distinct', 'exists:inventory_assets,id']])->validate();
        foreach ($data['items'] as &$line) {
            $line['asset_ids'] = array_map('intval', $line['asset_ids'] ?? []);
            sort($line['asset_ids']);
        }unset($line);
        app(InventoryAccess::class)->authorizeOperation($actor, 'inventory.transfers.manage', 'inventory.dispatch', (int) $data['from_location_id']);
        $data['from_location_id'] = (int) $data['from_location_id'];
        $data['to_location_id'] = (int) $data['to_location_id'];

        return app(InventoryTransaction::class)->run(function () use ($actor, $data, $reviewedCapture) {
            app(\App\Services\AuthorizationScopes\WarehouseScope::class)->assert($actor, (int) $data['from_location_id']);
            foreach (['from_location_id', 'to_location_id'] as $field) {
                app(InventoryLocationService::class)->assertStorage(InventoryData::get('inventory_locations', $data[$field]));
            }
            $old = DB::table('inventory_transfers')->where('created_by', $actor->id)->where('request_id', $data['request_id'])->first();
            if ($old) {
                $items = DB::table('inventory_transfer_items')->where('transfer_id', $old->id)->orderBy('product_id')->get();
                $canonical = fn ($rows) => collect($rows)->sortBy('product_id')->map(function ($item) {
                    $i = (array) $item;
                    $assets = is_array($i['asset_ids'] ?? null) ? $i['asset_ids'] : InventoryData::json($i['asset_ids'] ?? null);
                    sort($assets);

                    return [(int) $i['product_id'], (int) round((float) $i['quantity'] * 1000), $assets];
                })->values()->all();
                InventoryData::assert($old->from_location_id === $data['from_location_id'] && $old->to_location_id === $data['to_location_id'] && $old->notes === $data['notes'] && $canonical($items) === $canonical($data['items']), 'La solicitud ya contiene otro traslado.', 'IDEMPOTENCY_KEY_CONFLICT');

                return $this->show($old->id, $actor);
            }
            $id = InventoryData::insert('inventory_transfers', collect($data)->except('items')->all() + ['created_by' => $actor->id]);
            $usedAssets = [];
            foreach ($data['items'] as $item) {
                $p = InventoryData::get('products', $item['product_id']);
                InventoryData::assert($p->active && $p->tracks_inventory, 'El artículo está inactivo o no controla existencias.');
                if ($p->requires_document_review) {
                    app(InventoryAccess::class)->authorize($actor, 'inventory.capture.regulated');
                    $draft = $reviewedCapture ? InventoryData::get('inventory_capture_drafts', $reviewedCapture) : null;
                    $proposal = $draft ? InventoryData::json($draft->proposal) : [];
                    InventoryData::assert($draft && ($proposal['document_reviewed'] ?? false) && filled($proposal['reference'] ?? null) && DB::table('inventory_capture_evidence')->where('draft_id', $reviewedCapture)->where(fn ($q) => $q->where('mime', 'like', 'image/%')->orWhere('mime', 'application/pdf'))->exists(), 'Este traslado requiere captura con revisión y evidencia documental.');
                }
                $assets = $item['asset_ids'];
                InventoryData::assert(! array_intersect($usedAssets, $assets), 'No repitas activos entre líneas.');
                $usedAssets = array_merge($usedAssets, $assets);
                InventoryData::assert(($p->tracks_individual_assets || ($p->hybrid_asset_tracking && $assets)) ? count($assets) == (float) $item['quantity'] : count($assets) === 0, 'Identifica una unidad registrada por cada activo del traslado. Utiliza la captura identificada.');
                foreach ($assets as $assetId) {
                    $asset = InventoryData::get('inventory_assets', $assetId, true);
                    InventoryData::assert($asset->product_id === $p->id && $asset->location_id === $data['from_location_id'] && $asset->responsible_id === null && $asset->condition === 'good' && ! $asset->handoff_item_hold_id, 'El activo no está disponible en el almacén de origen.');
                }

                InventoryData::insert('inventory_transfer_items', ['transfer_id' => $id] + $item);
            }
            app(AuditService::class)->record($actor->id, 'inventory_transfer_created', 'inventory_transfer', $id, $data);

            return $this->show($id, $actor);
        });
    }

    public function transition(int $id, User $actor, string $action): array
    {
        $permission = $action === 'receive' ? 'inventory.return' : 'inventory.dispatch';
        $transfer = InventoryData::get('inventory_transfers', $id);
        app(InventoryAccess::class)->authorizeOperation($actor, 'inventory.transfers.manage', $permission, (int) ($action === 'receive' ? $transfer->to_location_id : $transfer->from_location_id));

        return app(InventoryTransaction::class)->run(function () use ($id, $actor, $action) {
            $this->show($id, $actor);
            $row = InventoryData::get('inventory_transfers', $id, true);
            $target = $action === 'receive' ? $row->to_location_id : $row->from_location_id;
            app(\App\Services\AuthorizationScopes\WarehouseScope::class)->assert($actor, $target);
            InventoryData::assert(in_array($action, ['send', 'receive', 'cancel'], true), 'Acción de traslado inválida.');
            $final = ['send' => 'in_transit', 'receive' => 'received', 'cancel' => 'cancelled'][$action];
            if ($row->status === $final || ($action === 'send' && $row->status === 'received')) {
                return $this->show($id, $actor);
            }
            InventoryData::assert($row->status === ($action === 'receive' ? 'in_transit' : 'draft'), 'El traslado cambió. Un envío real requiere recepción; no se cancela para inventar una devolución.');
            if ($action === 'cancel') {
                InventoryData::update('inventory_transfers', $id, ['status' => 'cancelled']);

                return $this->show($id, $actor);
            }
            $transit = $row->transit_location_id;
            if ($action === 'send') {
                $transit = InventoryData::insert('inventory_locations', ['name' => 'Tránsito del traslado #'.$id, 'code' => 'TRANSFER-'.$id, 'type' => 'transit']);
                InventoryData::update('inventory_transfers', $id, ['transit_location_id' => $transit]);
            }
            foreach (DB::table('inventory_transfer_items')->where('transfer_id', $id)->orderBy('product_id')->get() as $item) {
                foreach (InventoryData::json($item->asset_ids) as $assetId) {
                    $asset = InventoryData::get('inventory_assets', $assetId, true);
                    $origin = $action === 'send' ? $row->from_location_id : $transit;
                    InventoryData::assert($asset->location_id === $origin && $asset->responsible_id === null && ! $asset->handoff_item_hold_id && $asset->condition === 'good', 'El activo cambió de ubicación o custodia.');
                    InventoryData::update('inventory_assets', $assetId, ['location_id' => $action === 'send' ? $transit : $row->to_location_id, 'version' => $asset->version + 1]);
                }
                $movement = app(InventoryMovementService::class)->record($item->product_id, (float) $item->quantity, $action === 'send' ? $row->from_location_id : $transit, $action === 'send' ? $transit : $row->to_location_id, 'transfer', $actor->id, $row->notes, 'inventory_transfer_'.($action === 'send' ? 'send' : 'receive'), $id, 'Traslado #'.$id);
                InventoryData::update('inventory_transfer_items', $item->id, [$action === 'send' ? 'sent_movement_id' : 'received_movement_id' => $movement]);
            }
            InventoryData::update('inventory_transfers', $id, ['status' => $final, $action === 'send' ? 'sent_by' : 'received_by' => $actor->id, $action === 'send' ? 'sent_at' : 'received_at' => now()]);
            app(AuditService::class)->record($actor->id, 'inventory_transfer_'.$action, 'inventory_transfer', $id, ['status' => $final]);

            return $this->show($id, $actor);
        });
    }
}
