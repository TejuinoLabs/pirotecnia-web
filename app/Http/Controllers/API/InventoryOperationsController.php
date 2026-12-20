<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\Product;
use App\Services\Inventory\AuditService;
use App\Services\Inventory\IdempotencyService;
use App\Services\Inventory\InventoryAccess;
use App\Services\Inventory\InventoryData;
use App\Services\Inventory\InventoryLedgerService;
use App\Services\Inventory\InventoryMovementService;
use App\Services\Inventory\InventoryNeedsService;
use App\Services\Inventory\InventorySupplyService;
use App\Services\Inventory\InventoryTransaction;
use App\Services\Inventory\InventoryTransferService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class InventoryOperationsController extends Controller
{
    public function options(Request $request)
    {
        app(InventoryAccess::class)->authorize($request->user(), 'inventory.view');
        $locations = app(\App\Services\AuthorizationScopes\WarehouseScope::class)->locations($request->user(), DB::table('inventory_locations'))->where('active', true)->whereIn('type', ['warehouse', 'stand'])->orderBy('name')->get(['id', 'name', 'type', 'inventory_area']);
        $products = Product::where('active', true)->where('tracks_inventory', true)->orderBy('name')->get(['id', 'name', 'caliber', 'unit', 'requires_document_review', 'tracks_individual_assets'])->map(fn ($p) => ['id' => $p->id, 'name' => $p->display_name, 'unit' => $p->unit, 'requires_document_review' => (bool) $p->requires_document_review, 'tracks_individual_assets' => (bool) $p->tracks_individual_assets]);

        return ['data' => ['default_location_id' => app(\App\Services\AuthorizationScopes\WarehouseScope::class)->restricted($request->user()) ? ($locations->first()?->id) : null, 'aggregate_allowed' => ! app(\App\Services\AuthorizationScopes\WarehouseScope::class)->restricted($request->user()), 'aggregate_label' => 'Almacenes (matriz y sucursales)', 'locations' => $locations, 'products' => $products, 'damage_locations' => DB::table('inventory_locations')->where('active', true)->whereIn('type', ['damaged', 'quarantine'])->get(['id', 'name', 'type'])]];
    }

    public function team(Request $request, int $event)
    {
        app(InventoryAccess::class)->authorize($request->user(), app(InventoryAccess::class)->allows($request->user(), 'inventory.departure.issue') ? 'inventory.departure.issue' : 'inventory.dispatch');
        app(\App\Services\AuthorizationScopes\EventResourceAccess::class)->authorize($request->user(), $event);
        app(\App\Services\AuthorizationScopes\WarehouseScope::class)->event($request->user(), $event);

        return ['data' => DB::table('employee_event')->join('employees', 'employees.id', '=', 'employee_id')->join('users', 'users.id', '=', 'employees.user_id')->where('event_id', $event)->where('employees.status', 'active')->where('users.status', 'active')->get(['users.id', 'users.name'])];
    }

    public function events(Request $request)
    {
        app(InventoryAccess::class)->authorize($request->user(), 'inventory.view');
        app(InventoryAccess::class)->authorize($request->user(), 'events.view');
        [$from,$to,$location] = app(InventoryNeedsService::class)->range($request->all());
        $location = app(\App\Services\AuthorizationScopes\WarehouseScope::class)->location($request->user(), $location);
        $ids = DB::table('events')->whereBetween('event_date', [$from.' 00:00:00', $to.' 23:59:59'])->whereNotIn('status', ['closed', 'draft', 'quote', 'quotation'])->when($location, fn ($q) => $q->where(fn ($q) => $q->where('inventory_location_id', $location)->orWhereIn('id', DB::table('requirement_allocations as a')->join('event_requirements as r', 'r.id', '=', 'a.event_requirement_id')->where('a.warehouse_location_id', $location)->whereIn('a.status', ['reserved', 'picked'])->select('r.event_id'))))->orderBy('event_date')->pluck('id')->all();
        $rows = collect(app(InventorySupplyService::class)->events($ids, false))->values();
        if ($request->filled('status')) {
            $rows = $rows->where('status', $request->string('status')->toString())->values();
        }
        $page = max(1, $request->integer('page', 1));

        return ['data' => new \Illuminate\Pagination\LengthAwarePaginator($rows->slice(($page - 1) * 15, 15)->values(), $rows->count(), 15, $page, ['path' => $request->url(), 'query' => $request->query()])];
    }

    public function overview(Request $request)
    {
        app(InventoryAccess::class)->authorize($request->user(), 'inventory.view');
        $request->validate(['location_id' => ['nullable', 'integer', 'exists:inventory_locations,id']]);
        $location = app(\App\Services\AuthorizationScopes\WarehouseScope::class)->location($request->user(), $request->filled('location_id') ? $request->integer('location_id') : null);
        $summary = app(\App\Services\Inventory\InventoryDashboardService::class)->summary($location);
        $cost = app(InventoryAccess::class)->allows($request->user(), 'products.manage') || app(InventoryAccess::class)->allows($request->user(), 'finance.reports.view') || app(InventoryAccess::class)->allows($request->user(), 'purchases.view');
        if (! $cost) {
            unset($summary['inventory_value']);
        }
        $summary['critical_products'] = array_map(fn ($p) => collect($p)->only(array_merge(\App\Services\Inventory\InventoryStockService::FIELDS, ['physical_stock', 'reserved_stock', 'available_stock', 'shortage_stock', 'minimum_stock', 'stock_registration', 'physical_stock_known', 'pending_sale_stock', 'pending_commercial_stock', 'needs_reconciliation']))->all(), array_slice($summary['critical_products'], 0, 10));
        $summary['event_risks'] = array_map(fn ($r) => collect($r)->only(['event_id', 'client_name', 'event_date', 'status', 'supply_status', 'label', 'missing', 'percent'])->all(), array_slice($summary['event_risks'], 0, 10));
        unset($summary['event_supplies']);
        if (! app(InventoryAccess::class)->allows($request->user(), 'events.view')) {
            $summary['event_risks'] = [];
        }
        if ($location) {
            $summary['equipment_outside'] = null;
        }

        return ['data' => $summary];
    }

    public function needs(Request $request)
    {
        return ['data' => app(InventoryNeedsService::class)->report($request->user(), $request->all())];
    }

    public function health(Request $request)
    {
        $request->validate(['location_id' => ['nullable', 'integer', 'exists:inventory_locations,id']]);

        return ['data' => app(InventoryNeedsService::class)->reconcile($request->user(), $request->filled('location_id') ? $request->integer('location_id') : null)];
    }

    public function supply(Request $request, int $event)
    {
        app(\App\Services\AuthorizationScopes\EventResourceAccess::class)->authorize($request->user(), $event);
        app(\App\Services\AuthorizationScopes\WarehouseScope::class)->event($request->user(), $event);

        return ['data' => app(InventorySupplyService::class)->event($event)];
    }

    public function sync(Request $request, int $event)
    {
        app(InventoryAccess::class)->authorize($request->user(), 'events.manage');
        app(\App\Services\AuthorizationScopes\WarehouseScope::class)->event($request->user(), $event);
        $d = $request->validate(['location_id' => ['nullable', 'integer', 'exists:inventory_locations,id']]);

        return ['data' => app(InventorySupplyService::class)->synchronize(Event::findOrFail($event), $request->user()->id, isset($d['location_id']) ? (int) $d['location_id'] : null)];
    }

    public function addRequirement(Request $request, int $event)
    {
        app(InventoryAccess::class)->authorize($request->user(), 'events.manage');
        app(\App\Services\AuthorizationScopes\WarehouseScope::class)->event($request->user(), $event);
        $d = $request->validate(['product_id' => ['required', 'integer', 'exists:products,id'], 'quantity' => ['required', 'numeric', 'gt:0', 'max:999999999', 'decimal:0,3']]);
        \Illuminate\Support\Facades\Validator::make(['key' => $request->header('Idempotency-Key')], ['key' => ['required', 'uuid']])->validate();

        return ['data' => app(IdempotencyService::class)->run($request->user()->id, $request->header('Idempotency-Key'), 'event:'.$event.':requirement:add', $d, fn () => app(\App\Services\Inventory\EventRequirementService::class)->addOperational($event, $d, $request->user()->id))];
    }

    public function changeRequirement(Request $request, int $event, int $requirement)
    {
        app(InventoryAccess::class)->authorize($request->user(), 'events.manage');
        app(\App\Services\AuthorizationScopes\WarehouseScope::class)->event($request->user(), $event);
        $d = $request->validate(['quantity' => ['required', 'numeric', 'min:0', 'max:999999999', 'decimal:0,3'], 'reason' => ['required', 'string', 'min:5', 'max:2000']]);
        \Illuminate\Support\Facades\Validator::make(['key' => $request->header('Idempotency-Key')], ['key' => ['required', 'uuid']])->validate();

        return ['data' => app(IdempotencyService::class)->run($request->user()->id, $request->header('Idempotency-Key'), 'event:'.$event.':requirement:'.$requirement.':change', $d, fn () => app(\App\Services\Inventory\EventRequirementService::class)->changeQuantity($event, $requirement, (float) $d['quantity'], $request->user()->id, $d['reason']))];
    }

    public function movement(Request $request)
    {
        $d = $request->validate(['product_id' => ['required', 'integer', 'exists:products,id'], 'location_id' => ['required', 'integer', 'exists:inventory_locations,id'], 'direction' => ['required', 'in:in,out'], 'quantity' => ['required', 'numeric', 'gt:0', 'max:999999999', 'decimal:0,3'], 'reason' => ['required', 'in:restock,authorized_entry,authorized_exit,damage,loss,waste'], 'notes' => ['required', 'string', 'min:5', 'max:2000'], 'reference' => ['nullable', 'string', 'max:255']]);
        $access = app(InventoryAccess::class);
        $permission = $d['direction'] === 'in' ? ($access->allows($request->user(), 'inventory.capture.receive') ? 'inventory.capture.receive' : 'inventory.adjust') : 'inventory.dispatch';
        $access->authorizeOperation($request->user(), in_array($d['reason'], ['damage', 'loss', 'waste']) ? 'inventory.loss.record' : ($d['direction'] === 'in' ? 'inventory.entries.record' : 'inventory.quantities.change'), $permission, (int) $d['location_id']);
        $access->authorize($request->user(), $permission);
        if (in_array($d['reason'], ['damage', 'loss', 'waste'], true)) {
            $access->authorize($request->user(), 'inventory.adjust');
        }
        InventoryData::assert($d['direction'] === 'in' ? in_array($d['reason'], ['restock', 'authorized_entry'], true) : in_array($d['reason'], ['authorized_exit', 'damage', 'loss', 'waste'], true), 'El motivo no corresponde al tipo de movimiento.');
        $key = $request->header('Idempotency-Key');
        \Illuminate\Support\Facades\Validator::make(['key' => $key], ['key' => ['required', 'uuid']])->validate();
        $result = app(IdempotencyService::class)->run($request->user()->id, $key, 'inventory:quick-movement', $d, function () use ($request, $d) {
            app(\App\Services\AuthorizationScopes\WarehouseScope::class)->assert($request->user(), (int) $d['location_id']);
            app(\App\Services\Inventory\InventoryLocationService::class)->assertStorage(InventoryData::get('inventory_locations', $d['location_id']));
            $type = $d['direction'] === 'in' ? 'adjustment_in' : match ($d['reason']) {
                'damage','waste' => 'damage','loss' => 'loss',default => 'adjustment_out'
            };
            $p = Product::findOrFail($d['product_id']);
            InventoryData::assert(! $p->requires_document_review && ! $p->tracks_individual_assets, 'Este artículo requiere captura con identificación o revisión documental.');
            $id = app(InventoryMovementService::class)->record($p->id, (float) $d['quantity'], $d['direction'] === 'out' ? $d['location_id'] : null, $d['direction'] === 'in' ? $d['location_id'] : null, $type, $request->user()->id, $d['reason'].': '.$d['notes'], 'inventory_quick', null, $d['reference'] ?? null);

            return ['movement_id' => $id];
        });

        return response()->json(['data' => $result], 201);
    }

    public function policy(Request $request)
    {
        app(InventoryAccess::class)->authorize($request->user(), 'inventory.view');

        return ['data' => collect((array) app(InventorySupplyService::class)->policy())->only(['priority', 'alert_days'])->all()];
    }

    public function savePolicy(Request $request)
    {
        app(InventoryAccess::class)->authorize($request->user(), 'rules.manage');
        $d = $request->validate(['priority' => ['required', 'in:date_created,created_date'], 'alert_days' => ['required', 'integer', 'min:0', 'max:90']]);

        return app(InventoryTransaction::class)->run(fn () => app(IdempotencyService::class)->run($request->user()->id, $request->header('Idempotency-Key'), 'inventory:supply-policy', $d, function () use ($request, $d) {
            $old = (array) app(InventorySupplyService::class)->policy();
            InventoryData::update('inventory_supply_control', 1, $d);
            app(AuditService::class)->record($request->user()->id, 'inventory_supply_policy_changed', 'inventory_supply_control', 1, $d, $old);
            app(\App\Services\Inventory\InventoryAlertService::class)->scan($request->user()->id);

            return ['data' => $d];
        }));
    }

    public function minimum(Request $request)
    {
        app(InventoryAccess::class)->authorize($request->user(), 'products.manage');
        $d = $request->validate(['product_id' => ['required', 'integer', 'exists:products,id'], 'location_id' => ['required', 'integer', 'exists:inventory_locations,id'], 'minimum_stock' => ['required', 'numeric', 'min:0', 'max:999999999', 'decimal:0,3']]);

        return app(InventoryTransaction::class)->run(fn () => app(IdempotencyService::class)->run($request->user()->id, $request->header('Idempotency-Key'), 'inventory:minimum', $d, function () use ($request, $d) {
            app(\App\Services\AuthorizationScopes\WarehouseScope::class)->assert($request->user(), (int) $d['location_id']);
            app(\App\Services\Inventory\InventoryLocationService::class)->assertStorage(InventoryData::get('inventory_locations', $d['location_id']));
            $old = DB::table('inventory_stock_policies')->where('product_id', $d['product_id'])->where('location_id', $d['location_id'])->first();
            DB::table('inventory_stock_policies')->updateOrInsert(collect($d)->only(['product_id', 'location_id'])->all(), $d + ['updated_by' => $request->user()->id, 'created_at' => $old->created_at ?? now(), 'updated_at' => now()]);
            app(AuditService::class)->record($request->user()->id, 'inventory_minimum_changed', 'product', $d['product_id'], $d, (array) $old);
            app(InventoryTransaction::class)->stock($d['product_id'], $d['location_id'], $request->user()->id);

            return ['data' => $d];
        }));
    }

    public function transfers(Request $request)
    {
        return ['data' => app(InventoryTransferService::class)->visible($request->user())->orderByDesc('id')->paginate(15)];
    }

    public function transfer(Request $request, int $transfer)
    {
        return ['data' => app(InventoryTransferService::class)->show($transfer, $request->user())];
    }

    public function createTransfer(Request $request)
    {
        return response()->json(['data' => app(InventoryTransferService::class)->create($request->user(), $request->all())], 201);
    }

    public function transitionTransfer(Request $request, int $transfer, string $action)
    {
        return ['data' => app(InventoryTransferService::class)->transition($transfer, $request->user(), $action)];
    }

    public function destinations(Request $request)
    {
        app(InventoryAccess::class)->authorize($request->user(), 'inventory.dispatch');

        return ['data' => DB::table('inventory_locations')->where('active', true)->whereIn('type', ['warehouse', 'stand'])->orderBy('name')->get(['id', 'name', 'inventory_area'])];
    }

    private function csv(string $filename, array $headers, iterable $rows)
    {
        return response()->streamDownload(function () use ($headers, $rows) {
            $file = fopen('php://output', 'w');
            fputcsv($file, $headers, escape: '');
            foreach ($rows as $row) {
                $safe = array_map(fn ($v) => is_string($v) && preg_match('/^[=+@\\-\\t\\r]/', $v) ? "'".$v : $v, $row);
                fputcsv($file, $safe, escape: '');
            }fclose($file);
        }, $filename, ['Content-Type' => 'text/csv; charset=UTF-8']);
    }

    public function exportNeeds(Request $request)
    {
        $r = app(InventoryNeedsService::class)->report($request->user(), $request->all());
        $rows = collect($r['products'])->map(fn ($p) => [$p['name'], $p['physical_stock'], $p['reserved_stock'], $p['available_stock'], $p['missing'], $p['minimum_stock'], $p['suggested_restock'], $p['next_event_date'] ?? '', $p['stock_registration']]);

        return $this->csv('necesidades-inventario.csv', ['Producto', 'Físico', 'Reservado', 'Disponible', 'Faltante', 'Mínimo', 'Reabastecimiento sugerido', 'Próximo evento', 'Estado del registro'], $rows);
    }

    public function exportLedger(Request $request)
    {
        $service = app(InventoryLedgerService::class);
        $q = $service->query($request->user(), $request->all());
        $upper = (clone $q)->max('inventory_movements.id');
        $rows = (function () use ($q, $upper, $service) {
            foreach ($q->where('inventory_movements.id', '<=', $upper ?? 0)->orderBy('inventory_movements.id')->cursor() as $m) {
                $m = $service->present($m);
                yield [$m->id, $m->occurred_at, $m->product_name, $m->movement_type, $m->quantity, $m->origin, $m->destination, $m->balance, $m->actor, $m->reference, $m->notes, json_encode($m->balances), $m->source_type, $m->source_id, $m->source_document];
            }
        })();

        return $this->csv('kardex.csv', ['ID', 'Fecha', 'Producto', 'Movimiento', 'Cantidad', 'Origen', 'Destino', 'Saldo', 'Responsable', 'Referencia', 'Motivo', 'Saldos antes/después', 'Tipo de origen', 'ID de origen', 'Documento de origen'], $rows);
    }
}
