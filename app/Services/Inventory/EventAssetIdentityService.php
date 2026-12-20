<?php

namespace App\Services\Inventory;

use App\Models\User;
use App\Services\AuthorizationScopes\WarehouseScope;
use App\Services\Mobile\MobileContract;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

class EventAssetIdentityService
{
    public function show(User $actor, int $id): array
    {
        abort_unless($actor->status === 'active' && (app(InventoryAccess::class)->allows($actor, 'inventory.view') || app(InventoryAccess::class)->allows($actor, 'equipment.maintenance.manage') || app(InventoryAccess::class)->allows($actor, 'mobile.receive')), 403);
        $asset = InventoryData::get('inventory_assets', $id);
        $this->authorizeIdentity($actor, 'asset', $asset);
        $product = InventoryData::get('products', $asset->product_id);
        $history = DB::table('inventory_audits')->where('entity_type', 'inventory_asset')->where('entity_id', $id)->orderByDesc('id')->paginate(25, ['id', 'action', 'actor_id', 'new_values', 'created_at']);

        return ['asset' => MobileContract::dates((array) $asset), 'photo_path' => $asset->photo_media_id ? 'event-assets/'.$id.'/photo' : null, 'name' => $product->name, 'unit' => $product->unit, 'location' => $asset->location_id ? DB::table('inventory_locations')->where('id', $asset->location_id)->value('name') : null, 'location_note' => 'Última ubicación registrada; no es geolocalización en vivo.', 'tags' => DB::table('inventory_identity_tags')->where('asset_id', $id)->orderBy('id')->get(['id', 'kind', 'public_token', 'revoked_at'])->map(fn ($t) => MobileContract::dates((array) $t) + ['qr' => $t->revoked_at ? null : app(\App\Services\Products\ProductLabelCode::class)->geometry($t->public_token, 'qr')]), 'history' => MobileContract::page($history, fn ($a) => MobileContract::dates(array_merge((array) $a, ['new_values' => InventoryData::json($a->new_values)]))), 'allowed_actions' => ['photo' => app(InventoryAccess::class)->allows($actor, 'inventory.adjust') || app(InventoryAccess::class)->allows($actor, 'equipment.maintenance.manage'), 'tag' => app(InventoryAccess::class)->operation($actor, 'inventory.identities.manage', 'inventory.adjust', $asset->location_id ? (int) $asset->location_id : null), 'maintenance' => ! $asset->responsible_id && ! $asset->handoff_item_hold_id && app(InventoryAccess::class)->allows($actor, 'equipment.maintenance.manage')]];
    }

    public function maintenance(User $actor, int $id, array $data): array
    {
        app(InventoryAccess::class)->authorize($actor, 'equipment.maintenance.manage');
        $this->show($actor, $id);
        app(WarehouseScope::class)->assert($actor, $data['location_id']);

        return app(IdempotencyService::class)->run($actor->id, $data['request_id'], 'event-asset:'.$id.':maintenance', $data, function () use ($actor, $id, $data) {
            $asset = InventoryData::get('inventory_assets', $id, true);
            $this->authorizeIdentity($actor, 'asset', $asset);
            MobileContract::conflict((int) $asset->version === (int) $data['expected_version'], 'Cambió el activo. Revisa su ubicación y estado.', 'IDENTITY_VERSION_CONFLICT');
            InventoryData::assert(! $asset->responsible_id && ! $asset->handoff_item_hold_id && $asset->location_id, 'Primero recoge e ingresa el activo o resuelve su entrega pendiente.');
            $origin = InventoryData::get('inventory_locations', $asset->location_id);
            $destination = InventoryData::get('inventory_locations', $data['location_id']);
            InventoryData::assert($destination->active, 'Ubicación inactiva.');
            $good = $data['condition'] === 'good';
            if ($good) {
                app(InventoryLocationService::class)->assertStorage($destination);
                InventoryData::assert(in_array($origin->type, ['quarantine', 'damaged'], true), 'El alta útil requiere revisar un activo apartado en cuarentena o daños.');
            } else {
                InventoryData::assert(in_array($destination->type, ['quarantine', 'damaged'], true), 'Aparta el activo en cuarentena o daños; no puede quedar disponible para salidas.');
                InventoryData::assert(in_array($origin->type, ['warehouse', 'stand', 'quarantine', 'damaged'], true), 'El activo requiere primero un ingreso físico.');
            }
            $movement = null;
            if ((int) $origin->id !== (int) $destination->id) {
                $movement = app(InventoryMovementService::class)->record($asset->product_id, 1, $origin->id, $destination->id, $good ? 'transfer' : 'damage', $actor->id, $data['notes'], 'asset_maintenance', $id, assetId: $id);
            }
            InventoryData::update('inventory_assets', $id, ['location_id' => $destination->id, 'condition' => $data['condition'], 'maintenance_notes' => $data['notes'], 'version' => $asset->version + 1]);
            app(AuditService::class)->record($actor->id, 'asset_maintenance_reviewed', 'inventory_asset', $id, $data + ['movement_id' => $movement], (array) $asset);

            return $this->show($actor, $id);
        }, conflictStatus: 409);
    }

