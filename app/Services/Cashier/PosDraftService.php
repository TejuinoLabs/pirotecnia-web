<?php

namespace App\Services\Cashier;

use App\Models\User;
use App\Services\Cashier\PosAccess as InventoryAccess;
use App\Services\Commercial\Fixed;
use App\Services\Inventory\AuditService;
use App\Services\Inventory\InventoryData;
use App\Services\Inventory\InventoryException;
use App\Services\Inventory\InventoryTransaction;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/**
 * Server-persisted preparation drafts.
 *
 * The draft is the single source of truth for a cart in preparation: it survives
 * a reload, rotation, a closed tab or a temporary disconnection, and it never
 * creates catalog records, inventory movements or sales. Only confirm() turns a
 * draft into a sale, and it does so through the existing CashierService so the
 * authorised commercial rules stay in one place.
 */
class PosDraftService
{
    public const PRICE_STATES = ['registered', 'manual', 'temporary', 'pending'];

    public const EDITABLE = ['open', 'suspended'];

    public function __construct(private PosDraftPresenter $presenter) {}

    private function permit(User $actor, string $permission): void
    {
        app(InventoryAccess::class)->authorize($actor, $permission);
    }

    /** Drafts are strictly per owner: another seller never sees or edits them. */
    private function owned(User $actor, string $uuid, bool $lock = false, string $action = 'edit'): object
    {
        $query = DB::table('pos_drafts')->where('uuid', $uuid);
        $draft = ($lock ? $query->lockForUpdate() : $query)->first();
        abort_unless($draft, 404);
        if (! empty($draft->is_account)) {
            app(PosAccountAccess::class)->authorize($actor, $draft, $action);
        } else {
            abort_unless((int) $draft->owner_id === (int) $actor->id && $draft->device_id === $this->device(), 404, 'El borrador no existe o pertenece a otro usuario.');
        }

        return $draft;
    }

    private function legacyOnly($query)
    {
        return \Illuminate\Support\Facades\Schema::hasColumn('pos_drafts', 'is_account') ? $query->where('is_account', false) : $query;
    }

    /** Old clients remain in the legacy namespace; a device header is never an auth token. */
    private function device(): ?string
    {
        $device = request()->header('X-POS-Device');

        return Validator::make(['device' => $device], ['device' => ['nullable', 'uuid']])->setCustomMessages(\App\Support\SpanishValidation::messages())->setAttributeNames(\App\Support\SpanishValidation::attributes())->validate()['device'];
    }

    private function activeKey(User $actor): ?string
    {
        return $this->device() ? $actor->id.':'.$this->device() : null;
    }

    private function byId(int $id, bool $lock = false): object
    {
        return InventoryData::get('pos_drafts', $id, $lock);
    }

    private function assertLocation(User $actor, ?int $locationId): void
    {
        if ($locationId === null) {
            return;
        }
        abort_unless(app(CashierService::class)->locations($actor)->where('id', $locationId)->exists(), 404, 'El punto de venta no está autorizado para tu cuenta.');
    }

    private function assertEditable(object $draft): void
    {
        if (! in_array($draft->status, self::EDITABLE, true)) {
            throw new InventoryException('El borrador ya no admite cambios.', 'DRAFT_NOT_EDITABLE', [], 409);
        }
    }

    public function drafts(User $actor): array
    {
        $this->permit($actor, 'sales.record_own');
        $rows = $this->legacyOnly(DB::table('pos_drafts'))->where('owner_id', $actor->id)->where('device_id', $this->device())->whereIn('status', self::EDITABLE)
            ->where(fn ($q) => $q->where('preserve_cart', true)->orWhereNotNull('payment_request')->orWhereIn('id', DB::table('public_catalog_requests')->whereNotNull('draft_id')->select('draft_id')))
            ->orderByDesc('last_activity_at')->orderByDesc('id')->limit(50)->get();

        return $rows->map(fn ($row) => [
            'uuid' => $row->uuid, 'device_id' => $row->device_id, 'created_at' => $row->created_at, 'owner_id' => $row->owner_id, 'label' => $row->label, 'status' => $row->status, 'revision' => (int) $row->revision,
            'location_id' => $row->location_id, 'client_name' => $row->client_name,
            'item_count' => (int) $row->item_count, 'known_total_cents' => (int) $row->known_total_cents,
            'known_total' => Fixed::money((int) $row->known_total_cents),
            'pending_prices' => (int) $row->pending_prices, 'provisional_items' => (int) $row->provisional_items,
            'blocking_issues' => (int) $row->blocking_issues,
            'last_activity_at' => $row->last_activity_at, 'suspended_at' => $row->suspended_at,
        ])->all();
    }

    /** Creates a draft, or returns the existing one when the client retries the same uuid. */
    public function current(User $actor): ?array
    {
        $this->permit($actor, 'sales.record_own');
        $draft = $this->legacyOnly(DB::table('pos_drafts'))->where('owner_id', $actor->id)->where('device_id', $this->device())->whereIn('status', ['open', 'payment_pending', 'confirmed'])->orderByDesc('id')->first();

        return $draft ? $this->presenter->present($actor, $draft) : null;
    }

