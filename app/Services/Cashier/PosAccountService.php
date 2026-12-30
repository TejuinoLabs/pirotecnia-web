<?php

namespace App\Services\Cashier;

use App\Models\User;
use App\Services\Commercial\Fixed;
use App\Services\Inventory\AuditService;
use App\Services\Inventory\IdempotencyService;
use App\Services\Inventory\InventoryData as Data;
use App\Services\Inventory\InventoryTransaction;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

/** Open accounts extend the existing draft; prices, payments and stock retain one engine. */
final class PosAccountService
{
    public function __construct(private PosAccountAccess $access, private PosDraftService $drafts) {}

    public function available(): bool
    {
        return Schema::hasColumn('pos_drafts', 'is_account');
    }

    public function device(): string
    {
        return Validator::make(['device' => request()->header('X-POS-Device')], ['device' => 'required|uuid'])->validate()['device'];
    }

    public function get(User $actor, string $uuid, string $action = 'view', bool $lock = false): object
    {
        $q = DB::table('pos_drafts')->where('uuid', $uuid)->where('is_account', true);
        $draft = ($lock ? $q->lockForUpdate() : $q)->first();
        abort_unless($draft, 404);
        $this->access->authorize($actor, $draft, $action);
        request()->attributes->set('pos_location', $draft->location_id);

        return $draft;
    }

    public function detail(User $actor, string $uuid): array
    {
        $draft = $this->get($actor, $uuid);

        return app(PosDraftPresenter::class)->present($actor, $draft);
    }

    public function receipt(User $actor, string $uuid): array
    {
        $draft = $this->get($actor, $uuid);
        Data::assert(in_array(PosAccountState::of($draft), [PosAccountState::Open, PosAccountState::Ready], true), 'La nota pendiente solo está disponible antes del cobro.');
        $data = app(PosDraftPresenter::class)->present($actor, $draft);
        $lines = array_map(fn ($line) => ['product_name' => $line['display_name'], 'presentation_label' => $line['presentation_label'], 'unit' => $line['presentation_label'] ?: 'pza', 'quantity' => $line['quantity'], 'unit_price' => $line['unit_price'], 'subtotal' => $line['unit_price'] === null ? null : Fixed::money($data['discount_summary']['net_lines'][$line['line_uuid']])], $data['items']);
        Data::assert(count($lines) > 0 && $data['pending_prices'] === 0, 'Completa los precios antes de descargar la nota.');

        return ['sale' => ['status' => 'pending', 'date' => now(config('pos.timezone'))->toDateString()], 'customer' => ['name' => $data['client_name'] ?: 'Público general', 'address' => $data['client_address'], 'phone' => $data['client_phone']], 'receipt' => ['total_weight_kg' => $data['total_weight_kg'], 'folio' => 'CUENTA-'.str_pad((string) $draft->account_number, 6, '0', STR_PAD_LEFT), 'date' => now(config('pos.timezone'))->toDateString(), 'amount_cents' => $data['totals']['known_total_cents'], 'shipping_cents' => (int) ($draft->shipping_cents ?? 0), 'payment_recorded' => false, 'pending_account' => true, 'items' => $lines]];
    }

    public function bootstrap(User $actor): array
    {
        if (! $this->available()) {
            return ['enabled' => false];
        }
        $device = $this->device();
        $enabled = (bool) config('pos.accounts.enabled');
        if (! $enabled && ! DB::table('pos_drafts')->where('owner_id', $actor->id)->where('is_account', true)->whereIn('status', ['open', 'suspended', 'payment_pending'])->exists()) {
            return ['enabled' => false];
        }
        abort_unless(app(PosAccess::class)->internal($actor) && app(PosAccess::class)->allows($actor, 'sales.record_own'), 403);

        return app(InventoryTransaction::class)->run(function () use ($actor, $device, $enabled) {
            $vault = app(PosContinuityService::class)->deviceRecord($actor, $device);
            if ($enabled) {
                $legacy = DB::table('pos_drafts')->where('owner_id', $actor->id)->where('device_id', $device)->where('is_account', false)->whereIn('status', ['open', 'suspended', 'payment_pending'])->orderBy('id')->lockForUpdate()->get();
                foreach ($legacy as $draft) {
                    if (! $this->access->at($actor, 'create', $draft->location_id)) {
                        continue;
                    }
                    $this->adopt($actor, $draft);
                }
            }
            $rows = $this->listing($actor, ['scope' => 'mine']);
            $last = $vault->last_draft_id ? DB::table('pos_drafts')->where('id', $vault->last_draft_id)->value('uuid') : null;

            return ['enabled' => true, 'can_create' => $enabled && $this->access->at($actor, 'create', null), 'tokens_enabled' => (bool) config('pos.accounts.tokens_enabled'), 'vault_key' => Crypt::decryptString($vault->vault_key), 'active_uuid' => $last, 'accounts' => $rows, 'poll_seconds' => config('pos.accounts.poll_seconds', 15)];
        });
    }

