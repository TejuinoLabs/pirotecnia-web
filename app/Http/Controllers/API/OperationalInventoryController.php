<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Event;
use App\Models\Package;
use App\Models\Product;
use App\Services\Inventory\AuditService;
use App\Services\Inventory\EventCoverageService;
use App\Services\Inventory\EventDispatchService;
use App\Services\Inventory\EventPickingService;
use App\Services\Inventory\EventPreparationService;
use App\Services\Inventory\EventRequirementService;
use App\Services\Inventory\EventReturnService;
use App\Services\Inventory\IdempotencyService;
use App\Services\Inventory\InventoryAvailabilityService;
use App\Services\Inventory\InventoryData;
use App\Services\Inventory\InventoryMovementService;
use App\Services\Inventory\PackageRequirementService;
use App\Services\Inventory\ProductCatalogService;
use App\Services\Inventory\PurchaseReceiptService;
use App\Services\Inventory\RequirementAllocationService;
use App\Services\Inventory\TechnicianReceiptService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\Rule;

class OperationalInventoryController extends Controller
{
    public function products(Request $request)
    {
        $request->validate(['page' => ['sometimes', 'integer', 'min:1'], 'q' => ['nullable', 'string', 'max:255'], 'category_id' => ['nullable', 'integer']]);

        $query = Product::query()->when($request->filled('category_id'), fn ($q) => $q->where('category_id', $request->integer('category_id')));

        $page = app(\App\Services\Products\ProductSearch::class)->apply($query, $request->input('q'))->orderBy('id')->paginate(15)->withQueryString();
        $photos = app(\App\Services\Admin\AdminMediaService::class)->productPhotoSources($page->getCollection());

        return $page->through(function ($product) use ($photos) {
            $data = $product->toArray();
            if (auth()->user() && ! app(\App\Services\Authorization\AuthorizationService::class)->canViewCosts(auth()->user())) {
                unset($data['purchase_cost'],$data['purchase_price'],$data['cost']);
            }
            $data['image_url'] = app(\App\Services\Admin\AdminMediaService::class)->present($product->image_url);
            $source = $photos[$product->id] ?? null;
            $data['thumbnail_url'] = $source && str_contains($source, '/admin/media/') ? url((request()->is('api/*') ? '/api/' : '/inventory/operations/').'products/authoring/primary-image/'.$product->id) : $source;

            return $data;
        });
    }

    public function dashboard()
    {
        abort_if(app(\App\Services\AuthorizationScopes\WarehouseScope::class)->restricted(request()->user()), 403, 'Consulta las existencias de tu almacén asignado.');

        return app(\App\Services\Inventory\InventoryDashboardAggregates::class)->summary();
    }

    public function audits()
    {
        return DB::table('inventory_audits')->orderByDesc('id')->paginate(15)->withQueryString();
    }

    public function saveProduct(Request $request, ?int $product = null)
    {
        return response()->json(app(ProductCatalogService::class)->save($request->all(), $request->user()->id, $product), $product ? 200 : 201);
    }

    public function product(int $product)
    {
        $data = app(ProductCatalogService::class)->show($product);
        if (app(\App\Services\Products\ProductContentService::class)->available()) {
            $v = request()->validate(['presentation_id' => 'nullable|integer|min:1']);
            $data['content'] = app(\App\Services\Products\ProductContentService::class)->detail(request()->user(), $product, isset($v['presentation_id']) ? (int) $v['presentation_id'] : null);
        }

        return $data;
    }

    public function inventory(Request $request)
    {
        return app(\App\Services\Inventory\InventoryStockService::class)->page($request->user(), $request->all());
    }

    public function movements(Request $request)
    {
        $ledger = app(\App\Services\Inventory\InventoryLedgerService::class);

        return $ledger->query($request->user(), $request->all())->orderByDesc('inventory_movements.id')->paginate(15)->withQueryString()->through(fn ($m) => $ledger->present($m));
    }