    public function open(User $actor, array $input, bool $managed = false): array
    {
        $this->permit($actor, 'sales.record_own');
        $data = Validator::make($input, [
            'uuid' => ['required', 'uuid'],
            'location_id' => ['nullable', 'integer'],
            'label' => ['nullable', 'string', 'max:120'],
            'client_name' => ['nullable', 'string', 'max:255'],
        ])->setCustomMessages(\App\Support\SpanishValidation::messages())->setAttributeNames(\App\Support\SpanishValidation::attributes())->validate();
        $this->assertLocation($actor, isset($data['location_id']) ? (int) $data['location_id'] : null);

        return app(InventoryTransaction::class)->run(function () use ($actor, $data, $managed) {
            DB::table('users')->where('id', $actor->id)->lockForUpdate()->first();
            $existing = DB::table('pos_drafts')->where('uuid', $data['uuid'])->first();
            if ($existing) {
                abort_unless((int) $existing->owner_id === (int) $actor->id && $existing->device_id === $this->device(), 404);

                return $this->presenter->present($actor, $existing);
            }
            $open = $managed ? null : $this->legacyOnly(DB::table('pos_drafts'))->where('owner_id', $actor->id)->where('device_id', $this->device())->whereIn('status', ['open', 'payment_pending'])->first();
            if ($open) {
                throw new InventoryException('Ya hay una venta en preparación. Recupérala antes de abrir otra.', 'DRAFT_ALREADY_OPEN', [], 409);
            }
            $id = InventoryData::insert('pos_drafts', [
                'uuid' => $data['uuid'], 'owner_id' => $actor->id, 'device_id' => $this->device(), 'active_device_key' => $managed ? null : $this->activeKey($actor),
                ...($managed ? ['is_account' => true, 'preserve_cart' => true, 'account_created_by' => $actor->id] : []),
                'location_id' => $data['location_id'] ?? null, 'label' => $data['label'] ?? null,
                'client_type_id' => app(PosPriceService::class)->defaultClientTypeId(),
                'sale_date' => now(config('pos.timezone'))->toDateString(), 'client_name' => $data['client_name'] ?? '', 'status' => 'open', 'last_activity_at' => now(),
            ]);
            app(AuditService::class)->record($actor->id, 'pos_draft_opened', 'pos_draft', $id, ['uuid' => $data['uuid']]);

            return $this->presenter->present($actor, $this->byId($id));
        });
    }

    public function legacy(User $actor): array
    {
        $this->permit($actor, 'sales.record_own');

        return DB::table('pos_drafts')->where('owner_id', $actor->id)->whereNull('device_id')
            ->whereIn('status', [...self::EDITABLE, 'payment_pending'])->orderByDesc('id')->limit(50)
            ->get(['uuid', 'status', 'client_name', 'item_count', 'created_at', 'last_activity_at'])->map(fn ($r) => (array) $r)->all();
    }

    public function claim(User $actor, string $uuid): array
    {
        $this->permit($actor, 'sales.record_own');
        InventoryData::assert($this->device() !== null, 'Identifica este dispositivo para recuperar una venta heredada.');

        return app(InventoryTransaction::class)->run(function () use ($actor, $uuid) {
            DB::table('users')->where('id', $actor->id)->lockForUpdate()->first();
            $draft = DB::table('pos_drafts')->where('uuid', $uuid)->where('owner_id', $actor->id)->lockForUpdate()->first();
            abort_unless($draft && empty($draft->is_account) && ($draft->device_id === null || $draft->device_id === $this->device()), 404);
            if ($draft->device_id === $this->device()) {
                return $this->presenter->present($actor, $draft);
            }
            InventoryData::assert(in_array($draft->status, [...self::EDITABLE, 'payment_pending'], true), 'El borrador ya fue cerrado.');
            if ($draft->status === 'payment_pending') {
                InventoryData::assert(! DB::table('pos_drafts')->where('owner_id', $actor->id)->where('device_id', $this->device())->whereIn('status', ['open', 'payment_pending'])->exists(), 'Suspende la venta actual antes de recuperar el cobro pendiente.');
            }
            InventoryData::update('pos_drafts', $draft->id, ['device_id' => $this->device(), 'status' => $draft->status === 'payment_pending' ? 'payment_pending' : 'suspended', 'active_device_key' => $draft->status === 'payment_pending' ? $this->activeKey($actor) : null, 'suspended_at' => now(), 'revision' => $draft->revision + 1]);
            app(AuditService::class)->record($actor->id, 'pos_legacy_claimed', 'pos_draft', $draft->id, ['device_id' => $this->device()]);

            return $this->presenter->present($actor, $this->byId($draft->id));
        });
    }

    public function show(User $actor, string $uuid): array
    {
        $this->permit($actor, 'sales.record_own');

        return $this->presenter->present($actor, $this->owned($actor, $uuid, false, 'view'));
    }