    public function revoke(User $actor, int $id, array $data): array
    {
        $tag = InventoryData::get('inventory_identity_tags', $id);
        $table = $tag->asset_id ? 'inventory_assets' : 'event_kits';
        $identity = $tag->asset_id ?? $tag->kit_id;
        $identityRecord = InventoryData::get($table, $identity);
        app(InventoryAccess::class)->authorizeOperation($actor, 'inventory.identities.manage', 'inventory.adjust', $tag->asset_id ? $identityRecord->location_id : $identityRecord->warehouse_location_id);
        $this->authorizeIdentity($actor, $tag->asset_id ? 'asset' : 'kit', InventoryData::get($table, $identity));

        return app(IdempotencyService::class)->run($actor->id, $data['request_id'], 'event-identity:'.$id.':revoke', $data, function () use ($actor, $id, $data, $table, $identity) {
            $row = InventoryData::get($table, $identity, true);
            $this->authorizeIdentity($actor, $table === 'inventory_assets' ? 'asset' : 'kit', $row);
            MobileContract::conflict((int) $row->version === (int) $data['expected_version'], 'Cambió la identidad. Actualiza sus etiquetas.', 'IDENTITY_VERSION_CONFLICT');
            $tag = InventoryData::get('inventory_identity_tags', $id, true);
            InventoryData::assert(! $tag->revoked_at, 'La etiqueta ya fue revocada.');
            InventoryData::update('inventory_identity_tags', $id, ['revoked_at' => now(), 'revoked_by' => $actor->id, 'revocation_reason' => $data['notes']]);
            InventoryData::update($table, $identity, ['version' => $row->version + 1]);
            app(AuditService::class)->record($actor->id, 'identity_tag_revoked', $tag->asset_id ? 'inventory_asset' : 'event_kit', $identity, ['tag_id' => $id, 'notes' => $data['notes']]);

            return ['tag_id' => $id, 'revoked' => true, 'version' => $row->version + 1];
        }, conflictStatus: 409);
    }

    public function individualize(User $actor, array $data): array
    {
        app(InventoryAccess::class)->authorizeOperation($actor, 'inventory.quantities.change', 'inventory.adjust', (int) $data['location_id']);
        app(WarehouseScope::class)->assert($actor, $data['location_id']);

        return app(IdempotencyService::class)->run($actor->id, $data['request_id'], 'event-assets:individualize', $data, function () use ($actor, $data) {
            $product = InventoryData::get('products', $data['product_id'], true);
            InventoryData::assert($product->is_returnable && $product->tracks_inventory && ! $product->requires_document_review && ! $product->tracks_individual_assets, 'La individualización progresiva requiere equipo reutilizable no regulado con control por cantidad.');
            $location = InventoryData::get('inventory_locations', $data['location_id']);
            app(InventoryLocationService::class)->assertStorage($location);
            $balance = DB::table('inventory_balances')->where('product_id', $product->id)->where('location_id', $location->id)->lockForUpdate()->value('quantity') ?? 0;
            MobileContract::conflict(MobileContract::milli($balance) === MobileContract::milli($data['expected_quantity']), 'Las existencias cambiaron. Revisa antes de reclasificar.', 'ASSET_STOCK_CONFLICT');
            $identified = DB::table('inventory_assets')->where('product_id', $product->id)->where('location_id', $location->id)->count();
            $available = app(InventoryAvailabilityService::class)->stock(\App\Models\Product::findOrFail($product->id), $location->id, demandProjection: [])['available_stock'];
            InventoryData::assert(count($data['units']) * 1000 <= min(MobileContract::milli($balance) - $identified * 1000, MobileContract::milli($available) - $identified * 1000), 'No hay cantidades genéricas libres suficientes. Concilia primero reservas y unidades identificadas.');
            $assets = [];
            foreach ($data['units'] as $unit) {
                $code = $unit['code'] ?? 'ACT-'.Str::upper(Str::random(12));
                $identities = array_filter([$code, $unit['serial_number'] ?? null]);
                InventoryData::assert(! DB::table('inventory_assets')->whereIn('code', $identities)->orWhereIn('serial_number', $identities)->exists() && ! DB::table('event_kits')->whereIn('folio', $identities)->exists() && ! DB::table('inventory_identity_tags')->whereIn('public_token', $identities)->exists(), 'El código o serie ya identifica otra unidad o etiqueta.');
                $assets[] = InventoryData::insert('inventory_assets', ['product_id' => $product->id, 'code' => $code, 'serial_number' => $unit['serial_number'] ?? null, 'location_id' => $location->id, 'condition' => 'good']);
            }
            InventoryData::update('products', $product->id, ['hybrid_asset_tracking' => true]);
            app(AuditService::class)->record($actor->id, 'stock_individualized', 'product', $product->id, ['asset_ids' => $assets, 'location_id' => $location->id, 'physical_quantity' => $balance, 'generic_quantity' => MobileContract::quantity(MobileContract::milli($balance) - ($identified + count($assets)) * 1000), 'reason' => $data['notes']]);

            return ['product_id' => $product->id, 'physical_quantity' => MobileContract::quantity(MobileContract::milli($balance)), 'generic_quantity' => MobileContract::quantity(MobileContract::milli($balance) - ($identified + count($assets)) * 1000), 'identified_quantity' => $identified + count($assets), 'asset_ids' => $assets];
        }, conflictStatus: 409);
    }

