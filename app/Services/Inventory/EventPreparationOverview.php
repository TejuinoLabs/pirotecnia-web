<?php

namespace App\Services\Inventory;

use App\Models\Product;
use App\Services\AuthorizationScopes\WarehouseScope;
use Illuminate\Support\Facades\DB;

/** Read-only operational projection; reservations and physical checks remain separate. */
class EventPreparationOverview
{
    public function stockState(array $stock, float $required = 0): array
    {
        [$code, $label] = match (true) {
            $stock['stock_registration'] === 'unknown' => ['unknown', 'Sin registro de existencias'],
            ! $stock['physical_stock_known'] => ['partial', 'Inventario pendiente de verificar'],
            $stock['needs_reconciliation'] => ['reconciliation', 'Inventario pendiente de conciliación'],
            $stock['physical_stock'] <= 0 => ['zero', 'Existencia cero confirmada'],
            $stock['protection']['excluded'] => ['restricted', 'Uso restringido por regla obligatoria'],
            $stock['protected_stock'] > 0 => ['protected', 'Existencias protegidas'],
            $stock['reserved_stock'] > 0 && $stock['available_stock'] < $required => ['reserved', 'Existencias reservadas'],
            $stock['available_stock'] < $required => ['insufficient', 'Existencias insuficientes'],
            default => ['available', 'Disponibilidad verificada'],
        };

        return ['code' => $code, 'label' => $label, 'verified' => $stock['physical_stock_known'] && ! $stock['needs_reconciliation'], 'physical' => $stock['physical_stock_known'] ? $stock['physical_stock'] : null, 'available' => $stock['physical_stock_known'] && ! $stock['needs_reconciliation'] ? $stock['available_stock'] : null, 'reserved' => $stock['reserved_stock'], 'protected' => $stock['protected_stock']];
    }

    public function candidates(object $event, object $requirement, ?int $location, bool $includeProtected = true, ?int $ignoreAllocation = null): array
    {
        $actor = auth()->user();
        if ($actor) {
            $location = app(WarehouseScope::class)->location($actor, $location);
        }
        $rows = app(ProductMatcherService::class)->candidates($event, $requirement, $location, $includeProtected, $ignoreAllocation);
        if ($requirement->requirement_type === 'specific_product' && $requirement->product_id) {
            $rows = array_values(array_filter($rows, fn ($r) => $r['product_id'] === $requirement->product_id || ($requirement->allow_substitution && $r['compatible'])));
            usort($rows, fn ($a, $b) => ($b['product_id'] === $requirement->product_id) <=> ($a['product_id'] === $requirement->product_id));
            if (! collect($rows)->contains('product_id', $requirement->product_id) && ($product = Product::find($requirement->product_id))) {
                $stock = app(InventoryAvailabilityService::class)->stock($product, $location, $event, demandProjection: []);
                array_unshift($rows, ['product_id' => $product->id, 'name' => $product->display_name, 'sku' => $product->sku, 'compatible' => false, 'score' => 0, 'reasons' => ['El producto solicitado está inactivo o no está habilitado para eventos.'], ...$stock]);
            }
        }
        $existing = (float) DB::table('requirement_allocations')->where('event_requirement_id', $requirement->id)->when($ignoreAllocation, fn ($q) => $q->where('id', '!=', $ignoreAllocation))->whereIn('status', ['reserved', 'picked', 'dispatched'])->sum('quantity');
        $remaining = max(0, (float) $requirement->quantity_required - $existing);
        $diagnostics = $actor && app(InventoryAccess::class)->allows($actor, 'platform.admin');
        $override = $actor && app(InventoryAccess::class)->allows($actor, 'inventory.override_protected');

        return array_map(function ($row) use ($remaining, $diagnostics, $override) {
            $state = $this->stockState($row, $remaining);
            $max = min($remaining, $override ? max(0, $row['physical_stock'] - $row['reserved_stock']) : $row['available_stock']);
            $eligible = $row['compatible'] && $state['verified'] && $max > 0 && ! $row['protection']['excluded'];
            $messages = [];
            foreach ($row['reasons'] as $reason) {
                if (is_string($reason) && ! is_array(json_decode($reason, true))) {
                    $messages[] = $reason;
                } elseif (is_array($reason) && isset($reason['message']) && is_string($reason['message'])) {
                    $messages[] = $reason['message'];
                } else {
                    $messages[] = 'Hay una regla administrativa aplicada. Consulta al administrador si necesitas revisar su detalle.';
                }
            }
            $reason = ! $row['compatible'] ? 'No cumple el producto, las características o las reglas obligatorias del requerimiento.' : (! $state['verified'] ? $state['label'].'. Revisa Existencias antes de reservar.' : ($remaining <= 0 ? 'Este requerimiento ya está reservado por completo.' : ($max <= 0 ? $state['label'].'. No hay unidades disponibles para esta reserva.' : ($row['available_stock'] < $max ? 'El uso de unidades protegidas exige permiso y un motivo registrado.' : 'Puedes reservar hasta '.rtrim(rtrim(number_format($max, 3, '.', ''), '0'), '.').' unidades.'))));
            $result = collect($row)->except(['score', 'reasons', 'reference_value', 'effects', 'colors', 'protection'])->all();

            return $result + ['inventory' => $state, 'eligible' => $eligible, 'max_quantity' => $eligible ? $max : 0, 'explanation' => $reason, 'messages' => array_values(array_unique($messages)), 'requires_override' => $row['protected_stock'] > 0, 'diagnostic' => $diagnostics ? ['score' => $row['score'], 'messages' => $messages] : null];
        }, $rows);
    }