    /**
     * Incremental autosave. The client sends the whole line set plus the revision
     * it last saw, so two tabs (or a stale retry) can never silently overwrite
     * each other: a stale revision is rejected with the current one.
     */
    public function save(User $actor, string $uuid, array $input): array
    {
        $this->permit($actor, 'sales.record_own');
        $managed = ! empty($this->owned($actor, $uuid)->is_account);
        $data = $this->validateSave($input, $managed);
        if ($managed) {
            $data['preserve_cart'] = true;
        }
        if (! $managed && ! empty($data['preserve_cart'])) {
            $this->permit($actor, 'settings.manage');
        }
        $this->assertLocation($actor, isset($data['location_id']) ? (int) $data['location_id'] : null);

        return app(InventoryTransaction::class)->run(function () use ($actor, $uuid, $data) {
            $draft = $this->owned($actor, $uuid, true);
            $this->assertEditable($draft);
            InventoryData::assert(empty($draft->is_account) || ! $draft->ready_at, 'Vuelve la cuenta a selección antes de modificarla.', 'ACCOUNT_READY');
            if (! empty($draft->is_account)) {
                InventoryData::assert(! $draft->location_id || (int) ($data['location_id'] ?? 0) === (int) $draft->location_id, 'La sucursal de una cuenta abierta no puede cambiar.');
                if (! $draft->location_id && ! empty($data['location_id'])) {
                    abort_unless(app(PosAccountAccess::class)->at($actor, 'edit_own', (int) $data['location_id']), 403);
                    $scope = (int) $data['location_id'];
                    $number = 1 + (int) DB::table('pos_drafts')->where('account_scope', $scope)->max('account_number');
                    InventoryData::update('pos_drafts', $draft->id, ['account_scope' => $scope, 'account_number' => $number, 'account_color' => ($number - 1) % 8]);
                }
            }
            if (empty($draft->is_account) && ($data['preserve_cart'] ?? $draft->preserve_cart)) {
                $this->permit($actor, 'settings.manage');
            }
            $hash = hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
            if ($draft->last_save_id === $data['request_id']) {
                InventoryData::assert($draft->last_save_hash === $hash, 'La clave ya fue usada con otros cambios.', 'IDEMPOTENCY_KEY_CONFLICT');

                return $this->presenter->present($actor, $draft);
            }
            if ((int) $data['revision'] !== (int) $draft->revision) {
                throw new InventoryException(
                    'El borrador cambió en otro dispositivo. Se recargó la versión más reciente.',
                    'DRAFT_REVISION_CONFLICT',
                    ['current_revision' => (int) $draft->revision],
                    409
                );
            }
            app(\App\Services\PublicCatalog\MercadoPagoCheckout::class)->assertDraftUnchanged($draft, $data);
            if (! empty($data['season_id'])) {
                $selected = InventoryData::get('commercial_seasons', (int) $data['season_id']);
                $current = app(\App\Services\Commercial\SeasonService::class)->ensureCurrent((int) $selected->account_id, $actor);
                InventoryData::assert($current && ! $current['closed_at'], 'La temporada actual de este responsable no está disponible.');
                $data['season_id'] = $current['id'];
            } else {
                $seasons = app(\App\Services\Commercial\SeasonService::class)->forPointOfSale($actor);
                if (count($seasons) === 1) {
                    $data['season_id'] = $seasons[0]['id'];
                }
            }
            if (isset($data['customer_id'])) {
                $customer = app(PosCustomerService::class)->customer($actor, (int) $data['customer_id']);
                InventoryData::assert((int) $customer->client_type_id === (int) ($data['client_type_id'] ?? 0), 'El tipo debe coincidir con el cliente registrado.');
                $data['client_name'] = $customer->name;
                $data['client_phone'] = $customer->phone;
                $data['client_email'] = $customer->email;
                $data['client_address'] = $customer->address ?? '';
            }
            if (! app(PosAccess::class)->scoped($actor) && ! empty($data['discounts'])) {
                app(PosDiscountService::class)->authorize($actor);
            }
            foreach ($data['items'] as &$line) {
                $line['commercial_mode'] = ($data['sale_mode'] ?? 'cash') === 'mixed' ? 'consignment' : ($data['sale_mode'] ?? 'cash');
            } unset($line);
            $priceContext = clone $draft;
            $priceContext->client_type_id = $data['client_type_id'] ?? null;
            $priceContext->reprice = (int) $priceContext->client_type_id !== (int) $draft->client_type_id;
            $this->syncItems($actor, $priceContext, $data['items'] ?? []);
            InventoryData::assert(! ($draft->consignment_season_id ?? null) || Fixed::parse($data['shipping_cost'] ?? Fixed::money($draft->shipping_cents ?? 0)) === 0, 'El costo de envío se registra al cobrar una venta ordinaria; retira ese costo antes de una entrega de consignación.');
            $aggregate = $this->aggregate((int) $draft->id);
            if (array_key_exists('preserve_cart', $data) && (bool) $draft->preserve_cart !== (bool) $data['preserve_cart']) {
                app(AuditService::class)->record($actor->id, 'pos_cart_retention_changed', 'pos_draft', $draft->id, ['preserve_cart' => (bool) $data['preserve_cart']]);
            }
            InventoryData::update('pos_drafts', $draft->id, array_merge($aggregate, ['known_total_cents' => $aggregate['known_total_cents'] + (isset($data['shipping_cost']) ? Fixed::parse($data['shipping_cost']) : ($draft->shipping_cents ?? 0)),
                'shipping_cents' => isset($data['shipping_cost']) ? Fixed::parse($data['shipping_cost']) : ($draft->shipping_cents ?? 0),
                'revision' => (int) $draft->revision + 1,
                'last_save_id' => $data['request_id'], 'last_save_hash' => $hash,
                'location_id' => $data['location_id'] ?? null,
                ...(app(\App\Services\Promotions\CustomerIdentityResolver::class)->available() ? ['promotion_code' => $data['promotion_code'] ?? null] : []), 'sale_mode' => $data['sale_mode'] ?? 'cash', 'mode_amounts' => $data['mode_amounts'] ?? null, 'discounts' => $data['discounts'] ?? null, 'client_type_id' => $data['client_type_id'] ?? null, 'customer_id' => $data['customer_id'] ?? null, 'season_id' => $data['season_id'] ?? null,
                'preserve_cart' => $data['preserve_cart'] ?? $draft->preserve_cart,
                'label' => $data['label'] ?? $draft->label,
                'client_name' => $data['client_name'] ?? '',
                'client_address' => $data['client_address'] ?? '',
                'client_phone' => $data['client_phone'] ?? '', 'client_email' => $data['client_email'] ?? null,
                'total_weight_kg' => array_key_exists('total_weight_kg', $data) ? ($data['total_weight_kg'] === null ? null : Fixed::quantity(Fixed::parse($data['total_weight_kg'], 3))) : $draft->total_weight_kg,
                'client_permit' => $data['client_permit'] ?? '',
                'last_activity_at' => now(), 'sale_date' => $data['date'] ?? $draft->sale_date,
            ]));

            $projection = $this->presenter->present($actor, $this->byId((int) $draft->id));
            if (! empty($draft->is_account)) {
                InventoryData::update('pos_drafts', $draft->id, ['account_total_cents' => $projection['totals']['known_total_cents']]);
                app(AuditService::class)->record($actor->id, 'pos_account_saved', 'pos_draft', $draft->id, ['revision' => $projection['revision'], 'device_id' => $this->device(), 'items' => array_map(fn ($l) => ['line_uuid' => $l['line_uuid'], 'product_id' => $l['product_id'], 'quantity' => $l['quantity'], 'unit_price' => $l['unit_price']], $data['items'])]);
            }

            return $projection;
        });
    }

