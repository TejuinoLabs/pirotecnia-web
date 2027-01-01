<?php

namespace App\Services\Cashier;

use App\Models\Product;
use App\Models\User;
use App\Services\Admin\AdminMediaService;
use App\Services\Cashier\PosAccess as InventoryAccess;
use App\Services\Commercial\Fixed;
use App\Services\Inventory\AuditService;
use App\Services\Inventory\IdempotencyService;
use App\Services\Inventory\InventoryData as Data;
use App\Services\Inventory\SaleService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/** A cashier owns sales, not the company-wide sales ledger or product prices. */
class CashierService
{
    private function permit(User $actor, string $permission): void
    {
        app(InventoryAccess::class)->authorize($actor, $permission);
    }

    public function locations(User $actor, bool $includeNavigation = true)
    {
        $key = $includeNavigation ? app(\App\Services\Authorization\NavigationContext::class)->key($actor) : null;
        $contextLocation = str_starts_with($key ?? '', 'sale_location:') ? (int) substr($key, 14) : null;
        if (app(PosAccess::class)->scoped($actor)) {
            return DB::table('inventory_locations')->whereIn('id', app(PosAccess::class)->ids($actor, 'sales.record_own'))->when($contextLocation, fn ($q) => $q->where('id', $contextLocation));
        }
        $administrator = app(\App\Services\Authorization\AuthorizationService::class)->allows($actor, 'sales.locations.all');

        return DB::table('inventory_locations')->where('active', true)->whereIn('type', ['warehouse', 'stand'])->when($contextLocation, fn ($q) => $q->where('id', $contextLocation))
            ->when(! $administrator, fn ($q) => $q->whereIn('id', DB::table('authorization_scopes')->where('user_id', $actor->id)->where('kind', 'sale_location')->select('resource_id')));
    }

    private function location(User $actor, int $id, bool $lock = false): void
    {
        $q = $this->locations($actor)->where('id', $id);
        abort_unless(($lock ? $q->lockForUpdate() : $q)->first(), 404);
    }

    /** DB DECIMAL is a string on production MySQL; SQLite returns numeric scalars. */
    private function decimal(mixed $value, int $scale = 2): string
    {
        return is_float($value) ? number_format($value, $scale, '.', '') : (string) $value;
    }

    public function context(User $actor, array $input = [], ?int $exactRoot = null): array
    {
        $this->permit($actor, 'sales.record_own');
        $this->permit($actor, 'prices.view');
        $f = Validator::make($input, ['record_miss' => ['sometimes', 'boolean'], 'client_type_id' => ['nullable', 'integer', 'exists:client_types,id'], 'q' => ['nullable', 'string', 'max:255'], 'category_id' => ['nullable', 'integer', 'exists:categories,id'], 'group' => ['nullable', 'in:all,toy,event,unclassified'], 'page' => ['nullable', 'integer', 'min:1'], 'location_id' => ['nullable', 'integer']])->validate();
        $locations = $this->locations($actor)->orderBy('name')->get(['id', 'name']);
        $location = isset($f['location_id']) ? (int) $f['location_id'] : ($locations->count() === 1 ? $locations->first()->id : null);
        if ($location !== null) {
            $this->location($actor, $location);
        }
        if (app(\App\Services\Products\ProductCatalogGrouping::class)->ready()) {
            return app(\App\Services\Products\ProductPresentationCatalog::class)->cashier($actor, $f, $locations, $location, $exactRoot);
        }
        // Browse the catalog before choosing a location; choosing one is required to sell.
        $query = Product::where('active', true)->when($exactRoot, fn ($q) => $q->whereKey($exactRoot))
            ->when($f['category_id'] ?? null, fn ($q, $id) => $q->where('category_id', $id))
            ->when(($f['group'] ?? 'all') !== 'all', fn ($q) => $q->where('sales_group', $f['group']));
        $query = app(\App\Services\Products\ProductSearch::class)->apply($query, $f['q'] ?? '', false, ! empty($f['record_miss']));
        $stockByProduct = [];
        if ($location !== null) {
            $catalog = (clone $query)->get();
            app(\App\Services\Inventory\ProductMatcherService::class)->loadAttributes($catalog);
            $context = app(\App\Services\Inventory\InventoryAvailabilityService::class)->context($location, null, null, $catalog->pluck('id'), false);
            foreach ($catalog as $p) {
                $stock = app(\App\Services\Inventory\InventoryAvailabilityService::class)->stock($p, $location, demandProjection: [], context: $context);
                $stockByProduct[$p->id] = $stock;
            }
        }
        $openStock = $location && \Illuminate\Support\Facades\Schema::hasTable('pos_open_stock') ? DB::table('pos_open_stock')->where('location_id', $location)->pluck('quantity', 'product_id') : collect();
        $products = $query
            ->orderByRaw("CASE sales_group WHEN 'toy' THEN 0 WHEN 'event' THEN 1 ELSE 2 END")
            ->orderBy('name')->orderBy('id')->paginate(50)->through(function ($p) use ($stockByProduct, $location, $openStock) {
                $stock = $stockByProduct[$p->id] ?? null;
                $reasons = [];
                if ($location === null) {
                    $reasons[] = 'Selecciona un punto de venta para agregar este producto.';
                }
                if (! $p->is_sellable) {
                    $reasons[] = 'El producto no está marcado como vendible.';
                }
                if ($p->tracks_individual_assets) {
                    $reasons[] = 'Este artículo requiere el procedimiento de activos individuales.';
                }
                $offers = app(ProductPresentationService::class)->offers($p);

                return ['id' => $p->id, 'name' => $p->display_name, 'variant' => $p->caliber, 'unit' => $p->unit,
                    'open_stock' => (float) ($openStock[$p->id] ?? 0), 'open_unit_name' => $p->open_unit_name, 'price_options' => $offers, 'inventory_pack_size' => (int) $p->inventory_pack_size,
                    'sales_group' => $p->sales_group, 'unit_price' => $this->decimal($p->sale_price ?? 0),
                    'image_url' => app(AdminMediaService::class)->presentForPos($p->image_url, $p->id),
                    'physical_stock' => $stock['physical_stock'] ?? null, 'available_stock' => $stock['available_stock'] ?? null, 'allows_unrecorded_stock' => true,
                    'can_sell' => ! $reasons, 'sale_blockers' => $reasons, 'location_id' => $location,
                    'status_label' => $location === null ? 'Selecciona el punto de venta; no se requiere stock registrado para comenzar.' : (! $p->tracks_inventory ? 'Venta sin control de existencias.' : 'Físico registrado: '.$stock['physical_stock'].' '.$p->unit.' · Libre: '.$stock['available_stock'].' '.$p->unit.' · Puedes vender; el faltante registrado quedará pendiente de conciliación.')];
            });

        return ['locations' => $locations, 'selected_location_id' => $location, 'products' => $products,
            'location_notice' => $locations->isEmpty() ? 'Tu usuario no tiene puntos de venta activos autorizados. Un administrador debe asignarlos en Roles y permisos → Usuarios → Puntos de venta.' : ($location === null ? 'Selecciona un punto de venta para comenzar. Los productos ya están visibles y no requieren stock registrado.' : null),
            'categories' => DB::table('categories')->orderBy('name')->get(['id', 'name']), 'can_configure_products' => app(InventoryAccess::class)->allows($actor, 'products.manage'), 'can_capture_products' => app(InventoryAccess::class)->allows($actor, 'products.manage') || app(InventoryAccess::class)->allows($actor, 'sales.catalog.capture'), 'capture_product_roles' => (app(InventoryAccess::class)->allows($actor, 'products.manage') || app(InventoryAccess::class)->allows($actor, 'sales.catalog.capture')) ? DB::table('product_roles')->orderBy('name')->get(['id', 'name']) : [],
            'empty_reason' => 'No hay productos activos para este filtro. El catálogo no requiere existencias registradas.'];
    }