    public function build(object $event, array $requirements, ?object $preparation): array
    {
        $requirements = collect($requirements)->reject(fn ($r) => in_array($r['status'], ['cancelled', 'closed']))->sortBy('id')->values();
        $allocations = DB::table('requirement_allocations')->whereIn('event_requirement_id', $requirements->pluck('id'))->whereIn('status', ['reserved', 'picked'])->orderBy('id')->get();
        $locations = DB::table('inventory_locations')->get()->keyBy('id');
        $actor = auth()->user();
        $restricted = $actor && app(WarehouseScope::class)->restricted($actor);
        $visibleLocations = $restricted ? app(WarehouseScope::class)->ids($actor) : $locations->keys()->all();
        $defaultLocation = $event->inventory_location_id ?: $locations->where('type', 'warehouse')->where('active', true)->min('id');
        $products = Product::whereIn('id', $allocations->pluck('product_id')->merge($requirements->pluck('product_id'))->filter()->unique())->get()->keyBy('id');
        app(ProductMatcherService::class)->loadAttributes($products);
        $pickingItems = DB::table('event_picking_items as i')->join('event_pickings as p', 'p.id', '=', 'i.event_picking_id')->where('p.event_id', $event->id)->where('p.status', '!=', 'cancelled')->get(['i.*', 'p.status as picking_status'])->keyBy('requirement_allocation_id');
        $pickings = DB::table('event_pickings')->where('event_id', $event->id)->where('status', '!=', 'cancelled')->get();
        $delivered = DB::table('event_dispatch_items as i')->join('event_dispatches as d', 'd.id', '=', 'i.event_dispatch_id')->where('d.event_id', $event->id)->whereIn('d.status', ['confirmed', 'received', 'closed'])->selectRaw('i.event_requirement_id,SUM(i.quantity) as quantity')->groupBy('i.event_requirement_id')->pluck('quantity', 'event_requirement_id');
        $contexts = [];
        foreach ($allocations->pluck('warehouse_location_id')->push($defaultLocation)->filter()->unique() as $id) {
            // Scoped by explicit event/warehouse permissions at the transport boundary.
            $contexts[$id] = app(InventoryAvailabilityService::class)->context((int) $id, productIds: $products->keys(), applyUserScope: false);
        }
        $adjustments = DB::table('inventory_adjustment_requests')->where('status', 'pending')->where('location_id', $defaultLocation)->whereIn('product_id', $products->keys())->get()->keyBy('product_id');
        $rows = [];
        $issues = [];
        $fractions = 0;
        $confirmed = 0;
        foreach ($requirements as $r) {
            $need = (float) $r['quantity_required'];
            $held = 0;
            $checked = 0;
            $assigned = [];
            $rowIssues = [];
            $name = $products[$r['product_id']]?->display_name ?? $r['snapshot']['product_name'] ?? $r['snapshot']['profile_name'] ?? $r['snapshot']['category_name'] ?? 'Requerimiento #'.$r['id'];
            $inventory = null;
            if ($defaultLocation && in_array($defaultLocation, $visibleLocations, true) && isset($products[$r['product_id']])) {
                $stock = app(InventoryAvailabilityService::class)->stock($products[$r['product_id']], (int) $defaultLocation, $event, demandProjection: [], context: $contexts[$defaultLocation]);
                $inventory = $this->stockState($stock, $need) + ['warehouse_id' => $defaultLocation, 'warehouse' => $locations[$defaultLocation]->name ?? 'Almacén'];
            }
            if ($inventory && isset($products[$r['product_id']]) && ! $products[$r['product_id']]->tracks_inventory) {
                $inventory = array_replace($inventory, ['code' => 'untracked', 'label' => 'Artículo sin control de existencias configurado']);
            }
            if ($inventory && isset($adjustments[$r['product_id']])) {
                $inventory = array_replace($inventory, ['code' => 'adjustment_pending', 'label' => 'Ajuste pendiente de autorización', 'request_id' => $adjustments[$r['product_id']]->id]);
            }
            foreach ($allocations->where('event_requirement_id', $r['id']) as $a) {
                $product = $products[$a->product_id];
                $stock = app(InventoryAvailabilityService::class)->stock($product, (int) $a->warehouse_location_id, $event, demandProjection: [], context: $contexts[$a->warehouse_location_id]);
                $state = $this->stockState($stock, (float) $a->quantity);
                $valid = $state['verified'] && $stock['physical_stock'] >= $stock['reserved_stock'] && $product->active && $product->tracks_inventory && ($locations[$a->warehouse_location_id]->active ?? false);
                $item = $pickingItems[$a->id] ?? null;
                $picked = $valid && $a->status === 'picked' && $item && $item->status === 'confirmed' && (float) $item->quantity_picked >= (float) $a->quantity && $item->picking_status === 'completed';
                $held += $valid ? (float) $a->quantity : 0;
                $checked += $picked ? (float) $a->quantity : 0;
                if (! $valid) {
                    $rowIssues[] = 'La reserva de '.$product->display_name.' en '.($locations[$a->warehouse_location_id]->name ?? 'almacén no disponible').' requiere revisar existencias y vigencia del artículo.';
                }
                $visible = in_array($a->warehouse_location_id, $visibleLocations, true);
                if (! $visible) {
                    $state = ['code' => 'restricted_scope', 'label' => 'Revisión a cargo de otro almacén autorizado', 'verified' => false, 'physical' => null, 'available' => null, 'reserved' => null, 'protected' => null];
                }
                $assigned[] = ['id' => $a->id, 'product_id' => $a->product_id, 'name' => $product->display_name, 'quantity' => (float) $a->quantity, 'warehouse_id' => $a->warehouse_location_id, 'warehouse' => $locations[$a->warehouse_location_id]->name ?? 'Almacén no disponible', 'status' => $a->status, 'inventory' => $state, 'verified' => $valid, 'picking_id' => $visible ? $item?->event_picking_id : null, 'picking_item_id' => $visible ? $item?->id : null, 'picking_status' => $visible ? $item?->picking_status : null, 'item_confirmed' => $item?->status === 'confirmed', 'replaceable' => $visible && $a->status === 'reserved' && ! $item];
            }
            $sent = (float) ($delivered[$r['id']] ?? 0);
            $covered = min($need, $held + $sent);
            $verified = min($need, $checked + $sent);
            $missing = round(max(0, $need - $covered), 3);
            $outstanding = round(max(0, $need - $verified), 3);
            if ($missing > 0) {
                $rowIssues[] = $inventory && in_array($inventory['code'], ['unknown', 'partial', 'reconciliation']) ? $inventory['label'].'. Revisa este producto en Existencias antes de reservar.' : 'Falta reservar '.rtrim(rtrim(number_format($missing, 3, '.', ''), '0'), '.').' de este requerimiento. Revisa producto y almacén.';
            } elseif ($outstanding > 0) {
                $rowIssues[] = 'La mercancía está reservada; falta confirmar el surtido físico y cerrar su revisión de almacén.';
            }
            $done = $need > 0 && $outstanding <= 0;
            $confirmed += $done ? 1 : 0;
            $fractions += $need > 0 ? $verified / $need : 0;
            $status = $done ? 'confirmed' : ($rowIssues && $missing > 0 ? 'review' : 'reserved');
            $rows[] = ['id' => $r['id'], 'name' => $name, 'product_id' => $r['product_id'], 'type' => $r['requirement_type'], 'required' => $need, 'covered' => $covered, 'verified' => $verified, 'missing' => $missing, 'outstanding' => $outstanding, 'unit' => $products[$r['product_id']]?->unit ?? 'unidades', 'status' => $status, 'label' => ['confirmed' => 'Surtido confirmado', 'review' => 'Pendiente de revisión', 'reserved' => 'Reservado; falta revisar surtido'][$status], 'inventory' => $inventory, 'assignments' => $assigned, 'issues' => $rowIssues, 'constraints' => $r['constraints']];
            foreach ($rowIssues as $message) {
                $issues[] = ['requirement_id' => $r['id'], 'name' => $name, 'message' => $message];
            }
        }
        $pending = $requirements->count() - $confirmed;
        $canComplete = $requirements->isNotEmpty() && $pending === 0 && $pickings->isNotEmpty() && ! $pickings->contains(fn ($p) => $p->status !== 'completed');
        $mutable = ! in_array($event->status, ['closed', 'cancelled', 'draft', 'quote', 'quotation']) && in_array($event->logistics_status, ['pending', 'reserved', 'preparing']);
        $eligibleLocations = $allocations->filter(fn ($a) => $a->status === 'reserved' && ! isset($pickingItems[$a->id]))->pluck('warehouse_location_id')->unique()->values()->all();
        $actor = auth()->user();
        if ($actor) {
            $eligibleLocations = array_values(array_filter($eligibleLocations, fn ($id) => ! app(WarehouseScope::class)->restricted($actor) || in_array($id, app(WarehouseScope::class)->ids($actor), true)));
        }
        $reason = $requirements->isEmpty() ? 'Primero incorpora los requerimientos contratados del evento.' : ($pending > 0 ? ($pending === 1 ? 'Existe 1 requerimiento pendiente de revisión.' : 'Existen '.$pending.' requerimientos pendientes de revisión.').' Consulta el detalle para reservar o confirmar el surtido que falta.' : 'Falta cerrar la revisión de surtido del almacén.');

        return ['requirements' => $rows, 'summary' => ['total' => $requirements->count(), 'confirmed' => $confirmed, 'pending' => $pending, 'issues' => count($issues), 'percent' => $requirements->isNotEmpty() ? round($fractions / $requirements->count() * 100, 1) : 0], 'issues' => $issues, 'consistent' => ! (($preparation?->status === 'ready' || $event->logistics_status === 'ready') && (! $canComplete || $preparation?->status !== 'ready' || $event->logistics_status !== 'ready')), 'responsible' => $preparation?->responsible_id ? DB::table('users')->where('id', $preparation->responsible_id)->value('name') : null, 'mutable' => $mutable, 'prerequisites_met' => $canComplete, 'can_complete' => $canComplete && $mutable, 'completion_reason' => $canComplete ? null : $reason, 'picking_locations' => $eligibleLocations, 'pickings' => $pickings->map(fn ($p) => ['id' => $p->id, 'warehouse' => $locations[$p->warehouse_location_id]->name ?? 'Almacén', 'status' => $p->status, 'can_complete' => in_array($p->warehouse_location_id, $visibleLocations, true) && ! $pickingItems->where('event_picking_id', $p->id)->contains(fn ($i) => $i->status !== 'confirmed')])->values()->all()];
    }
}