    private function validateSave(array $input, bool $managed = false): array
    {
        $input = PosPriceTier::normalizeItems($input);

        return Validator::make($input, [
            'request_id' => ['required', 'uuid'],
            'preserve_cart' => ['sometimes', 'boolean'],
            'date' => ['required', 'date_format:Y-m-d'],
            'shipping_cost' => ['sometimes', 'string', 'regex:/^\d{1,9}(?:\.\d{1,2})?$/D'],
            'sale_mode' => ['sometimes', 'in:cash,credit,consignment,mixed'], 'mode_amounts' => ['sometimes', 'nullable', 'array:cash,credit,consignment'], 'mode_amounts.*' => ['nullable', 'string', 'regex:/^\d{1,9}(?:\.\d{1,2})?$/D'],
            'promotion_code' => ['nullable', 'string', 'max:40'], 'discounts' => ['sometimes', 'nullable', $managed ? 'array:total,lines' : 'array:total'], 'discounts.lines' => $managed ? ['sometimes', 'array'] : ['prohibited'],
            'client_type_id' => ['nullable', 'integer', 'exists:client_types,id'], 'customer_id' => ['nullable', 'integer', 'exists:clients,id'], 'season_id' => ['nullable', 'integer', 'exists:commercial_seasons,id'],
            'revision' => ['required', 'integer', 'min:0'],
            'location_id' => ['nullable', 'integer'],
            'label' => ['nullable', 'string', 'max:120'],
            'client_name' => ['nullable', 'string', 'max:255'],
            'client_address' => ['nullable', 'string', 'max:255'],
            'client_email' => ['nullable', 'email', 'max:255'],
            'client_phone' => ['nullable', 'string', 'max:100'],
            'total_weight_kg' => ['nullable', 'string', 'regex:/^\d{1,5}(?:\.\d{1,3})?$/D'],
            'client_permit' => ['nullable', 'string', 'max:100'],
            'items' => ['present', 'array', 'max:50'],
            'items.*.commercial_mode' => ['prohibited'],
            'items.*.line_uuid' => ['required', 'uuid', 'distinct'],
            'items.*.product_id' => ['nullable', 'integer', 'exists:products,id'],
            'items.*.presentation_id' => ['nullable', 'integer', 'exists:product_presentations,id'],
            'items.*.price_tier' => ['nullable', 'in:unit,package,wholesale_package,distributor'],
            'items.*.captured_name' => ['required', 'string', 'max:255'],
            'items.*.display_name' => ['nullable', 'string', 'max:255'],
            'items.*.presentation_label' => ['nullable', 'string', 'max:120'],
            'items.*.quantity' => ['required', 'string', 'regex:/^\d{1,6}$/D', 'numeric', 'min:1'],
            'items.*.unit_price' => ['nullable', 'string', 'regex:/^\d{1,9}(?:\.\d{1,2})?$/D'],
            'items.*.reference_price' => ['nullable', 'string', 'regex:/^\d{1,9}(?:\.\d{1,2})?$/D'],
            'items.*.price_state' => ['nullable', 'in:registered,manual,temporary,pending'],
            'items.*.notes' => ['nullable', 'string', 'max:500'],
            'items.*.unit_weight_kg' => ['nullable', 'string', 'regex:/^\d{1,5}(?:\.\d{1,3})?$/D'],
        ])->setCustomMessages(\App\Support\SpanishValidation::messages())->setAttributeNames(\App\Support\SpanishValidation::attributes())->validate();
    }

    /**
     * Upserts by line uuid so a re-save never duplicates a line, and keeps the
     * original captured wording untouched when the line is later resolved.
     */
    private function syncItems(User $actor, object $draft, array $items): void
    {
        $keep = [];
        foreach (array_values($items) as $position => $item) {
            $lineUuid = (string) $item['line_uuid'];
            $keep[] = $lineUuid;
            $values = $this->lineValues($actor, $draft, $item, $position);
            $existing = DB::table('pos_draft_items')->where('draft_id', $draft->id)->where('line_uuid', $lineUuid)->first();
            if ($existing) {
                if ((string) $existing->unit_price !== (string) $values['unit_price'] || $existing->price_state !== $values['price_state']) {
                    app(AuditService::class)->record($actor->id, 'pos_draft_price_changed', 'pos_draft', $draft->id, ['line_uuid' => $lineUuid, 'unit_price' => $values['unit_price'], 'price_state' => $values['price_state'], 'reason' => $values['notes']], ['unit_price' => $existing->unit_price, 'price_state' => $existing->price_state]);
                }
                $values['captured_name'] = $existing->captured_name;
                InventoryData::update('pos_draft_items', $existing->id, $values);
            } else {
                InventoryData::insert('pos_draft_items', $values + ['draft_id' => $draft->id, 'line_uuid' => $lineUuid]);
            }
        }
        $removed = DB::table('pos_draft_items')->where('draft_id', $draft->id)
            ->when($keep !== [], fn ($q) => $q->whereNotIn('line_uuid', $keep))->pluck('id');
        if ($removed->isNotEmpty()) {
            DB::table('pos_regularization_issues')->whereIn('draft_item_id', $removed)
                ->update(['status' => 'dismissed', 'resolved_at' => now(), 'updated_at' => now()]);
            DB::table('pos_draft_items')->whereIn('id', $removed)->delete();
        }
    }

