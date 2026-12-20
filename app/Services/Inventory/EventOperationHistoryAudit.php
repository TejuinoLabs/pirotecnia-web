<?php

namespace App\Services\Inventory;

use App\Models\User;
use App\Services\AuthorizationScopes\WarehouseScope;
use App\Services\Mobile\MobileContract;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

/** Read-only migration simulation: unknown history is reported, never converted into stock or blame. */
class EventOperationHistoryAudit
{
    public function report(User $actor, ?int $location = null): array
    {
        app(InventoryAccess::class)->authorize($actor, 'inventory.view');
        if ($location) {
            app(WarehouseScope::class)->assert($actor, $location);
        }
        abort_if(app(WarehouseScope::class)->restricted($actor) && ! $location, 422, 'Selecciona un almacén autorizado.');
        $balances = DB::table('inventory_balances')->when($location, fn ($q) => $q->where('location_id', $location))->orderBy('product_id')->orderBy('location_id')->get(['product_id', 'location_id', 'quantity'])->map(fn ($r) => ['product_id' => $r->product_id, 'location_id' => $r->location_id, 'quantity' => MobileContract::quantity(MobileContract::milli($r->quantity))]);
        $dispatches = DB::table('event_dispatches as d')->when($location, fn ($q) => $q->where('d.warehouse_location_id', $location))->when(Schema::hasColumn('event_dispatches', 'departure_id'), fn ($q) => $q->whereNull('d.departure_id'))->whereIn('d.status', ['confirmed', 'received', 'closed']);
        $unknown = (clone $dispatches)->whereNotExists(fn ($q) => $q->selectRaw('1')->from('technician_receipts as r')->whereColumn('r.event_dispatch_id', 'd.id'))->orderBy('d.id')->get(['d.id', 'd.event_id', 'd.technician_id', 'd.status']);

        return ['warehouse_location_id' => $location, 'physical_balances' => $balances->all(), 'physical_fingerprint' => hash('sha256', $balances->toJson()), 'legacy_dispatches' => (clone $dispatches)->count(), 'legacy_dispatches_with_explicit_receipt' => (clone $dispatches)->whereExists(fn ($q) => $q->selectRaw('1')->from('technician_receipts as r')->whereColumn('r.event_dispatch_id', 'd.id'))->count(), 'ambiguous_dispatches' => $unknown->map(fn ($row) => (array) $row)->all(), 'warnings' => ['Solo lectura. No registra custodias, entregas, consumos, pérdidas ni movimientos.', 'Compara physical_fingerprint antes y después de migrar; debe ser idéntico.', 'Los despachos sin recibo explícito requieren revisión humana de la evidencia original.']];
    }
}