    public function adoptExisting(User $actor, string $uuid): array
    {
        abort_unless(config('pos.accounts.enabled'), 409);

        return app(InventoryTransaction::class)->run(function () use ($actor, $uuid) {
            $d = DB::table('pos_drafts')->where('uuid', $uuid)->lockForUpdate()->first();
            abort_unless($d && (int) $d->owner_id === (int) $actor->id, 404);
            abort_unless($this->access->at($actor, 'create', $d->location_id), 403);
            if (empty($d->is_account)) {
                Data::assert(in_array($d->status, ['open', 'suspended', 'payment_pending', 'confirmed', 'consigned'], true), 'El borrador no puede recuperarse.');
                $this->adopt($actor, $d);
            }

            return $this->detail($actor, $uuid);
        });
    }

    private function adopt(User $actor, object $draft): object
    {
        $scope = (int) ($draft->location_id ?? 0);
        $number = 1 + (int) DB::table('pos_drafts')->where('account_scope', $scope)->max('account_number');
        Data::update('pos_drafts', $draft->id, ['is_account' => true, 'account_scope' => $scope, 'account_number' => $number, 'account_color' => ($number - 1) % 8, 'account_created_by' => $draft->owner_id, 'active_device_key' => null, 'preserve_cart' => true]);
        $draft = DB::table('pos_drafts')->where('id', $draft->id)->first();
        $projection = app(PosDraftPresenter::class)->present($actor, $draft);
        Data::update('pos_drafts', $draft->id, ['account_total_cents' => $projection['totals']['known_total_cents']]);
        // Backfill only quote metadata; products, prices, IDs and history stay intact.
        foreach (DB::table('pos_draft_items')->where('draft_id', $draft->id)->get() as $line) {
            if ($line->account_units_milli !== null || ! $line->product_id) {
                continue;
            }
            try {
                $offer = app(PosPriceService::class)->offer(\App\Models\Product::findOrFail($line->product_id), $line->presentation_id, $line->price_tier, $draft->client_type_id);
                Data::update('pos_draft_items', $line->id, ['account_units_milli' => Fixed::parse((string) ($offer['units'] ?? 1), 3)]);
            } catch (\App\Services\Inventory\InventoryException|\Illuminate\Database\Eloquent\ModelNotFoundException) {
                // Unresolved legacy lines remain unresolved, not invented or deleted.
            }
        }
        $this->audit($actor, $draft, 'adopted', ['number' => $number]);

        return $draft;
    }

    public function create(User $actor, array $input): array
    {
        abort_unless($this->available(), 409, 'Las cuentas todavía no están disponibles.');
        $v = Validator::make($input, ['request_id' => 'required|uuid', 'uuid' => 'required|uuid', 'location_id' => 'nullable|integer', 'alias' => 'nullable|string|max:120'])->validate();
        $this->device();
        if (! config('pos.accounts.enabled')) {
            $recoverable = DB::table('pos_drafts')->where('uuid', $v['uuid'])->where('is_account', true)->first();
            abort_unless($recoverable, 409, 'Las nuevas cuentas no están habilitadas.');
            $this->access->authorize($actor, $recoverable, 'edit');
        } else {
            abort_unless($this->access->at($actor, 'create', $v['location_id'] ?? null), 403);
        }

        return app(IdempotencyService::class)->run($actor->id, $v['request_id'], 'pos-account:create', $v, function () use ($actor, $v) {
            $existing = DB::table('pos_drafts')->where('uuid', $v['uuid'])->first();
            if ($existing) {
                Data::assert(! empty($existing->is_account), 'Ese identificador pertenece a un borrador anterior.');
                $this->access->authorize($actor, $existing, 'edit');

                return $this->detail($actor, $v['uuid']);
            }
            abort_unless(config('pos.accounts.enabled'), 409, 'Las nuevas cuentas no están habilitadas.');
            $d = $this->drafts->open($actor, ['uuid' => $v['uuid'], 'location_id' => $v['location_id'] ?? null, 'label' => $v['alias'] ?? null], true);
            $draft = $this->adopt($actor, DB::table('pos_drafts')->where('uuid', $d['uuid'])->first());
            $this->audit($actor, $draft, 'created');

            return $this->detail($actor, $draft->uuid);
        });
    }