    private function lineValues(User $actor, object $draft, array $item, int $position): array
    {
        $productId = isset($item['product_id']) ? (int) $item['product_id'] : null;
        $unitPrice = $item['unit_price'] ?? null;
        $state = $item['price_state'] ?? null;
        $offer = $productId ? app(PosPriceService::class)->offer(\App\Models\Product::findOrFail($productId), $item['presentation_id'] ?? null, $item['price_tier'] ?? 'unit', $draft->client_type_id) : null;
        if ($state === 'registered' && ($draft->reprice ?? false)) {
            $unitPrice = $offer && ! ($offer['requires_price'] ?? false) ? $offer['unit_price'] : null;
        }
        if ($state === 'manual' || $state === 'temporary') {
            if (! app(PosAccess::class)->scoped($actor) && $offer && ! ($offer['requires_price'] ?? false) && $unitPrice !== $offer['unit_price']) {
                abort_unless(app(InventoryAccess::class)->allows($actor, 'sales.price.override') || app(InventoryAccess::class)->allows($actor, 'products.manage'), 403, 'El ajuste del precio requiere autorización.');
            }
        }
        if ($unitPrice === null) {
            $state = 'pending';
            $unitPrice = null;
        } elseif (! in_array($state, self::PRICE_STATES, true) || $state === 'pending') {
            $state = 'manual';
        }

        return [
            ...(! empty($draft->is_account) ? ['account_units_milli' => Fixed::parse((string) ($offer['units'] ?? 1), 3)] : []),
            'position' => $position, 'commercial_mode' => $item['commercial_mode'] ?? 'cash',
            'product_id' => $productId,
            'presentation_id' => isset($item['presentation_id']) ? (int) $item['presentation_id'] : null,
            'price_tier' => $item['price_tier'] ?? 'unit',
            'captured_name' => trim((string) $item['captured_name']),
            'display_name' => trim((string) ($item['display_name'] ?? '')) ?: trim((string) $item['captured_name']),
            'presentation_label' => $item['presentation_label'] ?? null,
            'quantity' => (string) $item['quantity'],
            'unit_price' => $unitPrice,
            'reference_price' => ($draft->reprice ?? false) || ! array_key_exists('reference_price', $item) ? ($offer && ! ($offer['requires_price'] ?? false) ? $offer['unit_price'] : null) : $item['reference_price'],
            'price_state' => $state,
            'provisional' => $productId === null,
            'notes' => $item['notes'] ?? null,
            'unit_weight_kg' => $item['unit_weight_kg'] ?? null,
        ];
    }

    /** Keeps the draft summary in step with its lines without a full projection. */
    private function aggregate(int $draftId): array
    {
        $items = DB::table('pos_draft_items')->where('draft_id', $draftId)->get();
        $products = \App\Models\Product::whereIn('id', $items->pluck('product_id')->filter()->unique()->values())->get()->keyBy('id');
        $known = 0;
        $pending = 0;
        $provisional = 0;
        $blocking = 0;
        foreach ($items as $item) {
            if ($item->product_id === null) {
                $provisional++;
                $blocking++;
            } elseif (! isset($products[$item->product_id]) || ! $products[$item->product_id]->is_sellable) {
                $blocking++;
            }
            if ($item->unit_price === null || $item->price_state === 'pending') {
                $pending++;
                $blocking++;
            } else {
                $known += Fixed::line(Fixed::parse((string) $item->quantity, 3), Fixed::parse((string) $item->unit_price));
            }
        }

        return ['item_count' => $items->count(), 'known_total_cents' => $known, 'pending_prices' => $pending,
            'provisional_items' => $provisional, 'blocking_issues' => $blocking];
    }

    private function transition(User $actor, string $uuid, string $status): array
    {
        $this->permit($actor, 'sales.record_own');

        return app(InventoryTransaction::class)->run(function () use ($actor, $uuid, $status) {
            DB::table('users')->where('id', $actor->id)->lockForUpdate()->first();
            $draft = $this->owned($actor, $uuid, true);
            InventoryData::assert(empty($draft->is_account), 'Usa las acciones de la cuenta abierta.');
            app(\App\Services\Payments\PosPaymentService::class)->assertUnencumbered($draft->id);
            $this->assertEditable($draft);
            if ($status === 'open') {
                InventoryData::assert(! DB::table('pos_drafts')->where('owner_id', $actor->id)->where('device_id', $this->device())->where('id', '!=', $draft->id)->whereIn('status', ['open', 'payment_pending'])->exists(), 'Suspende la venta actual antes de recuperar otra.', 'DRAFT_ALREADY_OPEN');
            }
            app(AuditService::class)->record($actor->id, 'pos_draft_'.$status, 'pos_draft', $draft->id, ['device_id' => $this->device()]);
            InventoryData::update('pos_drafts', $draft->id, ['active_device_key' => $status === 'open' ? $this->activeKey($actor) : null, 'status' => $status, 'suspended_at' => $status === 'suspended' ? now() : null, 'last_activity_at' => now(), 'revision' => (int) $draft->revision + 1]);

            return $this->presenter->present($actor, $this->byId((int) $draft->id));
        });
    }