    public function tag(User $actor, array $data): array
    {
        $table = isset($data['asset_id']) ? 'inventory_assets' : 'event_kits';
        $id = $data['asset_id'] ?? $data['kit_id'];
        $record = InventoryData::get($table, $id);
        $location = $table === 'inventory_assets' ? $record->location_id : $record->warehouse_location_id;
        app(InventoryAccess::class)->authorizeOperation($actor, 'inventory.identities.manage', 'inventory.adjust', $location ? (int) $location : null);
        if ($location) {
            app(WarehouseScope::class)->assert($actor, (int) $location);
        }

        return app(IdempotencyService::class)->run($actor->id, $data['request_id'], 'event-identity:tag', $data, function () use ($actor, $data, $table, $id) {
            $row = InventoryData::get($table, $id, true);
            $location = $table === 'inventory_assets' ? $row->location_id : $row->warehouse_location_id;
            if ($location) {
                app(WarehouseScope::class)->assert($actor, (int) $location);
            }
            MobileContract::conflict((int) $row->version === (int) $data['expected_version'], 'Cambió la identidad. Actualiza sus etiquetas.', 'IDENTITY_VERSION_CONFLICT');
            $token = (string) Str::uuid();
            $value = $data['kind'] === 'nfc' ? $data['value'] : $token;
            InventoryData::assert(! DB::table('inventory_assets')->where('code', $value)->orWhere('serial_number', $value)->exists() && ! DB::table('event_kits')->where('folio', $value)->exists(), 'La etiqueta necesita un identificador opaco distinto del código visible.');
            InventoryData::assert(! DB::table('inventory_identity_tags')->where('value_hash', hash('sha256', $value))->orWhere('public_token', $value)->exists(), 'La etiqueta ya fue vinculada; incluso revocada no se reutiliza.');
            if (! empty($data['replace_tag_id'])) {
                $old = InventoryData::get('inventory_identity_tags', $data['replace_tag_id'], true);
                InventoryData::assert(($table === 'inventory_assets' ? (int) $old->asset_id : (int) $old->kit_id) === $id && ! $old->revoked_at && filled($data['notes'] ?? null), 'Reemplaza una etiqueta vigente de esta misma identidad y explica el motivo.');
                InventoryData::update('inventory_identity_tags', $old->id, ['revoked_at' => now(), 'revoked_by' => $actor->id, 'revocation_reason' => $data['notes']]);
            }
            $tag = InventoryData::insert('inventory_identity_tags', ['asset_id' => $data['asset_id'] ?? null, 'kit_id' => $data['kit_id'] ?? null, 'kind' => $data['kind'], 'value_hash' => hash('sha256', $value), 'public_token' => $token, 'created_by' => $actor->id]);
            InventoryData::update($table, $id, ['version' => $row->version + 1]);
            app(AuditService::class)->record($actor->id, 'identity_tag_bound', $table === 'inventory_assets' ? 'inventory_asset' : 'event_kit', $id, ['tag_id' => $tag, 'kind' => $data['kind'], 'replaced_tag_id' => $data['replace_tag_id'] ?? null, 'notes' => $data['notes'] ?? null]);

            return ['tag_id' => $tag, 'asset_id' => $data['asset_id'] ?? null, 'kit_id' => $data['kit_id'] ?? null, 'value' => $value, 'public_token' => $token, 'qr' => app(\App\Services\Products\ProductLabelCode::class)->geometry($token, 'qr'), 'version' => $row->version + 1];
        }, conflictStatus: 409);
    }