    public function index(User $actor, array $input = []): array
    {
        $access = app(PosAccess::class);
        $companyIds = $access->scoped($actor) ? $access->ids($actor, 'sales.view') : [];
        $ownIds = $access->scoped($actor) ? $access->ids($actor, 'sales.view_own') : ($access->allows($actor, 'sales.view_own') ? $this->locations($actor)->pluck('id')->all() : []);
        abort_unless($companyIds || $ownIds, 403);
        $f = Validator::make($input, ['page' => ['nullable', 'integer', 'min:1'], 'from' => ['nullable', 'date_format:Y-m-d'], 'to' => ['nullable', 'date_format:Y-m-d'], 'status' => ['nullable', 'in:completed,cancelled']])->validate();
        $query = DB::table('sales')->where(fn ($q) => $q->whereIn('warehouse_location_id', $companyIds)->orWhere(fn ($q) => $q->where('created_by', $actor->id)->whereIn('warehouse_location_id', $ownIds)))
            ->whereIn('id', DB::table('cashier_receipts')->select('sale_id'));
        if ($f['from'] ?? null) {
            $query->where('date', '>=', $f['from']);
        }
        if ($f['to'] ?? null) {
            $query->where('date', '<=', $f['to']);
        }
        if ($f['status'] ?? null) {
            $query->where('status', $f['status']);
        }
        $receipts = DB::table('cashier_receipts')->whereIn('sale_id', (clone $query)->where('status', 'completed')->select('id'));

        $seasonReceived = 0;
        if (($f['status'] ?? 'completed') === 'completed') {
            $seasonRows = DB::table('pos_checkouts as p')->join('pos_drafts as d', 'd.id', '=', 'p.draft_id')->whereNull('p.cash_sale_id')->where(fn ($q) => $q->whereIn('p.location_id', $companyIds)->orWhere(fn ($q) => $q->where('p.owner_id', $actor->id)->whereIn('p.location_id', $ownIds)));
            if (! empty($f['from'])) {
                $seasonRows->where('d.sale_date', '>=', $f['from']);
            }
            if (! empty($f['to'])) {
                $seasonRows->where('d.sale_date', '<=', $f['to']);
            }
            foreach ($seasonRows->cursor() as $row) {
                $snapshot = json_decode(\Illuminate\Support\Facades\Crypt::decryptString($row->receipt), true, flags: JSON_THROW_ON_ERROR);
                $seasonReceived += (int) $snapshot['amount_cents'];
            }
        }

        return ['sales' => $query->orderByDesc('id')->paginate(15), 'received_cents' => (int) $receipts->sum('amount_cents') + $seasonReceived];
    }

    public function show(User $actor, int $id): array
    {
        $sale = Data::get('sales', $id);
        if (\Illuminate\Support\Facades\Schema::hasColumn('pos_drafts', 'is_account')) {
            $account = DB::table('pos_drafts')->where('sale_id', $id)->where('is_account', true)->first();
            if ($account && app(PosAccountAccess::class)->allows($actor, $account)) {
                return $this->present($id);
            }
        }
        if (app(PosAccess::class)->scoped($actor) && app(PosAccess::class)->at($actor, 'sales.view', $sale->warehouse_location_id)) {
            return $this->present($id);
        }
        $this->permit($actor, 'sales.view_own');
        abort_unless($sale->created_by === $actor->id, 404);
        if (app(PosAccess::class)->scoped($actor)) {
            abort_unless(app(PosAccess::class)->at($actor, 'sales.view_own', $sale->warehouse_location_id), 403);
        } else {
            $this->location($actor, $sale->warehouse_location_id);
        }

        return $this->present($id);
    }