    public function suspend(User $actor, string $uuid): array
    {
        return $this->transition($actor, $uuid, 'suspended');
    }

    public function resume(User $actor, string $uuid): array
    {
        return $this->transition($actor, $uuid, 'open');
    }

    /** Recover only an unpaid draft still linked to an active catalog request. */
    public function recoverCancelledPublicRequest(User $actor, string $uuid, int $requestId): void
    {
        $this->permit($actor, 'sales.record_own');

        DB::transaction(function () use ($actor, $uuid, $requestId) {
            $request = DB::table('public_catalog_requests')->where('id', $requestId)->lockForUpdate()->first();
            abort_unless($request && (int) $request->assigned_to === (int) $actor->id, 404);
            $draft = $this->owned($actor, $uuid, true);
            InventoryData::assert((int) $request->draft_id === (int) $draft->id && in_array($request->status, ['confirmed', 'preparing', 'ready', 'authorized_delivery'], true), 'La solicitud está cerrada o ya no permite recuperar esta cuenta.', 'REQUEST_ACCOUNT_NOT_RECOVERABLE');
            InventoryData::assert($draft->status === 'cancelled', 'Solo se puede recuperar una cuenta cerrada sin venta.', 'REQUEST_ACCOUNT_NOT_RECOVERABLE');
            InventoryData::assert($draft->sale_id === null && $draft->payment_request === null && ! DB::table('pos_checkouts')->where('draft_id', $draft->id)->exists(), 'La cuenta tiene una venta o un cobro registrado. Revisa su resultado antes de continuar.', 'REQUEST_ACCOUNT_PAYMENT_PENDING');
            app(\App\Services\Payments\PosPaymentService::class)->assertUnencumbered($draft->id);
            app(\App\Services\PublicCatalog\RequestCollaboration::class)->assertReady($requestId);

            InventoryData::update('pos_drafts', $draft->id, [
                'status' => 'suspended', 'active_device_key' => null, 'account_closed_at' => null,
                'ready_at' => null, 'suspended_at' => now(), 'last_activity_at' => now(),
                'revision' => (int) $draft->revision + 1,
            ]);
            app(AuditService::class)->record($actor->id, 'pos_draft_recovered', 'pos_draft', $draft->id, ['from' => 'cancelled', 'to' => 'suspended', 'request_id' => $requestId]);
            app(AuditService::class)->record($actor->id, 'public_request_account_recovered', 'public_catalog_request', $requestId, ['draft_uuid' => $uuid]);
        });
    }

    /** Cancelling keeps the lines for audit; the draft never becomes a sale. */
    public function cancel(User $actor, string $uuid): array
    {
        $this->permit($actor, 'sales.record_own');

        return app(InventoryTransaction::class)->run(function () use ($actor, $uuid) {
            $draft = $this->owned($actor, $uuid, true);
            InventoryData::assert(empty($draft->is_account), 'Usa las acciones de la cuenta abierta.');
            $this->assertEditable($draft);
            if ($requestId = DB::table('public_catalog_requests')->where('draft_id', $draft->id)->value('id')) {
                app(\App\Services\PublicCatalog\MercadoPagoCheckout::class)->assertMutable($requestId);
            }
            InventoryData::update('pos_drafts', $draft->id, ['status' => 'cancelled', 'active_device_key' => null, 'revision' => (int) $draft->revision + 1]);
            DB::table('pos_regularization_issues')->where('draft_id', $draft->id)->where('status', 'open')->update(['status' => 'dismissed', 'resolved_at' => now(), 'updated_at' => now()]);
            app(AuditService::class)->record($actor->id, 'pos_draft_cancelled', 'pos_draft', $draft->id, ['uuid' => $draft->uuid]);

            return $this->presenter->present($actor, $this->byId((int) $draft->id));
        });
    }