    public function listing(User $actor, array $input): array
    {
        $v = Validator::make($input, ['scope' => 'nullable|in:mine,authorized', 'state' => 'nullable|in:OPEN,READY_FOR_CHECKOUT,CHECKOUT_IN_PROGRESS,COMPLETED,CANCELLED,MERGED', 'q' => 'nullable|string|max:120', 'location_id' => 'nullable|integer', 'page' => 'nullable|integer|min:1'])->validate();
        $q = DB::table('pos_drafts as d')->join('users as u', 'u.id', '=', 'd.owner_id')->leftJoin('clients as c', 'c.id', '=', 'd.customer_id')->where('d.is_account', true);
        if (($v['scope'] ?? 'mine') === 'mine') {
            $q->where('d.owner_id', $actor->id);
        }
        if (! empty($v['location_id'])) {
            $q->where('d.location_id', $v['location_id']);
        }
        if (empty($v['state']) || ! in_array($v['state'], ['COMPLETED', 'CANCELLED', 'MERGED'], true)) {
            $q->whereIn('d.status', ['open', 'suspended', 'payment_pending']);
        } else {
            $q->whereIn('d.status', ['COMPLETED' => ['confirmed', 'consigned'], 'CANCELLED' => ['cancelled'], 'MERGED' => ['merged']][$v['state']]);
        }
        if (($v['state'] ?? '') === 'READY_FOR_CHECKOUT') {
            $q->whereNotNull('d.ready_at')->where('d.status', 'open');
        }
        if (($v['state'] ?? '') === 'CHECKOUT_IN_PROGRESS') {
            $q->where('d.status', 'payment_pending');
        }
        if (($v['state'] ?? '') === 'OPEN') {
            $q->whereNull('d.ready_at')->whereIn('d.status', ['open', 'suspended']);
        }
        if (! empty($v['q'])) {
            $q->where(function ($q) use ($v) {
                $q->where('d.label', 'like', '%'.$v['q'].'%')->orWhere('d.client_name', 'like', '%'.$v['q'].'%')->orWhere('d.account_number', $v['q']);
            });
        }
        // Read only summaries. Permission checks use cached branch grants, not one cart query per row.
        $permissions = [];
        $rows = $q->orderByRaw('CASE WHEN d.ready_at IS NULL THEN 1 ELSE 0 END')->orderBy('d.ready_at')->orderByDesc('d.last_activity_at')->get(['d.id', 'd.uuid', 'd.owner_id', 'd.location_id', 'd.status', 'd.ready_at', 'd.account_number', 'd.account_color', 'd.label', 'd.client_name', 'd.client_type_id', 'd.revision', 'd.item_count', 'd.pending_prices', 'd.account_total_cents', 'd.created_at', 'd.last_activity_at', 'u.name as owner_name', 'c.name as customer_name']);
        $visible = $rows->filter(function ($d) use ($actor, &$permissions) {
            $key = $d->location_id.':'.($d->owner_id === $actor->id ? 'own' : PosAccountState::of($d)->value);

            return $permissions[$key] ??= $this->access->allows($actor, $d);
        })->values();
        $page = (int) ($v['page'] ?? 1);
        $slice = $visible->slice(($page - 1) * 100, 100)->values();
        $units = DB::table('pos_draft_items')->whereIn('draft_id', $slice->pluck('id'))->groupBy('draft_id')->selectRaw('draft_id, SUM(quantity) as quantity')->pluck('quantity', 'draft_id');

        return ['qr_payments' => app(\App\Services\Payments\PosPaymentService::class)->forAccounts($actor, $slice->all()), 'qr_enabled' => app(\App\Services\Payments\PosPaymentService::class)->enabled(), 'data' => $slice->map(fn ($d) => ['uuid' => $d->uuid, 'number' => (int) $d->account_number, 'alias' => $d->label ?? '', 'color' => (int) $d->account_color, 'owner_id' => $d->owner_id, 'owner_name' => $d->owner_name, 'customer_name' => $d->customer_name ?: $d->client_name, 'client_type_id' => $d->client_type_id, 'location_id' => $d->location_id, 'state' => PosAccountState::of($d)->value, 'revision' => $d->revision, 'items' => $d->item_count, 'units' => (string) ($units[$d->id] ?? 0), 'total_cents' => (int) $d->account_total_cents, 'provisional' => $d->pending_prices > 0, 'opened_at' => $d->created_at, 'updated_at' => $d->last_activity_at, 'ready_at' => $d->ready_at])->all(), 'total' => $visible->count(), 'ready_count' => $visible->whereNotNull('ready_at')->where('status', 'open')->count(), 'page' => $page, 'last_page' => max(1, (int) ceil($visible->count() / 100))];
    }