    public function resolve(User $actor, string $value): array
    {
        abort_unless($actor->status === 'active' && (app(InventoryAccess::class)->allows($actor, 'mobile.receive') || app(InventoryAccess::class)->allows($actor, 'equipment.maintenance.manage') || app(InventoryAccess::class)->allows($actor, 'inventory.view')), 403);
        $tag = DB::table('inventory_identity_tags')->where('value_hash', hash('sha256', $value))->orWhere('public_token', $value)->first();
        if ($tag) {
            $type = $tag->asset_id ? 'asset' : 'kit';
            $row = InventoryData::get($type === 'asset' ? 'inventory_assets' : 'event_kits', $tag->asset_id ?? $tag->kit_id);
        } else {
            $matches = DB::table('inventory_assets')->where('code', $value)->orWhere('serial_number', $value)->get();
            MobileContract::conflict($matches->count() <= 1, 'El código es ambiguo. Usa la etiqueta vigente y solicita revisión del catálogo.', 'IDENTITY_AMBIGUOUS');
            $row = $matches->first();
            $type = 'asset';
            if (! $row) {
                $row = DB::table('event_kits')->where('folio', $value)->first();
                $type = 'kit';
            }
            abort_unless($row, 404, 'Etiqueta desconocida. Revisa el código o solicita su vinculación.');
        }

        $this->authorizeIdentity($actor, $type, $row);
        abort_if($tag?->revoked_at, 410, 'Esta etiqueta fue revocada. Solicita la vigente o usa el código visible.');

        // Identification is deliberately minimal: reading does not reveal another person's history.
        return ['identity_type' => $type, 'identity_id' => $row->id, 'code' => $type === 'asset' ? $row->code : $row->folio, 'version' => $row->version, 'product_id' => $row->product_id ?? null, 'resource_path' => ($type === 'asset' ? 'event-assets/' : 'event-kits/').$row->id, 'message' => 'Identidad encontrada. Ningún movimiento fue confirmado.'];
    }

    private function authorizeIdentity(User $actor, string $type, object $row): void
    {
        if (app(InventoryAccess::class)->allows($actor, 'inventory.view') || app(InventoryAccess::class)->allows($actor, 'equipment.maintenance.manage')) {
            $location = $type === 'kit' ? $row->warehouse_location_id : $row->location_id;
            if ($type === 'asset' && $row->responsible_id) {
                $location = DB::table('event_dispatch_items as i')->join('event_dispatches as d', 'd.id', '=', 'i.event_dispatch_id')->where('i.product_id', $row->product_id)->whereIn('i.serial_number', array_filter([$row->code, $row->serial_number]))->orderByDesc('d.id')->value('d.warehouse_location_id');
            }
            abort_unless($location || ! app(WarehouseScope::class)->restricted($actor), 404);
            if ($location) {
                app(WarehouseScope::class)->assert($actor, (int) $location);
            }

            return;
        }
        if ($type === 'kit') {
            abort_unless($row->active_loan_id && (app(EventKitService::class)->heldBy($actor, $row->active_loan_id) || DB::table('event_kit_loans as l')->join('event_departures as d', 'd.id', '=', 'l.departure_id')->where('l.id', $row->active_loan_id)->where('d.technician_id', $actor->id)->whereNotIn('d.status', ['closed', 'cancelled'])->exists()), 404);

            return;
        }
        if ((int) $row->responsible_id === $actor->id) {
            return;
        }
        $pending = DB::table('event_departure_handoff_items as i')->join('event_departure_handoffs as h', 'h.id', '=', 'i.handoff_id')->join('event_departures as d', 'd.id', '=', 'h.departure_id')->where('d.technician_id', $actor->id)->whereNotIn('h.status', ['released', 'cancelled'])->pluck('i.snapshot');
        abort_unless($pending->contains(fn ($snapshot) => collect(InventoryData::json($snapshot)['assets'] ?? [])->contains(fn ($asset) => (int) $asset['id'] === (int) $row->id)), 404);
    }
}