    /**
     * Turns the draft into a real sale through the existing cashier rules.
     *
     * The draft uuid is reused as the idempotency key, so a retry after a lost
     * response returns the same receipt instead of charging twice. Provisional
     * lines and pending prices are rejected here rather than being invented into
     * catalog products or fictitious stock movements.
     */
    public function confirm(User $actor, string $uuid, array $input): array
    {
        $this->permit($actor, 'sales.record_own');
        // Freeze a durable request before starting the sale. A lost response is recoverable by GET current.
        $prepared = app(InventoryTransaction::class)->run(function () use ($actor, $uuid, $input) {
            $draft = $this->owned($actor, $uuid, true, 'checkout');
            if ($draft->payment_request !== null) {
                $body = json_decode(Crypt::decryptString($draft->payment_request), true, flags: JSON_THROW_ON_ERROR);
                if ($input && $input != $body) {
                    throw new InventoryException('Recupera el mismo cobro antes de modificarlo.', 'DRAFT_PAYMENT_CONFLICT', [], 409);
                }

                return [$draft, $body];
            }
            $this->assertEditable($draft);
            InventoryData::assert(! ($draft->consignment_season_id ?? null), 'Este carrito está destinado a consignación. Entrega desde esa cuenta o vuelve explícitamente a venta ordinaria.');
            $data = Validator::make($input, [
                'revision' => ['required', 'integer', 'min:0'],
                'date' => ['required', 'date_format:Y-m-d'],
                'cash_received_cents' => ['required', 'integer', 'min:0', 'max:999999999999'],
                'expected_total_cents' => ['required', 'integer', 'min:0'], 'method' => ['sometimes', 'in:cash,transfer,mixed,multiple,card,pending'], 'transfer_received_cents' => ['sometimes', 'integer', 'min:0', 'max:999999999999'], 'transfer_reference' => ['nullable', 'string', 'max:255'],
                'card_received_cents' => ['sometimes', 'integer', 'min:0', 'max:999999999999'], 'card_reference' => ['nullable', 'string', 'max:150'], 'card_payment_confirmed' => ['sometimes', 'boolean'],
                'physical_stock_confirmed' => ['sometimes', 'boolean'],
                'total_weight_kg' => ['nullable', 'string', 'regex:/^\d{1,5}(?:\.\d{1,3})?$/D'],
                'customer_details' => ['sometimes', 'array:name,address,phone,email,permit'],
                'customer_details.name' => ['required_with:customer_details', 'string', 'max:255'],
                'customer_details.address' => ['nullable', 'string', 'max:255'],
                'customer_details.phone' => ['nullable', 'string', 'max:100'],
                'customer_details.email' => ['nullable', 'email', 'max:255'],
                'customer_details.permit' => ['nullable', 'string', 'max:100'],
            ])->setCustomMessages(\App\Support\SpanishValidation::messages())->setAttributeNames(\App\Support\SpanishValidation::attributes())->validate();
            if ((int) $data['revision'] !== (int) $draft->revision) {
                throw new InventoryException('La venta cambió. Recupera la versión actual antes de cobrar.', 'DRAFT_REVISION_CONFLICT', [], 409);
            }
            InventoryData::assert(! in_array($data['method'] ?? 'cash', ['card', 'multiple'], true) || $draft->sale_mode === 'cash', 'La tarjeta externa requiere una venta ordinaria de contado.');
            InventoryData::assert(($data['method'] ?? 'cash') !== 'pending' || $draft->sale_mode === 'cash', 'Pendiente de pago solo está disponible para ventas ordinarias con envío.');
            $draft->sale_date = now(config('pos.timezone'))->toDateString();
            if (isset($data['customer_details'])) {
                InventoryData::assert(! empty($draft->is_account) && $draft->ready_at, 'Actualiza los datos de venta desde el carrito antes de cobrar.');
                InventoryData::assert(! $draft->customer_id, 'Los datos del cliente registrado se actualizan desde su ficha.');
                $details = [];
                foreach ($data['customer_details'] as $field => $value) {
                    $details['client_'.$field] = $value ?? '';
                    $draft->{'client_'.$field} = $value ?? '';
                }
                InventoryData::update('pos_drafts', $draft->id, $details);
            }
            if (array_key_exists('total_weight_kg', $data)) {
                $draft->total_weight_kg = $data['total_weight_kg'] === null ? null : Fixed::quantity(Fixed::parse($data['total_weight_kg'], 3));
                InventoryData::update('pos_drafts', $draft->id, ['total_weight_kg' => $draft->total_weight_kg]);
            }
            $projection = $this->presenter->present($actor, $draft);
            if (! $projection['can_confirm']) {
                throw new InventoryException(implode(' ', $projection['blockers']), 'DRAFT_BLOCKED', [], 422);
            }
            InventoryData::assert($data['expected_total_cents'] === $projection['totals']['known_total_cents'], 'El total cambió. Revisa la venta antes de cobrar.', 'PRICE_CHANGED');
            InventoryData::update('pos_drafts', $draft->id, ['sale_date' => $draft->sale_date, 'status' => 'payment_pending', 'payment_request' => Crypt::encryptString(json_encode($data, JSON_THROW_ON_ERROR))]);

            return [$draft, $data];
        });
        [$draft, $data] = $prepared;
        if ($draft->status === 'confirmed') {
            return $this->result($actor, $draft);
        }
        try {
            return app(InventoryTransaction::class)->run(function () use ($actor, $uuid, $data) {
                $draft = $this->owned($actor, $uuid, true, 'checkout');
                if ($draft->status === 'confirmed') {
                    return $this->result($actor, $draft);
                }
                InventoryData::assert($draft->status === 'payment_pending', 'La venta ya no está pendiente de cobro.');
                $this->assertLocation($actor, $draft->location_id ? (int) $draft->location_id : null);
                $projection = $this->presenter->present($actor, $draft);
                InventoryData::assert(! $projection['blockers'], implode(' ', $projection['blockers']), 'DRAFT_BLOCKED');
                $onlinePayment = app(\App\Services\PublicCatalog\MercadoPagoCheckout::class)->forDraft($draft->id);
                if ($onlinePayment && $onlinePayment->status !== 'approved') {
                    $onlinePayment = null;
                }
                InventoryData::assert(($data['method'] ?? 'cash') !== 'pending' || ! app(\App\Services\PublicCatalog\MercadoPagoCheckout::class)->forDraft($draft->id), 'El pedido tiene un pago electrónico activo o confirmado. Revisa ese pago antes de continuar.');
                if ($onlinePayment && ($onlinePayment->source_type ?? null) === 'pos') {
                    $intent = DB::table('pos_payment_intents')->where('id', $onlinePayment->id)->lockForUpdate()->firstOrFail();
                    app(\App\Services\Payments\PosPaymentFinalizer::class)->assertContext($intent, $actor);
                    InventoryData::assert($intent->status === 'approved' && $intent->verified_at && $intent->active_draft_id !== null, 'El pago QR cambió o necesita conciliación.');
                    $snapshot = app(\App\Services\Payments\PosPaymentSnapshot::class)->capture($actor, $draft);
                    InventoryData::assert(hash_equals($intent->snapshot_hash, app(\App\Services\Payments\PosPaymentSnapshot::class)->hash($snapshot)), 'La cuenta cambió después de generar el QR. Requiere conciliación.', 'QR_SNAPSHOT_CHANGED');
                }
                if ($onlinePayment && ($onlinePayment->source_type ?? null) !== 'pos') {
                    InventoryData::assert($data['cash_received_cents'] === 0 && ($data['transfer_received_cents'] ?? 0) === 0, 'Este pedido ya tiene un pago confirmado; no recibas otro cobro.');
                }
                $payload = [
                    'promotion_code' => $draft->promotion_code ?? null, 'request_id' => $draft->uuid, 'date' => $draft->sale_date,
                    'client_name' => trim($draft->client_name) ?: 'Venta al público',
                    'client_address' => $draft->client_address, 'client_phone' => $draft->client_phone, 'client_permit' => $draft->client_permit,
                    'customer_id' => $draft->customer_id, 'client_type_id' => $draft->client_type_id, 'warehouse_location_id' => (int) $draft->location_id, 'method' => $onlinePayment ? (($onlinePayment->provider ?? 'mercadopago') === 'transfer' ? 'transfer' : 'mercadopago') : ($data['method'] ?? 'cash'), 'transfer_received_cents' => $onlinePayment && ($onlinePayment->provider ?? '') === 'transfer' ? (int) $onlinePayment->amount_cents : ($data['transfer_received_cents'] ?? 0), 'transfer_reference' => $onlinePayment && ($onlinePayment->provider ?? '') === 'transfer' ? $onlinePayment->transfer_reference : ($data['transfer_reference'] ?? null),
                    'expected_total_cents' => $data['expected_total_cents'], 'cash_received_cents' => $data['cash_received_cents'],
                    ...array_intersect_key($data, array_flip(['card_received_cents', 'card_reference', 'card_payment_confirmed'])),
                    'physical_stock_confirmed' => $data['physical_stock_confirmed'] ?? false,
                    'total_weight_kg' => $draft->total_weight_kg === null ? null : Fixed::quantity(Fixed::parse((string) $draft->total_weight_kg, 3)),
                    'shipping_cost' => Fixed::money($draft->shipping_cents ?? 0),
                    'items' => array_map(fn (array $item) => $this->saleLine($item), $projection['items']),
                ];
                $mixed = $draft->sale_mode !== 'cash';
                $sale = $mixed ? app(PosCheckoutService::class)->create($actor, $draft, $projection, $data, $payload) : app(CashierService::class)->create($actor, $payload, array_values($projection['manual_discount_summary']['lines']), $onlinePayment);
                if (isset($intent)) {
                    DB::table('pos_payment_intents')->where('id', $intent->id)->whereNull('applied_at')->update(['sale_id' => $sale['sale']['id'], 'applied_at' => now(), 'reconciliation_reason' => null, 'updated_at' => now()]);
                    app(\App\Services\Payments\PosPaymentService::class)->event($intent->id, 'applied', 'approved', 'sale:'.$sale['sale']['id'], ['sale_id' => $sale['sale']['id']]);
                }
                InventoryData::update('pos_drafts', $draft->id, ['status' => 'confirmed', 'active_device_key' => null, 'sale_id' => $sale['sale']['id'] ?? null, 'revision' => (int) $draft->revision + 1, 'last_activity_at' => now()]);
                if (! empty($draft->is_account)) {
                    app(PosAccountService::class)->finished($draft->id, $actor);
                }
                app(\App\Services\PublicCatalog\PublicCatalogService::class)->saleConfirmed($actor, $draft->id);
                app(AuditService::class)->record($actor->id, 'pos_draft_confirmed', 'pos_draft', $draft->id, ['sale_id' => $sale['sale']['id'] ?? null, 'uuid' => $draft->uuid]);

                return $sale;
            });
        } catch (InventoryException|\Illuminate\Validation\ValidationException $error) {
            // Known business rejection means no sale committed; allow a reviewed correction.
            app(InventoryTransaction::class)->run(function () use ($actor, $uuid) {
                $current = $this->owned($actor, $uuid, true, 'checkout');
                if ($current->status === 'payment_pending') {
                    InventoryData::update('pos_drafts', $current->id, ['status' => 'open', 'payment_request' => null]);
                }
            });
            throw $error;
        }
    }