    public function showForSales(User $actor, int $id): array
    {
        $this->permit($actor, 'sales.view');
        $sale = Data::get('sales', $id);
        abort_unless(app(PosAccess::class)->at($actor, 'sales.view', $sale->warehouse_location_id), 403);

        return $this->present($id);
    }

    private function present(int $id): array
    {
        $receipt = DB::table('cashier_receipts')->where('sale_id', $id)->first();
        abort_unless($receipt, 404);

        $sale = app(SaleService::class)->show($id);
        foreach ($sale['items'] as $item) {
            if ($item->reference_unit_price !== null) {
                $item->reference_unit_price = Fixed::money(Fixed::parse($this->decimal($item->reference_unit_price)));
            }
        }

        $snapshot = app(PosSaleReceivableService::class)->receipt($id, Data::json($receipt->receipt));
        $sale['items'] = $snapshot['items'] ?? $sale['items'];

        return $sale + ['receipt' => $snapshot,
            'cancellation_requests' => DB::table('sale_cancellation_requests')->where('sale_id', $id)->orderByDesc('id')->get()];
    }

    public function create(User $actor, array $input, array $discounts = [], ?object $onlinePayment = null): array
    {
        $input = PosPriceTier::normalizeItems($input);
        $this->permit($actor, 'sales.record_own');
        $this->permit($actor, 'prices.view');
        $data = Validator::make($input, ['promotion_code' => ['nullable', 'string', 'max:40'], 'request_id' => ['required', 'uuid'], 'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.now(config('mobile.event_timezone'))->toDateString()],
            'customer_id' => ['nullable', 'integer', 'exists:clients,id'], 'client_type_id' => ['nullable', 'integer', 'exists:client_types,id'], 'client_name' => ['required', 'string', 'max:255'], 'client_address' => ['nullable', 'string', 'max:255'], 'client_phone' => ['nullable', 'string', 'max:100'], 'client_permit' => ['nullable', 'string', 'max:100'], 'warehouse_location_id' => ['required', 'integer'], 'notes' => ['nullable', 'string', 'max:2000'],
            'total_weight_kg' => ['nullable', 'string', 'regex:/^\d{1,5}(?:\.\d{1,3})?$/D'],
            'shipping_cost' => ['sometimes', 'string', 'regex:/^\d{1,9}(?:\.\d{1,2})?$/D'], 'physical_stock_confirmed' => ['sometimes', 'boolean'], 'method' => ['required', 'in:cash,transfer,mixed,multiple,card,mercadopago,pending'], 'transfer_received_cents' => ['sometimes', 'integer', 'min:0', 'max:999999999999'], 'transfer_reference' => ['nullable', 'string', 'max:255'], 'cash_received_cents' => ['sometimes', 'integer', 'min:0', 'max:999999999999'], 'expected_total_cents' => ['nullable', 'integer', 'min:0'], 'items' => ['required', 'array', 'min:1', 'max:50'],
            'card_received_cents' => ['sometimes', 'integer', 'min:0', 'max:999999999999'], 'card_reference' => ['nullable', 'string', 'max:150'], 'card_payment_confirmed' => ['sometimes', 'boolean'],
            'items.*' => ['required', 'array:product_id,quantity,price_tier,entered_price,presentation_id,unit_weight_kg,price_override,expected_unit_price'], 'items.*.product_id' => ['required', 'integer'], 'items.*.price_tier' => ['sometimes', 'in:unit,package,wholesale_package,distributor'], 'items.*.presentation_id' => ['sometimes', 'integer', 'exists:product_presentations,id'], 'items.*.entered_price' => ['sometimes', 'string', 'regex:/^\d{1,9}(?:\.\d{1,2})?$/D'], 'items.*.price_override' => ['sometimes', 'boolean'], 'items.*.expected_unit_price' => ['sometimes', 'string', 'regex:/^\d{1,9}(?:\.\d{1,2})?$/D'], 'items.*.unit_weight_kg' => ['nullable', 'string', 'regex:/^\d{1,5}(?:\.\d{1,3})?$/D'], 'items.*.quantity' => ['required', 'string', 'regex:/^\d{1,6}(?:\.\d{1,3})?$/D'],
            'discount' => ['prohibited'], 'tax' => ['prohibited'], 'total' => ['prohibited'], 'created_by' => ['prohibited']])->validate();
        $manualCard = in_array($data['method'], ['multiple', 'card'], true);
        Data::assert($manualCard || (int) ($data['card_received_cents'] ?? 0) === 0, 'Selecciona pagos múltiples para registrar tarjeta externa.');
        Data::assert(! $manualCard || ! $onlinePayment, 'Consulta el pago electrónico activo antes de registrar otro cobro.');
        $deferred = $data['method'] === 'pending';
        if ($deferred) {
            abort_unless(app(PosSaleReceivableService::class)->available(), 503, 'Falta habilitar las cuentas por cobrar del POS.');
            Data::assert(! $onlinePayment, 'El pedido tiene un pago electrónico; revisa su resultado antes de confirmar.');
            Data::assert(trim($data['client_name']) !== '' && trim($data['client_address'] ?? '') !== '' && trim($data['client_phone'] ?? '') !== '', 'Captura nombre, teléfono y dirección para el envío pendiente de pago.');
            Data::assert(($data['cash_received_cents'] ?? 0) === 0 && ($data['transfer_received_cents'] ?? 0) === 0, 'Una venta pendiente de pago no admite dinero recibido.');
        }
        $posQr = $onlinePayment && ($onlinePayment->source_type ?? null) === 'pos';
        if ($posQr) {
            Data::assert($onlinePayment->status === 'approved' && $onlinePayment->verified_at, 'El pago QR no está verificado.');
            $data['method'] = ($onlinePayment->cash_due_cents || $onlinePayment->transfer_due_cents) ? 'mixed' : 'mercadopago';
        }
        Data::assert($data['method'] !== 'mercadopago' || ($onlinePayment && $onlinePayment->status === 'approved' && $onlinePayment->verified_at), 'El pago de Mercado Pago requiere confirmación del proveedor.');
        $this->location($actor, $data['warehouse_location_id']);
        if (app(PosAccess::class)->scoped($actor)) {
            Data::assert(array_key_exists('cash_received_cents', $data), 'Indica el efectivo recibido, incluso cuando sea cero.');
        }
        if (app(PosAccess::class)->scoped($actor) && ! empty($data['customer_id'])) {
            $customer = app(PosCustomerService::class)->customer($actor, $data['customer_id']);
            Data::assert((int) $customer->client_type_id === (int) ($data['client_type_id'] ?? 0), 'Usa el tipo de cliente registrado; una tarifa diferente requiere actualizar su perfil autorizado.');
        }
        if (app(PosAccess::class)->scoped($actor)) {
            app(PosAccess::class)->authorize($actor, 'sales.record_own');
        }

        $manualDiscountCents = array_sum($discounts);
        if (array_sum($discounts) > 0) {
            app(PosDiscountService::class)->authorize($actor);
        }

        return app(IdempotencyService::class)->run($actor->id, $data['request_id'], 'cashier:sale', array_sum($discounts) > 0 ? $data + ['authorized_discounts' => $discounts] : $data, function () use ($actor, $data, $discounts, $manualDiscountCents, $onlinePayment, $posQr, $manualCard) {
            $this->location($actor, $data['warehouse_location_id'], true);
            $products = Product::whereIn('id', array_column($data['items'], 'product_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $items = [];
            $total = 0;
            $seen = [];
            $weights = [];
            $priceChanges = [];
            $priceContexts = [];
            foreach ($data['items'] as $index => $line) {
                $p = $products[$line['product_id']] ?? null;
                Data::assert($p && $p->active && $p->is_sellable && ! $p->tracks_individual_assets, 'El artículo necesita otro procedimiento autorizado o no está disponible.');
                $quantity = Fixed::parse($line['quantity'], 3);
                Data::assert((int) $p->inventory_pack_size <= 1 || $quantity % 1000 === 0, 'Las presentaciones de paquetes se venden en cantidades enteras.');
                $tier = $line['price_tier'] ?? 'unit';
                Data::assert($tier === 'unit' || \Illuminate\Support\Facades\Schema::hasTable('pos_open_stock'), 'Activa la migración de presentaciones para vender Paquete, Paquete mayoreo o Distribuidor.', 'PRESENTATIONS_SETUP_REQUIRED');
                $pair = $p->id.':'.$tier;
                Data::assert(! isset($seen[$pair]), 'Combina las cantidades de la misma presentación en una sola partida.');
                $seen[$pair] = true;
                $weights[$pair] = $line['unit_weight_kg'] ?? null;
                $offer = app(PosPriceService::class)->offer($p, isset($line['presentation_id']) ? (int) $line['presentation_id'] : null, $tier, isset($data['client_type_id']) ? (int) $data['client_type_id'] : null);
                $price = Fixed::parse($offer['unit_price']);
                $oldPrice = Fixed::money($price);
                if ($line['price_override'] ?? false) {
                    abort_unless((! app(PosAccess::class)->scoped($actor) && app(InventoryAccess::class)->allows($actor, 'products.manage')) || app(InventoryAccess::class)->allows($actor, 'sales.price.override'), 403);
                    Data::assert(isset($line['entered_price'], $line['expected_unit_price']) && Fixed::parse($line['expected_unit_price']) === $price, 'El precio del catálogo cambió. Revisa la presentación antes de continuar.', 'PRICE_CHANGED');
                    $price = Fixed::parse($line['entered_price']);
                } elseif ($price <= 0) {
                    if (app(PosAccess::class)->scoped($actor)) {
                        app(PosAccess::class)->authorize($actor, 'sales.price.capture');
                    }
                    Data::assert(isset($line['entered_price']), 'Resuelve el precio pendiente de la presentación antes de confirmar.', 'PRICE_REQUIRED');
                    $price = Fixed::parse($line['entered_price']);
                } elseif (isset($line['entered_price'])) {
                    Data::assert(false, 'Esta presentación ya tiene un precio configurado. Actualiza el catálogo y revisa la venta.', 'PRICE_CHANGED');
                }
                if (isset($line['entered_price'])) {
                    if ($price === 0) {
                        if (app(PosAccess::class)->scoped($actor)) {
                            app(PosAccess::class)->authorize($actor, 'sales.bonus');
                        }
                        abort_unless((! app(PosAccess::class)->scoped($actor) && app(InventoryAccess::class)->allows($actor, 'products.manage')) || app(InventoryAccess::class)->allows($actor, 'sales.price.override'), 403, 'El precio en cero requiere autorización.');
                    }
                    $priceChanges[] = ['product_id' => $p->id, 'presentation_id' => $offer['presentation_id'] ?? null, 'price_tier' => $tier, 'previous_price' => $oldPrice, 'unit_price' => Fixed::money($price), 'quantity' => $line['quantity'], 'type' => 'sale_only'];
                }
                if ($price === 0) {
                    abort_unless((! app(PosAccess::class)->scoped($actor) && app(InventoryAccess::class)->allows($actor, 'products.manage')) || app(InventoryAccess::class)->allows($actor, 'sales.price.override'), 403, 'El precio en cero requiere autorización.');
                }
                Data::assert($quantity > 0 && $price >= 0, 'Se necesita cantidad y precio autorizado.');
                $priceContexts[$p->id.':'.$tier] = ['reference_unit_price' => $oldPrice, 'price_origin' => isset($line['entered_price']) ? 'manual' : 'configured'];
                $lineGross = Fixed::line($quantity, $price);
                Data::assert(($discounts[$index] ?? 0) >= 0 && ($discounts[$index] ?? 0) <= $lineGross, 'Descuento fuera de rango.');
                $priceContexts[$p->id.':'.$tier]['discount_cents'] = $discounts[$index] ?? 0;
                $total += $lineGross - ($discounts[$index] ?? 0);
                $items[] = ['product_id' => $p->id, 'quantity' => Fixed::quantity($quantity), 'unit_price' => Fixed::money($price), 'price_tier' => $tier, ...(isset($offer['presentation_id']) ? ['presentation_id' => $offer['presentation_id']] : [])];
            }
            $engine = app(\App\Services\Promotions\PromotionEligibilityService::class);
            [$promotionChannel, $promotionIdentity] = $engine->channel($data['request_id']);
            $promotionIdentity ??= app(\App\Services\Promotions\CustomerIdentityResolver::class)->forClient($data['customer_id'] ?? null);
            $promotionItems = array_map(fn ($line, $index) => $line + ['manual_discount_cents' => $discounts[$index] ?? 0], $items, array_keys($items));
            $promotionResult = $engine->evaluate($engine->lines($promotionItems), $promotionIdentity, $promotionChannel, $data['promotion_code'] ?? $engine->requestCode($data['request_id']), lock: true, manualDiscount: array_sum($discounts) > 0);
            foreach ($items as $index => $line) {
                $discounts[$index] = ($discounts[$index] ?? 0) + ($promotionResult['lines'][$index] ?? 0);
                $priceContexts[$line['product_id'].':'.$line['price_tier']]['discount_cents'] = $discounts[$index];
            }
            $total -= $promotionResult['discount_cents'];
            $shipping = Fixed::parse($data['shipping_cost'] ?? '0.00');
            $total += $shipping;
            // A visual quote is not authority to set prices; reject a changed quote before charging.
            if (isset($data['expected_total_cents'])) {
                Data::assert($total === (int) $data['expected_total_cents'], 'El precio cambió. Busca de nuevo, quita y vuelve a agregar los artículos antes de confirmar. No se registró el cobro.', 'PRICE_CHANGED');
            }
            $allocation = $manualCard ? app(SalePaymentAllocation::class)->receipt($data + ['cash_received_cents' => 0, 'transfer_received_cents' => 0, 'card_received_cents' => 0], $total) : null;
            Data::assert($data['method'] !== 'card' || ($allocation['card_cents'] === $total && $allocation['cash_received_cents'] === 0 && $allocation['transfer_received_cents'] === 0), 'El pago solo con tarjeta no admite otros importes.');
            $cash = (int) ($data['cash_received_cents'] ?? ($data['method'] === 'cash' ? $total : 0));
            $transfer = (int) ($data['transfer_received_cents'] ?? 0);
            Data::assert($data['method'] !== 'cash' || $transfer === 0, 'El cobro en efectivo no admite transferencia oculta.');
            Data::assert($data['method'] !== 'transfer' || $cash === 0, 'La transferencia no admite efectivo oculto.');
            Data::assert($data['method'] !== 'mixed' || $posQr || ($cash > 0 && $transfer > 0), 'Identifica ambos importes del pago mixto.');
            if ($posQr) {
                Data::assert((int) $onlinePayment->total_cents === $total && (int) $onlinePayment->amount_cents + (int) $onlinePayment->cash_due_cents + (int) $onlinePayment->transfer_due_cents === $total && $cash >= (int) $onlinePayment->cash_due_cents && ((int) $onlinePayment->cash_due_cents > 0 || $cash === 0) && $transfer === (int) $onlinePayment->transfer_due_cents && (! $transfer || ($data['transfer_reference'] ?? null) === $onlinePayment->transfer_reference), 'Los componentes del pago QR no coinciden con la venta.');
            } elseif ($data['method'] === 'mercadopago') {
                Data::assert((int) $onlinePayment->amount_cents === $total && $cash === 0 && $transfer === 0, 'El pedido pagado no coincide o intenta registrar otro cobro.');
            }
            Data::assert($manualCard || $data['method'] === 'pending' || $posQr || $data['method'] === 'mercadopago' || ($transfer <= $total && $cash + $transfer >= $total), 'El dinero recibido no cubre el total o la transferencia lo excede.', 'CASH_INSUFFICIENT');
            if (app(PosAccess::class)->scoped($actor)) {
                if (! empty($data['client_type_id']) && empty($data['customer_id']) && (int) $data['client_type_id'] !== (int) app(PosPriceService::class)->defaultClientTypeId()) {
                    app(PosAccess::class)->authorize($actor, 'sales.customer_type.change');
                }
            }
            $saved = app(SaleService::class)->save(['customer_id' => $data['customer_id'] ?? null, 'client_type_id' => $data['client_type_id'] ?? null, 'date' => $data['date'], 'client_name' => $data['client_name'], 'client_address' => $data['client_address'] ?? null, 'client_phone' => $data['client_phone'] ?? '', 'warehouse_location_id' => $data['warehouse_location_id'], 'status' => 'completed', 'discount' => Fixed::money(array_sum($discounts)), 'tax' => '0.00', 'shipping_cost' => Fixed::money($shipping), 'notes' => $data['notes'] ?? null, 'items' => $items], $actor->id, allowUnrecordedStock: true);
            app(\App\Services\Promotions\PromotionRedemptionService::class)->confirm($saved['sale']['id'], $promotionResult, $promotionIdentity, $promotionChannel);
            $type = isset($data['client_type_id']) ? DB::table('client_types')->where('id', $data['client_type_id'])->first() : null;
            foreach ($saved['items'] as $item) {
                $item = (array) $item;
                DB::table('operational_sale_items')->where('id', $item['id'])->update(['client_type_id' => $type?->id, 'client_type_name' => $type?->name] + $priceContexts[$item['product_id'].':'.($item['price_tier'] ?? 'unit')]);
            }
            $saved = app(SaleService::class)->show($saved['sale']['id']);
            $hasShortage = collect($saved['stock_reconciliation'])->contains(fn ($row) => $row->status === 'pending');
            if ($hasShortage && ($data['physical_stock_confirmed'] ?? false)) {
                app(AuditService::class)->record($actor->id, 'pos_physical_stock_confirmed', 'sale', $saved['sale']['id'], ['location_id' => $data['warehouse_location_id'], 'request_id' => $data['request_id'], 'confirmed' => true]);
            }
            foreach ($priceChanges as $change) {
                app(AuditService::class)->record($actor->id, 'pos_price_entered', 'product', $change['product_id'], $change + ['sale_id' => $saved['sale']['id'], 'location_id' => $data['warehouse_location_id'], 'request_id' => $data['request_id']]);
            }
            $receiptItems = array_map(function ($line) use ($weights) {
                $line = (array) $line;
                if ($line['reference_unit_price'] !== null) {
                    $line['reference_unit_price'] = Fixed::money(Fixed::parse($this->decimal($line['reference_unit_price'])));
                }
                $weight = $weights[$line['product_id'].':'.($line['price_tier'] ?? 'unit')] ?? null;
                $line['gross_subtotal'] = $line['subtotal'];
                $line['subtotal'] = Fixed::money(Fixed::line(Fixed::parse($this->decimal($line['quantity'], 3), 3), Fixed::parse($this->decimal($line['unit_price']))) - (int) $line['discount_cents']);
                $line['unit_weight_kg'] = $weight === null ? null : Fixed::quantity(Fixed::parse($weight, 3));
                $line['total_weight_kg'] = $weight === null ? null : Fixed::quantity(intdiv(Fixed::parse((string) $line['quantity'], 3) * Fixed::parse($weight, 3) + 500, 1000));

                return $line;
            }, $saved['items']);
            $receipt = [...(array_key_exists('total_weight_kg', $data) ? ['total_weight_kg' => $data['total_weight_kg'] === null ? null : Fixed::quantity(Fixed::parse($data['total_weight_kg'], 3))] : []), 'other_cents' => $posQr ? (int) $onlinePayment->amount_cents : ($data['method'] === 'mercadopago' ? $total : 0), 'online_payment_reference' => $onlinePayment?->uuid, 'shipping_cents' => $shipping, 'folio' => 'CAJ-'.str_pad((string) $saved['sale']['id'], 8, '0', STR_PAD_LEFT), 'sale_id' => $saved['sale']['id'], 'discount_cents' => array_sum($discounts), 'manual_discount_cents' => $manualDiscountCents, 'discount_authorized_by' => $manualDiscountCents > 0 ? app(PosAuthorizationService::class)->discountAuthorizer($actor) : null, 'client_type' => $type ? ['id' => $type->id, 'name' => $type->name] : null, 'physical_stock_confirmed' => (bool) ($data['physical_stock_confirmed'] ?? false), 'currency' => 'MXN', 'amount_cents' => $total, 'method' => $data['method'], 'transfer_received_cents' => $transfer, 'transfer_reference' => $data['transfer_reference'] ?? null, 'received_by' => $actor->id, 'received_at' => now()->toIso8601String(), 'items' => $receiptItems, 'customer' => ['id' => $data['customer_id'] ?? null, 'name' => $data['client_name'], 'address' => $data['client_address'] ?? '', 'phone' => $data['client_phone'] ?? '', 'permit' => $data['client_permit'] ?? ''], 'issuer' => config('cashier_receipt.issuer')];
            if (isset($data['cash_received_cents'])) {
                $receipt['cash_received_cents'] = (int) $data['cash_received_cents'];
                $receipt['change_cents'] = $posQr ? $cash - (int) $onlinePayment->cash_due_cents : ($data['method'] === 'mercadopago' ? 0 : $cash + $transfer - $total);
            }
            if ($allocation) {
                $receipt = array_replace($receipt, $allocation);
            }
            if ($posQr) {
                $receipt['payment_channel'] = $onlinePayment->payment_channel ?? 'online';
                $receipt['payment_terminal_id'] = $onlinePayment->terminal_id ?? null;
                $receipt['payment_provider_account_id'] = $onlinePayment->provider_account_id ?? null;
                $receipt['payment_intent_uuid'] = $onlinePayment->uuid;
                $receipt['payment_shift_id'] = $onlinePayment->shift_id;
                $receipt['payment_reference'] = 'MP-'.strtoupper(substr($onlinePayment->uuid, 0, 8));
                $receipt['payment_status'] = 'accredited';
                $receipt['payment_breakdown'] = ['cash_cents' => (int) $onlinePayment->cash_due_cents, 'transfer_cents' => $transfer, 'mercadopago_cents' => (int) $onlinePayment->amount_cents];
            }
            if ($data['method'] === 'pending') {
                Data::assert($total > 0, 'La venta pendiente de pago debe tener un saldo mayor a cero.');
                $receipt = array_replace($receipt, ['total_cents' => $total, 'amount_cents' => 0, 'balance_due_cents' => $total, 'payment_status' => 'pending', 'payment_recorded' => false, 'deferred_delivery_payment' => true, 'cash_received_cents' => 0, 'transfer_received_cents' => 0, 'change_cents' => 0]);
                Data::insert('pos_sale_receivables', ['sale_id' => $saved['sale']['id'], 'total_cents' => $total]);
            }
            Data::insert('cashier_receipts', ['sale_id' => $saved['sale']['id'], 'received_by' => $actor->id, 'amount_cents' => $receipt['amount_cents'], 'method' => $receipt['method'], 'receipt' => $receipt]);
            app(PosShiftService::class)->attach($actor, (int) $data['warehouse_location_id'], 'sale', (int) $saved['sale']['id'], $receipt);
            app(AuditService::class)->record($actor->id, $data['method'] === 'pending' ? 'pos_receivable_created' : 'cashier_cash_received', 'sale', $saved['sale']['id'], ['amount_cents' => $receipt['amount_cents'], 'method' => $data['method'], 'transfer_received_cents' => $transfer, 'cash_received_cents' => $data['cash_received_cents'] ?? null, 'change_cents' => $receipt['change_cents'] ?? null, 'request_id' => $data['request_id']]);

            return $this->present($saved['sale']['id']);
        });
    }

    public function requestStock(User $actor, array $input): array
    {
        $this->permit($actor, 'sales.record_own');
        $location = Validator::make($input, ['location_id' => ['required', 'integer']])->validate();
        $this->location($actor, $location['location_id']);

        return app(\App\Services\Inventory\AdjustmentRequestService::class)->create($actor, $input);
    }

    public function savePrice(User $actor, array $input): array
    {
        $input = PosPriceTier::normalize($input);
        $this->permit($actor, 'sales.record_own');
        $this->permit($actor, 'products.manage');
        $data = Validator::make($input, ['client_type_id' => ['nullable', 'integer', 'exists:client_types,id'], 'request_id' => ['required', 'uuid'], 'location_id' => ['required', 'integer'], 'product_id' => ['required', 'integer'], 'presentation_id' => ['nullable', 'integer'], 'price_tier' => ['required', 'in:unit,package,wholesale_package,distributor'], 'expected_price' => ['required', 'string', 'regex:/^\d{1,9}(?:\.\d{1,2})?$/D'], 'unit_price' => ['required', 'string', 'regex:/^\d{1,9}(?:\.\d{1,2})?$/D']])->validate();
        $this->location($actor, $data['location_id']);
        Data::assert(Fixed::parse($data['unit_price']) > 0, 'Captura un precio mayor a cero.', 'PRICE_REQUIRED');
        Data::assert($data['price_tier'] === 'unit' || \Illuminate\Support\Facades\Schema::hasTable('pos_open_stock'), 'Activa la migración de presentaciones para guardar esa tarifa.', 'PRESENTATIONS_SETUP_REQUIRED');

        return app(IdempotencyService::class)->run($actor->id, $data['request_id'], 'cashier:catalog-price', $data, function () use ($actor, $data) {
            $this->location($actor, $data['location_id'], true);
            $product = Product::whereKey($data['product_id'])->lockForUpdate()->firstOrFail();
            Data::assert($product->active && $product->is_sellable && ! $product->tracks_individual_assets, 'La presentación requiere otro procedimiento autorizado.');
            if (isset($data['client_type_id'])) {
                $saved = app(PosPriceService::class)->saveMissing($product, (int) $data['client_type_id'], $data);
                app(AuditService::class)->record($actor->id, 'pos_type_price_saved', 'product', $product->id, $saved + ['request_id' => $data['request_id']]);

                return $saved;
            }
            $offer = app(\App\Services\Products\ProductPresentationCatalog::class)->offer($product, $data['presentation_id'] ?? null, $data['price_tier']);
            Data::assert(Fixed::parse($data['expected_price']) === Fixed::parse($offer['unit_price']), 'El precio cambió. Actualiza el catálogo antes de guardarlo.', 'PRICE_CHANGED');
            $field = $data['price_tier'] === 'unit' ? 'sale_price' : 'price_'.$data['price_tier'];
            app(\App\Services\Inventory\ProductCatalogService::class)->save([$field => $data['unit_price']], $actor->id, $product->id);
            app(AuditService::class)->record($actor->id, 'pos_catalog_price_saved', 'product', $product->id, ['presentation_id' => $offer['presentation_id'] ?? null, 'price_tier' => $data['price_tier'], 'previous_price' => $offer['unit_price'], 'unit_price' => $data['unit_price'], 'type' => 'catalog', 'location_id' => $data['location_id'], 'request_id' => $data['request_id']]);

            return ['product_id' => $product->id, 'presentation_id' => $offer['presentation_id'] ?? null, 'price_tier' => $data['price_tier'], 'unit_price' => $data['unit_price']];
        });
    }

    public function requestCancellation(User $actor, int $id, array $input): array
    {
        $this->permit($actor, 'sales.cancel.request');
        $this->show($actor, $id);
        $data = Validator::make($input, ['request_id' => ['required', 'uuid'], 'reason' => ['required', 'string', 'min:5', 'max:2000']])->validate();

        return DB::transaction(function () use ($actor, $id, $data) {
            DB::table('users')->where('id', $actor->id)->lockForUpdate()->first();
            $sale = Data::get('sales', $id, true);
            $existing = DB::table('sale_cancellation_requests')->where('requested_by', $actor->id)->where('request_id', $data['request_id'])->lockForUpdate()->first();
            if ($existing) {
                Data::assert($existing->sale_id === $id && $existing->reason === $data['reason'], 'La solicitud ya tiene otro contenido.', 'IDEMPOTENCY_KEY_CONFLICT');

                return (array) $existing;
            }
            Data::assert($sale->status === 'completed', 'La venta ya no admite solicitar cancelación.');
            Data::assert(! DB::table('sale_cancellation_requests')->where('sale_id', $id)->where('status', 'pending')->exists(), 'Ya hay una solicitud pendiente.');
            $key = Data::insert('sale_cancellation_requests', ['sale_id' => $id, 'requested_by' => $actor->id, 'request_id' => $data['request_id'], 'reason' => $data['reason']]);
            app(AuditService::class)->record($actor->id, 'sale_cancellation_requested', 'sale', $id, ['request_id' => $key, 'reason' => $data['reason']]);

            return (array) Data::get('sale_cancellation_requests', $key);
        }, 3);
    }

    public function requests(User $actor): array
    {
        $this->permit($actor, 'sales.cancel.approve');
        $q = DB::table('sale_cancellation_requests as r')->join('sales as s', 's.id', '=', 'r.sale_id');
        if (app(PosAccess::class)->scoped($actor)) {
            $q->whereIn('s.warehouse_location_id', app(PosAccess::class)->ids($actor, 'sales.cancel.approve'));
        } elseif (! app(InventoryAccess::class)->allows($actor, 'sales.manage')) {
            $q->whereIn('s.warehouse_location_id', $this->locations($actor)->select('id'));
        }

        return $q->orderByDesc('r.id')->paginate(15, ['r.*', 's.client_name', 's.date', 's.total'])->toArray();
    }

    public function decide(User $actor, int $id, string $action, string $reason): array
    {
        $this->permit($actor, 'sales.cancel.approve');
        Data::assert(in_array($action, ['approve', 'reject']) && mb_strlen(trim($reason)) >= 5 && mb_strlen($reason) <= 2000, 'Explica la decisión.');
        $hint = Data::get('sale_cancellation_requests', $id);

        return DB::transaction(function () use ($actor, $id, $action, $reason, $hint) {
            $sale = Data::get('sales', $hint->sale_id, true);
            $request = Data::get('sale_cancellation_requests', $id, true);
            if (app(PosAccess::class)->scoped($actor)) {
                abort_unless(app(PosAccess::class)->at($actor, 'sales.cancel.approve', $sale->warehouse_location_id), 403);
            } elseif (! app(InventoryAccess::class)->allows($actor, 'sales.manage')) {
                $this->location($actor, $sale->warehouse_location_id, true);
            }
            // Multiple roles do not remove independent review.
            abort_if($request->requested_by === $actor->id || $sale->created_by === $actor->id, 403, 'La cancelación requiere otra persona autorizada.');
            if ($request->status !== 'pending') {
                return (array) $request;
            }
            Data::assert($sale->status === 'completed', 'La venta cambió; revisa su estado.');
            Data::update('sale_cancellation_requests', $id, ['status' => $action === 'approve' ? 'approved' : 'rejected', 'reviewed_by' => $actor->id, 'reviewed_at' => now(), 'decision_reason' => $reason]);
            if ($action === 'approve') {
                $snapshot = Data::json(DB::table('cashier_receipts')->where('sale_id', $sale->id)->value('receipt'));
                if (! empty($snapshot['payment_intent_uuid'])) {
                    Data::assert(DB::table('pos_payment_intents')->where('uuid', $snapshot['payment_intent_uuid'])->where('status', 'refunded')->whereNotNull('verified_at')->exists(), 'Confirma el reembolso electrónico antes de cancelar la venta.');
                } elseif (($snapshot['method'] ?? null) === 'mercadopago') {
                    Data::assert(DB::table('public_request_payments')->where('uuid', $snapshot['online_payment_reference'] ?? '')->where('status', 'refunded')->whereNotNull('verified_at')->exists(), 'Confirma el reembolso en Mercado Pago antes de cancelar esta venta.');
                }
            }
            if ($action === 'approve') {
                if (app(PosAccess::class)->scoped($actor)) {
                    abort_unless(app(PosAccess::class)->at($actor, 'sales.cancel.approve', $sale->warehouse_location_id) && app(PosAccess::class)->at($actor, 'sales.return.accept', $sale->warehouse_location_id), 403);
                    $receipt = app(PosSaleReceivableService::class)->receipt($sale->id, Data::json(DB::table('cashier_receipts')->where('sale_id', $sale->id)->value('receipt')));
                    app(PosShiftService::class)->attach($actor, $sale->warehouse_location_id, 'refund', $sale->id, ['amount_cents' => -(int) $receipt['amount_cents'], 'transfer_received_cents' => -(int) ($receipt['transfer_received_cents'] ?? 0), 'other_cents' => -(int) ($receipt['other_cents'] ?? 0), 'card_cents' => -(int) ($receipt['card_cents'] ?? 0)]);
                }
                app(SaleService::class)->cancel($sale->id, $actor->id, $id);
                if (($snapshot['method'] ?? null) === 'transfer' && ! empty($snapshot['online_payment_reference'])) {
                    DB::table('public_request_payments')->where('uuid', $snapshot['online_payment_reference'])->where('provider', 'transfer')->update(['status' => 'cancelled', 'updated_at' => now()]);
                }
            }
            app(AuditService::class)->record($actor->id, 'sale_cancellation_'.$action, 'sale', $sale->id, ['request_id' => $id, 'reason' => $reason], ['status' => $request->status]);

            return (array) Data::get('sale_cancellation_requests', $id);
        }, 3);
    }
}