    public function activate(User $actor, string $uuid): array
    {
        $draft = $this->get($actor, $uuid);
        DB::table('pos_account_devices')->where('user_id', $actor->id)->where('device_id', $this->device())->update(['last_draft_id' => $draft->id, 'updated_at' => now()]);

        return ['uuid' => $uuid];
    }

    public function change(User $actor, string $uuid, string $action, array $input): array
    {
        $v = Validator::make($input, ['request_id' => 'required|uuid', 'revision' => 'required|integer|min:0', 'alias' => 'nullable|string|max:120', 'reason' => 'nullable|string|max:1000', 'user_id' => 'nullable|integer|exists:users,id'])->validate();

        return app(IdempotencyService::class)->run($actor->id, $v['request_id'], 'pos-account:'.$uuid.':'.$action, $v, function () use ($actor, $uuid, $action, $v) {
            $d = $this->get($actor, $uuid, in_array($action, ['cancel', 'transfer'], true) ? $action : 'edit', true);
            if (in_array($action, ['cancel', 'transfer'], true)) {
                app(\App\Services\Payments\PosPaymentService::class)->assertUnencumbered($d->id);
            }
            $this->assertRevision($d, $v['revision']);
            if (! in_array(PosAccountState::of($d), [PosAccountState::Open, PosAccountState::Ready], true)) {
                throw new \App\Services\Inventory\InventoryException('La cuenta no admite esta modificación.', 'ACCOUNT_LOCKED', [], 409);
            }
            $before = ['alias' => $d->label, 'owner_id' => $d->owner_id, 'state' => PosAccountState::of($d)->value];
            $changes = match ($action) {
                'alias' => ['label' => $v['alias'] ?? null],
                'ready' => ['ready_at' => now()],
                'open' => ['ready_at' => null, 'status' => 'open'],
                'cancel' => ['status' => 'cancelled', 'account_closed_at' => now(), 'active_device_key' => null],
                'transfer' => ['owner_id' => $v['user_id'] ?? null],
                default => abort(404),
            };
            if ($action === 'cancel' && ($requestId = DB::table('public_catalog_requests')->where('draft_id', $d->id)->value('id'))) {
                app(\App\Services\PublicCatalog\MercadoPagoCheckout::class)->assertMutable($requestId);
            }
            if ($action === 'ready') {
                Data::assert($d->item_count > 0, 'Agrega productos antes de enviar a caja.');
            }
            if ($action === 'transfer') {
                $target = User::findOrFail($v['user_id'] ?? 0);
                Data::assert($this->access->at($target, 'edit_own', $d->location_id), 'El vendedor destino no está autorizado en esta sucursal.');
                Data::assert(mb_strlen(trim($v['reason'] ?? '')) >= 5, 'Indica el motivo de la transferencia.');
            }
            Data::update('pos_drafts', $d->id, $changes + ['revision' => $d->revision + 1, 'last_activity_at' => now()]);
            $this->audit($actor, $d, $action, $changes + ['reason' => $v['reason'] ?? null], $before);
            if ($action === 'cancel') {
                $this->finished($d->id, $actor);
            }

            // The previous seller may lose access after a transfer; do not impersonate the recipient.
            return $action === 'transfer' ? ['uuid' => $uuid, 'transferred' => true] : $this->detail($actor, $uuid);
        });
    }

    public function history(User $actor, string $uuid): array
    {
        $d = $this->get($actor, $uuid, 'audit');

        return DB::table('inventory_audits as a')->leftJoin('users as u', 'u.id', '=', 'a.actor_id')
            ->where('a.entity_type', 'pos_draft')->where('a.entity_id', $d->id)->orderByDesc('a.id')
            ->paginate(50, ['a.id', 'a.action', 'a.actor_id', 'u.name as actor_name', 'a.created_at', 'a.old_values', 'a.new_values'])->toArray();
    }

    public function recipients(User $actor, string $uuid): array
    {
        $d = $this->get($actor, $uuid, 'transfer');

        return User::where('status', 'active')->where('id', '!=', $d->owner_id)->orderBy('name')->get()->filter(fn ($user) => $this->access->at($user, 'edit_own', $d->location_id))->map(fn ($user) => ['id' => $user->id, 'name' => $user->name])->values()->all();
    }