    public function result(User $actor, object $draft): array
    {
        if (DB::table('pos_checkouts')->where('draft_id', $draft->id)->exists()) {
            return app(PosCheckoutService::class)->show($actor, $draft->uuid);
        }

        return app(CashierService::class)->show($actor, (int) $draft->sale_id);
    }

    /** Maps a projected line onto the cashier sale contract, reusing its price rules. */
    private function saleLine(array $item): array
    {
        $line = [
            'product_id' => (int) $item['product_id'],
            'quantity' => $item['quantity'],
            'price_tier' => $item['price_tier'] ?: 'unit',
        ];
        if (! empty($item['presentation_id'])) {
            $line['presentation_id'] = (int) $item['presentation_id'];
        }
        if ($item['price_state'] !== 'registered') {
            $line['entered_price'] = $item['unit_price'];
            $catalog = $item['catalog_price'];
            if ($catalog !== null && Fixed::parse($catalog) > 0) {
                $line['price_override'] = true;
                $line['expected_unit_price'] = $catalog;
            }
        }
        if ($item['unit_weight_kg'] !== null && $item['unit_weight_kg'] !== '') {
            $line['unit_weight_kg'] = $item['unit_weight_kg'];
        }

        return $line;
    }

    private function catalogPrice(int $productId, array $item, ?int $type = null): string
    {
        $product = \App\Models\Product::find($productId);
        if ($product === null) {
            return '0.00';
        }
        try {
            $offer = app(PosPriceService::class)
                ->offer($product, isset($item['presentation_id']) ? (int) $item['presentation_id'] : null, $item['price_tier'] ?? 'unit', $type);

            return Fixed::money(Fixed::parse($offer['unit_price']));
        } catch (InventoryException) {
            return '0.00';
        }
    }
}