    public function balance(Request $request, int $product)
    {
        $data = $request->validate(['location_id' => ['required', 'integer', 'exists:inventory_locations,id']]);
        app(\App\Services\AuthorizationScopes\WarehouseScope::class)->assert($request->user(), (int) $data['location_id']);
        $row = Product::findOrFail($product);

        $balance = DB::table('inventory_balances')->where('product_id', $product)->where('location_id', $data['location_id'])->first();

        return ['product_id' => $row->id, 'location_id' => (int) $data['location_id'], 'quantity' => (float) ($balance->quantity ?? 0), 'registered' => $balance !== null, 'inventory_pack_size' => (int) $row->inventory_pack_size] + app(\App\Services\Inventory\PhysicalCountContext::class)->present($row, $balance, (int) $data['location_id']);
    }

    public function count(Request $request)
    {
        $data = $request->validate(['product_id' => ['required', 'integer', 'exists:products,id'], 'location_id' => ['required', 'integer', 'exists:inventory_locations,id'], 'quantity' => ['required', 'numeric', 'min:0', 'decimal:0,3'], 'loose_quantity' => ['nullable', 'numeric', 'min:0', 'decimal:0,3'], 'expected_quantity' => ['required', 'numeric', 'min:0', 'decimal:0,3'], 'expected_version' => ['sometimes', 'string', 'size:64'], 'purpose' => ['required', 'in:initial,correction'], 'notes' => ['nullable', 'string', 'max:2000']]);
        $data['notes'] = $data['notes'] ?? '';
        app(\App\Services\Inventory\InventoryAccess::class)->authorizeOperation($request->user(), 'inventory.quantities.change', 'inventory.adjust', (int) $data['location_id']);

        return $this->idempotent($request, 'inventory:count', $data, fn () => app(InventoryMovementService::class)->count($data, $request->user()->id));
    }

    public function adjustment(Request $request)
    {
        $data = $request->validate(['product_id' => ['required', 'integer', 'exists:products,id'], 'location_id' => ['required', 'integer', 'exists:inventory_locations,id'], 'quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,3'], 'direction' => ['required', 'in:in,out'], 'notes' => ['required', 'string', 'max:2000']]);
        app(\App\Services\Inventory\InventoryAccess::class)->authorizeOperation($request->user(), 'inventory.quantities.change', 'inventory.adjust', (int) $data['location_id']);
        $id = app(\App\Services\Inventory\InventoryTransaction::class)->run(function () use ($data, $request) {
            $product = Product::whereKey($data['product_id'])->lockForUpdate()->firstOrFail();
            if ($data['direction'] === 'out') {
                $stock = app(InventoryAvailabilityService::class)->stock($product, $data['location_id']);
                InventoryData::assert((float) $data['quantity'] <= $stock['available_stock'], 'El ajuste excede las existencias disponibles.', 'INVENTORY_STOCK_INSUFFICIENT');
            }

            return app(InventoryMovementService::class)->record($data['product_id'], (float) $data['quantity'], $data['direction'] === 'out' ? $data['location_id'] : null, $data['direction'] === 'in' ? $data['location_id'] : null, 'adjustment_'.$data['direction'], $request->user()->id, $data['notes']);
        });