    public function assertRevision(object $draft, int $revision): void
    {
        if ((int) $draft->revision !== $revision) {
            throw new \App\Services\Inventory\InventoryException('La cuenta cambió. Conserva tus cambios y revisa la versión del servidor.', 'ACCOUNT_REVISION_CONFLICT', [], 409);
        }
    }

    public function finished(int $draftId, User $actor): void
    {
        Data::update('pos_drafts', $draftId, ['account_closed_at' => now()]);
        $tokens = DB::table('pos_account_tokens')->where('current_draft_id', $draftId)->lockForUpdate()->get();
        foreach ($tokens as $token) {
            DB::table('pos_account_tokens')->where('id', $token->id)->update(['current_draft_id' => null, 'updated_at' => now()]);
            DB::table('pos_account_token_assignments')->where('token_id', $token->id)->whereNull('released_at')->update(['released_at' => now()]);
            $this->audit($actor, (object) ['id' => $draftId], 'token_released', ['token_id' => $token->id]);
        }
    }

    public function inventory(User $actor, string $uuid): array
    {
        $draft = $this->get($actor, $uuid);

        $this->access->authorize($actor, $draft);
        Data::assert($draft->location_id !== null, 'Selecciona el punto de venta para consultar inventario.');
        $rows = DB::table('pos_draft_items as i')->join('pos_drafts as d', 'd.id', '=', 'i.draft_id')->leftJoin('public_catalog_requests as r', 'r.draft_id', '=', 'd.id')
            ->where('d.is_account', true)->where('d.location_id', $draft->location_id)->whereIn('d.status', ['open', 'suspended', 'payment_pending'])
            ->where(fn ($q) => $q->whereNull('r.id')->orWhereNotIn('r.status', ['cancelled', 'rejected']))->whereNotNull('i.product_id')->groupBy('i.product_id')
            ->selectRaw('i.product_id, SUM(CASE WHEN r.id IS NULL THEN i.quantity * i.account_units_milli ELSE 0 END) as committed_milli, SUM(CASE WHEN r.id IS NOT NULL THEN i.quantity * i.account_units_milli ELSE 0 END) as public_milli, SUM(CASE WHEN i.account_units_milli IS NULL THEN 1 ELSE 0 END) as unresolved')->get();
        $ids = $rows->pluck('product_id');
        $availability = app(\App\Services\Inventory\InventoryAvailabilityService::class);
        $context = $availability->context($draft->location_id, productIds: $ids);
        $products = \App\Models\Product::whereIn('id', $ids)->get()->keyBy('id');
        $commitments = $rows->map(function ($row) use ($products, $availability, $context, $draft) {
            $product = $products[$row->product_id];
            $stock = $availability->stock($product, $draft->location_id, demandProjection: [], context: $context);
            $pack = max(1, (int) $product->inventory_pack_size);
            $physical = Fixed::parse(number_format((float) $stock['physical_stock'], 3, '.', ''), 3) * $pack;
            $reserved = Fixed::parse(number_format((float) $stock['reserved_stock'], 3, '.', ''), 3) * $pack;
            $available = Fixed::parse(number_format((float) $stock['available_stock'], 3, '.', ''), 3) * $pack;
            $soft = (int) $row->committed_milli + (int) $row->public_milli;

            return ['product_id' => $row->product_id, 'name' => $product->name, 'committed_milli' => (string) (int) $row->committed_milli, 'public_committed_milli' => (string) (int) $row->public_milli, 'physical_milli' => $stock['physical_stock_known'] ? (string) $physical : null, 'reserved_events_milli' => (string) $reserved, 'available_milli' => (string) $available, 'after_soft_commitments_milli' => (string) ($available - $soft), 'warning' => (bool) $row->unresolved || ! $stock['physical_stock_known'] || $soft > $available];
        })->all();

        return ['location_id' => $draft->location_id, 'commitments' => $commitments, 'note' => 'Unidades físicas equivalentes. Los compromisos de cuentas y pedidos públicos preparados son informativos, no bloquean ni descuentan inventario. Cada pedido se cuenta una vez; las reservas de eventos mantienen su cálculo existente.'];
    }

    public function audit(User $actor, object $draft, string $action, array $after = [], array $before = []): void
    {
        app(AuditService::class)->record($actor->id, 'pos_account_'.$action, 'pos_draft', $draft->id, $after + ['device_id' => request()->header('X-POS-Device')], $before);
    }
}