        return response()->json(['movement_id' => $id], 201);
    }

    public function correction(Request $request, int $movement)
    {
        $data = $request->validate(['reason' => ['required', 'string', 'max:2000']]);

        return ['movement_id' => app(InventoryMovementService::class)->reverse($movement, $request->user()->id, $data['reason'])];
    }

    public function adopt(Request $request, int $location)
    {
        return app(InventoryMovementService::class)->adopt($location, $request->user()->id);
    }

    public function purchases(Request $request)
    {
        $data = $request->validate(['status' => ['nullable', 'in:draft,ordered,partial,received,cancelled,confirmed'], 'q' => ['nullable', 'string', 'max:255'], 'origin' => ['nullable', 'in:current,historical'], 'date_from' => ['nullable', 'date_format:Y-m-d'], 'date_to' => ['nullable', 'date_format:Y-m-d']]);
        \App\Services\Inventory\InventoryData::assert(empty($data['date_from']) || empty($data['date_to']) || $data['date_from'] <= $data['date_to'], 'El rango de fechas no es válido.');
        $query = DB::table('purchases')->when($data['status'] ?? null, fn ($q, $status) => $q->where('status', $status))
            ->when($data['q'] ?? null, fn ($q, $search) => $q->where(fn ($b) => $b->where('supplier_name', 'like', '%'.$search.'%')->orWhere('reference', 'like', '%'.$search.'%')->when(ctype_digit($search), fn ($b) => $b->orWhere('id', (int) $search))))
            ->when(($data['origin'] ?? '') === 'current', fn ($q) => $q->where('uses_operational_inventory', true))
            ->when(($data['origin'] ?? '') === 'historical', fn ($q) => $q->where(fn ($b) => $b->where('uses_operational_inventory', false)->orWhereNull('uses_operational_inventory')))
            ->when($data['date_from'] ?? null, fn ($q, $date) => $q->whereDate('date', '>=', $date))
            ->when($data['date_to'] ?? null, fn ($q, $date) => $q->whereDate('date', '<=', $date));
        $metrics = (clone $query)->selectRaw("COUNT(*) as total, SUM(CASE WHEN uses_operational_inventory = 1 THEN 1 ELSE 0 END) as current_count, SUM(CASE WHEN uses_operational_inventory = 1 AND status IN ('ordered','partial') THEN 1 ELSE 0 END) as pending, SUM(CASE WHEN uses_operational_inventory = 1 AND status = 'received' THEN 1 ELSE 0 END) as received")->first();
        $counts = collect((array) $metrics)->map(fn ($v) => (int) $v)->all();
        $counts['current'] = $counts['current_count'];
        unset($counts['current_count']);
        $counts['historical'] = $counts['total'] - $counts['current'];

        return [...$query->orderByDesc('id')->paginate(15)->withQueryString()->toArray(), 'metrics' => $counts];
    }

    public function purchase(int $purchase)
    {
        return app(PurchaseReceiptService::class)->show($purchase);
    }

    public function previewPurchaseDocument(Request $request)
    {
        $request->validate(['document' => ['required', 'file', 'mimes:pdf', 'max:5120']]);

        return app(\App\Services\Purchases\PurchaseDocumentImportService::class)->preview($request->file('document'), $request->user()->id);
    }

    public function createPurchaseDocumentProduct(Request $request)
    {
        $request->validate(['token' => ['required', 'uuid']]);

        return response()->json(app(\App\Services\Purchases\PurchaseDocumentImportService::class)->createProduct($request->input('token'), $request->all(), $request->user()->id), 201);
    }

    public function importPurchaseDocument(Request $request)
    {
        $request->validate(['token' => ['required', 'uuid']]);

        return response()->json(app(\App\Services\Purchases\PurchaseDocumentImportService::class)->register($request->input('token'), $request->all(), $request->user()), 201);
    }

    public function createPurchase(Request $request)
    {
        $data = app(PurchaseReceiptService::class)->validate($request->all());
        $result = $this->idempotent($request, 'purchase:create', $data, fn () => app(PurchaseReceiptService::class)->create($data, $request->user()->id));

        return response()->json($result, 201);
    }

    public function updatePurchase(Request $request, int $purchase)
    {
        $data = app(PurchaseReceiptService::class)->validate($request->all(), true);

        return $this->idempotent($request, 'purchase:'.$purchase.':update', $data, fn () => app(PurchaseReceiptService::class)->update($purchase, $data, $request->user()->id));
    }

    public function receivePurchase(Request $request, int $purchase)
    {
        $data = $request->validate(['warehouse_location_id' => ['required', 'integer', 'exists:inventory_locations,id'], 'notes' => ['nullable', 'string', 'max:2000'], 'items' => ['required', 'array', 'min:1'], 'items.*' => ['array:purchase_item_id,quantity'], 'items.*.purchase_item_id' => ['required', 'integer', 'distinct', 'exists:operational_purchase_items,id'], 'items.*.quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,3']]);
        app(\App\Services\Inventory\InventoryAccess::class)->authorizeOperation($request->user(), 'inventory.entries.record', 'purchases.receive', (int) $data['warehouse_location_id']);

        return $this->idempotent($request, 'purchase:'.$purchase.':receive', $data, fn () => app(PurchaseReceiptService::class)->receive($purchase, $data, $request->user()->id));
    }

    public function cancelPurchase(Request $request, int $purchase)
    {
        return app(PurchaseReceiptService::class)->cancel($purchase, $request->user()->id);
    }

    public function requirement(Request $request, int $package)
    {
        return response()->json(app(PackageRequirementService::class)->create($package, $request->all(), $request->user()->id), 201);
    }

    public function package(int $package)
    {
        return app(\App\Services\Admin\AdminPackageService::class)->show($package);
    }

    public function packages()
    {
        return Package::paginate(50);
    }

    public function savePackage(Request $request, ?int $package = null)
    {
        $data = $request->validate(['name' => [$package ? 'sometimes' : 'required', 'string', 'max:255'], 'description' => ['nullable', 'string'], 'price' => [$package ? 'sometimes' : 'required', 'numeric', 'min:0'], 'duration' => [$package ? 'sometimes' : 'required', 'string'], 'event_type_id' => ['nullable', 'integer', 'exists:event_types,id'], 'experience_level_id' => ['nullable', 'integer', 'exists:experience_levels,id']]);

        return app(\App\Services\Inventory\InventoryTransaction::class)->run(function () use ($data, $package, $request) {
            $model = $package ? Package::whereKey($package)->lockForUpdate()->firstOrFail() : new Package;
            abort_if($model->current_version_id, 409, 'Edita un borrador desde la configuración versionada del paquete.');
            $model->fill($data + ['description' => ''])->save();
            app(AuditService::class)->record($request->user()->id, 'package_saved', 'package', $model->id, $data);

            return $this->package($model->id);
        });
    }

    public function deletePackage(Request $request, int $package)
    {
        // Historical snapshots must outlive catalog changes. Archive used packages.
        Package::findOrFail($package)->update(['status' => 'inactive']);
        app(AuditService::class)->record($request->user()->id, 'package_archived', 'package', $package);

        return ['archived' => true];
    }

    public function createEvent(Request $request)
    {
        $data = $request->validate(['event_type_id' => ['nullable', 'integer', 'exists:event_types,id'], 'date' => ['required', 'date'], 'event_date' => ['required', 'date'], 'phone' => ['required', 'string', 'max:255'], 'client_name' => ['required', 'string', 'max:255'], 'client_address' => ['nullable', 'string'], 'event_address' => ['required', 'string'], 'notes' => ['nullable', 'string'], 'package_id' => ['required', 'integer', 'exists:packages,id'], 'package_quantity' => ['integer', 'between:1,10000'], 'selected_options' => 'sometimes|array|max:60', 'selected_options.*' => 'uuid|distinct', 'agreed_price' => 'nullable|string|regex:/^\d{1,8}(?:\.\d{1,2})?$/D']);
        $data['date'] = \Carbon\CarbonImmutable::parse($data['date'], config('mobile.event_timezone'))->toDateString();
        $data['event_date'] = \Carbon\CarbonImmutable::parse($data['event_date'], config('mobile.event_timezone'))->setTimezone(config('mobile.event_timezone'))->toDateTimeString();

        return app(\App\Services\Inventory\InventoryTransaction::class)->run(function () use ($data, $request) {
            $quantity = $data['package_quantity'] ?? 1;
            $options = $data['selected_options'] ?? [];
            $agreed = $data['agreed_price'] ?? null;
            if ($agreed !== null) {
                app(\App\Services\Inventory\InventoryAccess::class)->authorize($request->user(), 'events.prices.update');
            }
            unset($data['package_quantity'],$data['selected_options'],$data['agreed_price']);
            $event = Event::create($data);
            $package = Package::findOrFail($data['package_id']);
            abort_unless($package->status !== 'inactive', 422, 'El paquete está archivado.');
            $pivot = ['quantity' => $quantity, 'selected_options' => $options];
            if ($agreed !== null) {
                $pivot['price'] = $agreed;
            } elseif (! $package->current_version_id) {
                $pivot['price'] = $package->price;
            }
            $event->packages()->attach($package->id, $pivot);
            $versioned = app(\App\Services\Packages\PackageEditions::class)->available() && $package->current_version_id;
            if (! $versioned) {
                foreach ($package->materials as $product) {
                    $event->products()->attach($product->id, ['quantity' => $product->pivot->quantity * $quantity, 'price' => $product->pivot->price ?? 0]);
                }
                foreach ($package->equipments as $equipment) {
                    $event->equipments()->attach($equipment->id, ['quantity' => $equipment->pivot->quantity * $quantity]);
                }
            }
            app(\App\Services\Inventory\InventorySupplyService::class)->synchronize($event, $request->user()->id);

            app(\App\Services\Admin\AdminEventService::class)->transition($event->id, 'confirm', 'Contratación confirmada desde captura administrativa.', $request->user()->id);

            return response()->json(['event' => $event->fresh()->toArray(), 'coverage' => app(EventCoverageService::class)->coverage($event->id)], 201);
        });
    }

    public function snapshot(Request $request, int $event)
    {
        return ['requirements' => app(EventRequirementService::class)->snapshot(Event::findOrFail($event), $request->user()->id)];
    }

    public function coverage(Request $request, int $event)
    {
        $data = $request->validate(['location_id' => ['nullable', 'integer', 'exists:inventory_locations,id']]);

        return app(EventCoverageService::class)->coverage($event, $data['location_id'] ?? null);
    }

    public function candidates(Request $request, int $event, int $requirement)
    {
        $data = $request->validate(['allocation_id' => ['nullable', 'integer', 'exists:requirement_allocations,id'], 'location_id' => ['nullable', 'integer', 'exists:inventory_locations,id'], 'include_protected' => ['nullable', Rule::in(['true', 'false', '1', '0'])]]);
        $row = InventoryData::get('event_requirements', $requirement);
        abort_unless($row->event_id === $event, 404);

        if (! empty($data['allocation_id'])) {
            $allocation = InventoryData::get('requirement_allocations', $data['allocation_id']);
            abort_unless($allocation->event_requirement_id === $requirement && $allocation->status === 'reserved', 404);
            app(\App\Services\AuthorizationScopes\WarehouseScope::class)->assert($request->user(), $allocation->warehouse_location_id);
            $data['location_id'] = $allocation->warehouse_location_id;
        }

        return ['candidates' => app(\App\Services\Inventory\EventPreparationOverview::class)->candidates(InventoryData::get('events', $event), $row, $data['location_id'] ?? null, $request->boolean('include_protected', true), $data['allocation_id'] ?? null)];
    }

    public function allocate(Request $request, int $event, int $requirement)
    {
        $data = $request->validate(['warehouse_location_id' => ['required', 'integer', 'exists:inventory_locations,id'], 'allocations' => ['required', 'array', 'min:1'], 'allocations.*' => ['array:product_id,quantity'], 'allocations.*.product_id' => ['required', 'integer', 'distinct', 'exists:products,id'], 'allocations.*.quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,3'], 'notes' => ['nullable', 'string', 'max:2000'], 'override_reason' => ['nullable', 'string', 'max:2000']]);

        return $this->idempotent($request, 'event:'.$event.':requirement:'.$requirement.':allocate', $data, fn () => app(RequirementAllocationService::class)->allocate($event, $requirement, $data, $request->user()));
    }

    public function replace(Request $request, int $allocation)
    {
        $data = $request->validate(['product_id' => ['required', 'integer', 'exists:products,id'], 'reason' => ['required', 'string', 'max:2000'], 'override_reason' => ['nullable', 'string', 'max:2000']]);

        return $this->idempotent($request, 'allocation:'.$allocation.':replace', $data, fn () => app(RequirementAllocationService::class)->replace($allocation, $data, $request->user()));
    }

    public function preparations(Request $request)
    {
        return app(\App\Services\Inventory\EventPreparationBoard::class)->page($request->user(), $request->all());
    }

    public function preparationConsolidated(Request $request)
    {
        return app(\App\Services\Inventory\EventPreparationBoard::class)->consolidated($request->user(), $request->all());
    }

    public function preparationOperation(Request $request, int $event, string $action)
    {
        if (in_array($action, \App\Services\Inventory\EventRealPreparation::ACTIONS, true)) {
            return response()->json(['data' => app(\App\Services\Inventory\EventRealPreparation::class)->mutate($request->user(), $event, $action, $request->all()), 'operation_id' => $request->input('request_id')])->header('Cache-Control', 'private, no-store');
        }
        $rules = ['request_id' => ['required', 'uuid'], 'expected_version' => ['required', 'string', 'size:64']];
        if ($action === 'assign') {
            $rules += ['technician_id' => ['nullable', 'integer', 'exists:users,id'], 'planned_departure_at' => ['nullable', 'date'], 'expected_return_at' => ['nullable', 'date', 'after_or_equal:planned_departure_at']];
        } elseif ($action === 'capture') {
            $rules += ['items' => ['required', 'array', 'min:1', 'max:500'], 'items.*.requirement_id' => ['required', 'integer', 'distinct'], 'items.*.status' => ['required', 'in:ready,unavailable,pending'], 'items.*.expected_fingerprint' => ['required', 'string', 'size:64'], 'items.*.product_id' => ['nullable', 'integer', 'exists:products,id'], 'items.*.quantity' => ['nullable', 'numeric', 'gt:0', 'decimal:0,3'], 'items.*.notes' => ['nullable', 'string', 'max:2000'], 'items.*.asset_ids' => ['sometimes', 'array', 'max:200'], 'items.*.asset_ids.*' => ['integer', 'distinct', 'exists:inventory_assets,id'], 'items.*.asset_codes' => ['sometimes', 'array', 'max:200'], 'items.*.asset_codes.*' => ['string', 'distinct', 'max:150']];
        } elseif ($action === 'extra') {
            $rules += ['product_id' => ['required', 'integer', 'exists:products,id'], 'quantity' => ['required', 'numeric', 'gt:0', 'decimal:0,3'],
                'scope' => ['sometimes', 'in:event,departure'], 'reason' => ['required', 'in:technician_request,particular,replacement,authorized_change,complement,other'], 'notes' => ['nullable', 'string', 'max:2000']];
        }
        $data = $request->validate($rules);
        foreach (['planned_departure_at', 'expected_return_at'] as $field) {
            if (! empty($data[$field])) {
                $data[$field] = \Carbon\CarbonImmutable::parse($data[$field], config('event_operations.timezone'))->setTimezone(config('app.timezone'))->toDateTimeString();
            }
        }

        $result = app(\App\Services\Inventory\EventPreparationOperations::class)->mutate($request->user(), $event, $action === 'finalize' ? 'complete' : $action, $data);

        return $request->route('operation_contract') ? response()->json(['data' => $result, 'operation_id' => $data['request_id']])->header('Cache-Control', 'private, no-store') : $result;
    }

    public function preparation(int $event)
    {
        if (request()->boolean('actual_only')) {
            return app(\App\Services\Inventory\EventRealPreparation::class)->show(request()->user(), $event);
        }

        return request()->boolean('physical_only') ? app(\App\Services\Inventory\EventPhysicalPreparation::class)->show($event) : app(EventPreparationService::class)->show($event);
    }

    public function actualPreparationProducts(Request $request, int $event)
    {
        return app(\App\Services\Inventory\EventRealPreparation::class)->search($request->user(), $event, $request->query());
    }

    public function physicalPreparationOptions(Request $request, int $event, int $requirement)
    {
        return app(\App\Services\Inventory\EventPhysicalPreparation::class)->options($event, $requirement, $request->user()) + ['resolution' => app(\App\Services\Inventory\PreparationInventoryResolution::class)->show($request->user(), $event, $requirement)];
    }

    public function resolvePreparationInventory(Request $request, int $event, int $requirement)
    {
        app(\App\Services\Inventory\PreparationInventoryResolution::class)->authorizeResolution($request->user(), $event, $requirement, $request->all());

        return $this->idempotent($request, 'event:'.$event.':inventory-resolution:'.$requirement, $request->all(), fn () => app(\App\Services\Inventory\PreparationInventoryResolution::class)->resolve($request->user(), $event, $requirement, $request->all()));
    }

    public function savePhysicalPreparation(Request $request, int $event, int $requirement)
    {
        $data = $request->validate(['status' => ['required', 'in:ready,unavailable,pending'], 'expected_fingerprint' => ['required', 'string', 'size:64'], 'product_id' => ['nullable', 'integer', 'exists:products,id'], 'quantity' => ['nullable', 'numeric', 'gt:0', 'decimal:0,3'], 'notes' => ['nullable', 'string', 'max:2000'], 'asset_ids' => ['sometimes', 'array', 'max:200'], 'asset_ids.*' => ['integer', 'distinct', 'exists:inventory_assets,id'], 'asset_codes' => ['sometimes', 'array', 'max:200'], 'asset_codes.*' => ['string', 'distinct', 'max:150']]);

        app(\App\Services\Inventory\EventPhysicalPreparation::class)->authorizeCapture($request->user(), $data, $requirement);

        return $this->idempotent($request, 'event:'.$event.':physical-preparation:'.$requirement, $data, fn () => app(\App\Services\Inventory\EventPhysicalPreparation::class)->save($event, $requirement, $data, $request->user()));
    }

    public function confirmPreparationItems(Request $request, int $event)
    {
        $data = $request->validate(['requirement_ids' => ['required', 'array', 'min:1', 'max:500'], 'requirement_ids.*' => ['required', 'integer', 'distinct', 'min:1'], 'expected_fingerprint' => ['required', 'string', 'size:64'], 'physically_prepared' => ['required', 'accepted']]);

        return $this->idempotent($request, 'event:'.$event.':preparation:confirm-items', $data, fn () => app(\App\Services\Inventory\EventPreparationConfirmation::class)->confirm($event, $data['requirement_ids'], $data['expected_fingerprint'], $request->user()));
    }

    public function startPreparation(Request $request, int $event)
    {
        return $this->idempotent($request, 'event:'.$event.':preparation:start', [], fn () => app(EventPreparationService::class)->transition($event, false, $request->user()->id));
    }

    public function completePreparation(Request $request, int $event)
    {
        return $this->idempotent($request, 'event:'.$event.':preparation:complete', [], fn () => app(EventPreparationService::class)->transition($event, true, $request->user()->id));
    }

    public function createPicking(Request $request, int $event)
    {
        $data = $request->validate(['warehouse_location_id' => ['required', 'integer', 'exists:inventory_locations,id']]);

        return $this->idempotent($request, 'event:'.$event.':picking:create', $data, fn () => app(EventPickingService::class)->create($event, $data['warehouse_location_id'], $request->user()->id));
    }

    public function picking(int $event, int $picking)
    {
        return app(EventPickingService::class)->show($event, $picking);
    }

    public function confirmPickingItem(Request $request, int $event, int $picking, int $item)
    {
        $data = $request->validate(['quantity_picked' => ['required', 'numeric', 'gt:0', 'decimal:0,3']]);

        return $this->idempotent($request, 'event:'.$event.':picking:'.$picking.':item:'.$item, $data, fn () => app(EventPickingService::class)->confirm($event, $picking, $item, (float) $data['quantity_picked'], $request->user()->id));
    }

    public function completePicking(Request $request, int $event, int $picking)
    {
        return $this->idempotent($request, 'event:'.$event.':picking:'.$picking.':complete', [], fn () => app(EventPickingService::class)->complete($event, $picking, $request->user()->id));
    }

    public function dispatches(int $event)
    {
        InventoryData::get('events', $event);

        return ['dispatches' => DB::table('event_dispatches')->where('event_id', $event)->get()->toArray()];
    }

    public function createDispatch(Request $request, int $event)
    {
        $data = $request->validate(['picking_id' => ['required', 'integer', 'exists:event_pickings,id'], 'technician_id' => ['required', 'integer', 'exists:users,id'], 'notes' => ['nullable', 'string', 'max:2000']]);

        return $this->idempotent($request, 'event:'.$event.':dispatch:create', $data, fn () => app(EventDispatchService::class)->create($event, $data, $request->user()->id));
    }

    public function dispatch(int $dispatch)
    {
        return app(EventDispatchService::class)->show($dispatch);
    }

    public function confirmDispatch(Request $request, int $dispatch)
    {
        return $this->idempotent($request, 'dispatch:'.$dispatch.':confirm', [], fn () => app(EventDispatchService::class)->confirm($dispatch, $request->user()->id));
    }

    public function identifyDispatch(Request $request, int $dispatch)
    {
        $data = $request->validate(['expected_version' => ['present', 'nullable', 'integer', 'min:1'], 'items' => ['required', 'array', 'min:1', 'max:500'],
            'items.*' => ['array:dispatch_item_id,serial_numbers'], 'items.*.dispatch_item_id' => ['required', 'integer', 'distinct'],
            'items.*.serial_numbers' => ['required', 'array', 'min:1', 'max:500'], 'items.*.serial_numbers.*' => ['required', 'string', 'max:255', 'distinct']]);

        return $this->idempotent($request, 'dispatch:'.$dispatch.':identify', $data, fn () => app(EventDispatchService::class)->identify($dispatch, $data, $request->user()->id));
    }

    public function technicianDispatch(Request $request, int $event)
    {
        return app(\App\Services\Mobile\MobileDispatchService::class)->forEvent($event, $request->user());
    }

    public function receiveTechnician(Request $request, int $dispatch)
    {
        $owned = app(\App\Services\Mobile\MobileDispatchService::class)->owned($dispatch, $request->user());
        app(\App\Services\Inventory\InventoryAccess::class)->authorize($request->user(), 'mobile.receive');
        if ($owned->version !== null) {
            \Illuminate\Support\Facades\Validator::make(['key' => $request->header('Idempotency-Key')], ['key' => ['required', 'string', 'max:100']])->validate();
            $request->validate(['items.*.received_quantity' => \App\Services\Mobile\MobileContract::quantityRule()]);
        }
        $data = $request->validate(['expected_version' => ['sometimes', 'integer', 'min:1'], 'items' => ['required', 'array', 'min:1', 'max:500'], 'items.*.dispatch_item_id' => ['required', 'integer', 'distinct'], 'items.*' => ['array:dispatch_item_id,received_quantity,status,notes,serial_number'], 'items.*.serial_number' => ['nullable', 'string', 'max:255'], 'items.*.received_quantity' => ['required', 'numeric', 'min:0', 'decimal:0,3'], 'items.*.status' => ['required', 'in:received,missing,damaged,quantity_mismatch'], 'items.*.notes' => ['nullable', 'string', 'max:2000'], 'notes' => ['nullable', 'string', 'max:2000'], 'device_info' => ['nullable', 'string', 'max:2000']]);
        try {
            return $this->idempotent($request, 'technician:'.$dispatch.':receive', $data, fn () => app(TechnicianReceiptService::class)->receive($dispatch, $data, $request->user()->id));
        } catch (\App\Services\Inventory\InventoryException $e) {
            if ($e->errorCode === 'IDEMPOTENCY_KEY_CONFLICT') {
                throw new \App\Services\Inventory\InventoryException($e->getMessage(), $e->errorCode, $e->errors, 409);
            }
            throw $e;
        }
    }

    public function createReturn(Request $request, int $event)
    {
        $rules = ['event_dispatch_id' => ['required', 'integer', 'exists:event_dispatches,id'], 'warehouse_location_id' => ['required', 'integer', 'exists:inventory_locations,id'], 'damaged_location_id' => ['nullable', 'integer', 'exists:inventory_locations,id'], 'returned_by' => ['nullable', 'integer', 'exists:users,id'], 'notes' => ['nullable', 'string', 'max:2000'], 'items' => ['required', 'array', 'min:1'], 'items.*.dispatch_item_id' => ['required', 'integer', 'distinct'], 'items.*' => ['array:dispatch_item_id,quantity_consumed,quantity_returned,quantity_damaged,quantity_lost,notes,serial_number'], 'items.*.serial_number' => ['nullable', 'string', 'max:255'], 'items.*.notes' => ['nullable', 'string', 'max:2000']];
        foreach (['consumed', 'returned', 'damaged', 'lost'] as $field) {
            $rules['items.*.quantity_'.$field] = ['required', 'numeric', 'min:0', 'decimal:0,3'];
        }
        $data = $request->validate($rules);

        return $this->idempotent($request, 'event:'.$event.':return', $data, fn () => app(EventReturnService::class)->create($event, $data, $request->user()->id));
    }

    public function confirmReturn(Request $request, int $return)
    {
        return $this->idempotent($request, 'return:'.$return.':confirm', [], fn () => app(EventReturnService::class)->confirm($return, $request->user()->id));
    }

    private function idempotent(Request $request, string $operation, array $payload, callable $callback): array
    {
        return app(IdempotencyService::class)->run($request->user()->id, $request->header('Idempotency-Key'), $operation, $payload, $callback);
    }
}
