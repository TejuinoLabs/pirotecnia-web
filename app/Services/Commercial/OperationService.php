<?php

namespace App\Services\Commercial;

use App\Models\Product;
use App\Models\User;
use App\Services\IntelligentInventory\CaptureService;
use App\Services\Inventory\AuditService;
use App\Services\Inventory\InventoryAccess;
use App\Services\Inventory\InventoryAvailabilityService;
use App\Services\Inventory\InventoryData as Data;
use App\Services\Inventory\InventoryLocationService;
use App\Services\Inventory\InventoryMovementService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class OperationService
{
    public function today(): string
    {
        return now(config('mobile.event_timezone'))->toDateString();
    }

    public function load(int $account, int $id, User $actor, bool $lock = false): object
    {
        app(CommercialAccess::class)->account($actor, $account, $lock);
        $q = DB::table('commercial_operations')->where('account_id', $account)->where('id', $id);
        $op = ($lock ? $q->lockForUpdate() : $q)->first();
        abort_unless($op, 404);

        return $op;
    }

    public function draft(object $op, User $actor, ?int $version = null): object
    {
        Data::assert($op->status === 'draft', 'Este reporte ya fue enviado o confirmado.', 'COMMERCIAL_STATE_CONFLICT');
        abort_unless($op->created_by === $actor->id || app(CommercialAccess::class)->staff($actor, 'review') || app(CommercialAccess::class)->staff($actor, 'finance'), 403);
        $capture = Data::get('inventory_capture_drafts', $op->capture_id, true);
        if ($version !== null) {
            app(CaptureService::class)->editable($capture, $version);
        }

        return $capture;
    }

    public function present(object $op): array
    {
        $capture = Data::get('inventory_capture_drafts', $op->capture_id);
        $result = (array) $op;
        foreach (['proposal', 'interpretation', 'conversation'] as $key) {
            $result[$key] = $key !== 'conversation' && $capture->$key === null ? null : Data::json($capture->$key);
        }
        $result['receipt'] = $op->receipt ? Data::json($op->receipt) : null;
        $result['version'] = $capture->version;
        $result['processing_status'] = $capture->status;
        $result['error'] = $capture->error;
        $result['folio'] = 'COM-'.str_pad((string) $op->id, 8, '0', STR_PAD_LEFT);
        $result['amount'] = Fixed::money($op->amount_cents);
        $result['registered_name'] = User::whereKey($op->created_by)->value('name');
        $result['confirmed_name'] = $op->confirmed_by ? User::whereKey($op->confirmed_by)->value('name') : null;
        $result['lines'] = DB::table('commercial_lines')->where('operation_id', $op->id)->orderBy('id')->get()->all();
        $result['evidence'] = DB::table('inventory_capture_evidence')->where('draft_id', $capture->id)->get(['id', 'mime', 'size', 'sha256', 'transcription'])->map(function ($f) use ($op) {
            $duplicate = DB::table('inventory_capture_evidence as e')->join('commercial_operations as o', 'o.capture_id', '=', 'e.draft_id')->where('o.account_id', $op->account_id)->whereNotNull('o.confirmed_at')->where('o.id', '!=', $op->id)->where('e.sha256', $f->sha256)->exists();

            return (array) $f + ['possible_duplicate' => $duplicate];
        })->all();
        $result['pricing_history'] = DB::table('inventory_audits')->where('entity_type', 'commercial_operation')->where('entity_id', $op->id)->where('action', 'consignment_price_assigned')->orderByDesc('id')->limit(100)->get()->all();
        $result['applications'] = DB::table('commercial_applications')->where('payment_id', $op->id)->orderBy('id')->get()->all();

        return $result;
    }

    public function create(int $account, User $actor, array $input): array
    {
        app(CommercialAccess::class)->capture($actor, $account);
        $data = Validator::make($input, ['request_id' => ['required', 'uuid'], 'text' => ['nullable', 'string', 'max:12000'], 'season_id' => ['nullable', 'integer', 'exists:commercial_seasons,id']])->validate();
        if (isset($data['season_id'])) {
            $data['season_id'] = (int) $data['season_id'];
        }

        return app(\App\Services\Inventory\InventoryTransaction::class)->run(function () use ($account, $actor, $data) {
            $a = app(CommercialAccess::class)->account($actor, $account, true);
            Data::assert(($a->consignment_model ?? 'legacy') !== 'hybrid', 'Opera esta cuenta desde Consignaciones del POS.');
            if (! empty($data['season_id'])) {
                abort_unless(DB::table('commercial_seasons')->where('id', $data['season_id'])->where('account_id', $account)->exists(), 404);
            }
            DB::table('users')->where('id', $actor->id)->lockForUpdate()->first();
            $existing = DB::table('inventory_capture_drafts')->where('user_id', $actor->id)->where('request_id', $data['request_id'])->lockForUpdate()->first();
            if ($existing) {
                Data::assert($existing->context === 'commercial' && $existing->commercial_account_id === $account && DB::table('commercial_operations')->where('capture_id', $existing->id)->value('season_id') === ($data['season_id'] ?? null) && (Data::json($existing->conversation)[0]['text'] ?? '') === ($data['text'] ?? ''), 'La solicitud ya tiene otro contenido.', 'IDEMPOTENCY_KEY_CONFLICT');

                return $this->present(DB::table('commercial_operations')->where('capture_id', $existing->id)->first());
            }
            $capture = Data::insert('inventory_capture_drafts', ['context' => 'commercial', 'commercial_account_id' => $account, 'request_id' => $data['request_id'], 'user_id' => $actor->id, 'conversation' => [['text' => $data['text'] ?? '', 'at' => now()->toIso8601String()]]]);
            $id = Data::insert('commercial_operations', ['account_id' => $account, 'capture_id' => $capture, 'mode' => $a->mode, 'season_id' => $data['season_id'] ?? null, 'created_by' => $actor->id]);

            return $this->present(Data::get('commercial_operations', $id));
        }, 3);
    }

    /** Only the POS orchestrator supplies the persisted checkout; no transport can change mode. */
    public function posDelivery(int $account, User $actor, int $checkout, int $season, string $mode, array $proposal): array
    {
        Data::assert(in_array($mode, ['credit', 'consignment'], true), 'Modalidad no válida.');
        app(CommercialAccess::class)->authorize($actor, $account, 'deliver');
        app(CommercialAccess::class)->authorize($actor, $account, 'prices');
        $header = Data::get('pos_checkouts', $checkout, true);
        Data::assert($header->owner_id === $actor->id, 'Operación ajena.');
        $draft = $this->create($account, $actor, ['request_id' => (string) \Illuminate\Support\Str::uuid(), 'season_id' => $season, 'text' => 'Entrega POS '.$header->uuid]);
        Data::update('commercial_operations', $draft['id'], ['mode' => $mode, 'pos_checkout_id' => $checkout]);
        $saved = $this->save($account, $draft['id'], $actor, $draft['version'], $proposal);
        $pending = $this->submit($account, $draft['id'], $actor, $saved['version']);

        return $this->confirm($account, $draft['id'], $actor, $pending['version']);
    }

    /** Financial recognition at the season close; this is neither a payment nor a resale. */
    public function settleSeason(int $account, int $season, User $actor, int $delta, string $date): array
    {
        app(CommercialAccess::class)->authorize($actor, $account, 'finance');
        $draft = $this->create($account, $actor, ['request_id' => (string) \Illuminate\Support\Str::uuid(), 'season_id' => $season, 'text' => 'Conciliación final de temporada #'.$season]);
        $op = Data::get('commercial_operations', $draft['id']);
        $receipt = ['folio' => $draft['folio'], 'type' => 'season_settlement', 'currency' => 'MXN', 'amount_cents' => $delta, 'confirmed_by' => $actor->id, 'confirmed_at' => now()->toIso8601String(), 'season_id' => $season];
        Data::update('commercial_operations', $op->id, ['type' => 'season_settlement', 'status' => 'confirmed', 'business_date' => $date, 'amount_cents' => $delta, 'confirmed_by' => $actor->id, 'confirmed_at' => now(), 'receipt' => $receipt]);
        Data::update('inventory_capture_drafts', $op->capture_id, ['status' => 'confirmed', 'receipt' => $receipt]);
        $this->entry(Data::get('commercial_operations', $op->id), 'season-close', $delta, $actor);

        return $this->present(Data::get('commercial_operations', $op->id));
    }

    public function proposal(int $account, User $actor, array $input, bool $allowPending = false): array
    {
        $p = Validator::make($input, ['type' => ['required', 'in:delivery,sale,payment,return,adjustment,incident,receipt'], 'date' => ['required', 'date_format:Y-m-d', 'before_or_equal:'.$this->today()],
            'currency' => ['required', 'in:MXN'], 'amount' => ['nullable'], 'method' => ['nullable', 'in:cash,transfer,mixed,deposit,other'],
            'cash_received_cents' => ['nullable', 'integer', 'min:0'], 'transfer_received_cents' => ['nullable', 'integer', 'min:0'], 'reference' => ['nullable', 'string', 'max:255'], 'notes' => ['nullable', 'string', 'max:2000'],
            'location_id' => ['nullable', 'integer', 'exists:inventory_locations,id'], 'related_id' => ['nullable', 'integer', 'exists:commercial_operations,id'],
            'physical_stock_confirmed' => ['sometimes', 'boolean'], 'document_reviewed' => ['required', 'boolean'], 'duplicate_reviewed' => ['sometimes', 'boolean'], 'difference' => ['sometimes', 'boolean'],
            'items' => ['present', 'array', 'max:50'], 'items.*.product_id' => ['nullable', 'integer', 'exists:products,id'],
            'items.*.delivery_line_id' => ['nullable', 'integer', 'exists:commercial_lines,id'], 'items.*.quantity' => ['required'], 'items.*.unit_price' => ['nullable'],
            'items.*.presentation_id' => ['nullable', 'integer', 'exists:product_presentations,id'], 'items.*.presentation_label' => ['nullable', 'string', 'max:120'], 'items.*.presentation_quantity' => ['nullable', 'string'],
            'items.*.discount_cents' => ['sometimes', 'integer', 'min:0'],
            'items.*.consumer_amount' => ['nullable'], 'items.*.unit' => ['required', 'string', 'max:100'],
            'items.*.inventory_movement_id' => ['nullable', 'integer', 'exists:inventory_movements,id']])->validate();
        app(CommercialAccess::class)->authorize($actor, $account, $p['type'] === 'receipt' ? 'receive' : 'report');
        if ($p['type'] === 'delivery') {
            app(CommercialAccess::class)->authorize($actor, $account, 'deliver');
        }
        if ($p['type'] === 'adjustment') {
            app(CommercialAccess::class)->authorize($actor, $account, 'finance');
        }
        if (in_array($p['type'], ['payment', 'adjustment'])) {
            $cents = Fixed::parse($p['amount'] ?? null, 2, $p['type'] === 'adjustment');
            Data::assert($p['type'] === 'adjustment' ? $cents !== 0 : $cents > 0, 'El importe debe ser válido y distinto de cero.');
            Data::assert($p['type'] !== 'payment' || ! empty($p['method']), 'Selecciona el método de pago.');
            if ($p['type'] === 'payment' && ($p['method'] ?? null) === 'mixed') {
                Data::assert(($p['cash_received_cents'] ?? 0) > 0 && ($p['transfer_received_cents'] ?? 0) > 0 && $cents === $p['cash_received_cents'] + $p['transfer_received_cents'], 'Los medios del abono mixto deben sumar el importe.');
            }
            $p['amount'] = Fixed::money($cents);
        }
        Data::assert((! in_array($p['type'], ['incident', 'adjustment']) && ! ($p['type'] === 'receipt' && ($p['difference'] ?? false))) || mb_strlen(trim($p['notes'] ?? '')) >= 5, 'Explica el motivo.');
        Data::assert(! in_array($p['type'], ['delivery', 'sale', 'return']) || count($p['items']) > 0, 'Identifica los artículos.');
        Data::assert(in_array($p['type'], ['delivery', 'sale', 'return']) || count($p['items']) === 0, 'Esta operación no admite líneas de mercancía.');
        if ($p['related_id'] ?? null) {
            Data::assert(DB::table('commercial_operations')->where('account_id', $account)->where('id', $p['related_id'])->exists(), 'La referencia no pertenece a esta cuenta.');
        }
        $total = 0;
        $allocated = [];
        foreach ($p['items'] as &$line) {
            $milli = Fixed::parse($line['quantity'], 3);
            Data::assert($milli > 0 && $milli <= 1000000000, 'Cantidad inválida.');
            if ($p['type'] === 'delivery') {
                Data::assert(! empty($line['product_id']), 'Selecciona el artículo.');
                $product = Product::findOrFail($line['product_id']);
                $price = ($line['unit_price'] ?? null) === null && $allowPending ? null : Fixed::parse($line['unit_price'] ?? null);
            } else {
                Data::assert(! empty($line['delivery_line_id']), 'Selecciona la entrega original.');
                $original = DB::table('commercial_lines as l')->join('commercial_operations as o', 'o.id', '=', 'l.operation_id')->where('l.id', $line['delivery_line_id'])->where('o.account_id', $account)->where('o.type', 'delivery')->where('o.status', 'confirmed')->select('l.*', 'o.mode as delivery_mode')->lockForUpdate()->first();
                Data::assert($original !== null, 'La entrega no pertenece a esta cuenta o no está confirmada.');
                $product = Product::findOrFail($original->product_id);
                Data::assert($original->unit_price_cents !== null, 'Asigna primero el precio pendiente de esta entrega.');
                $price = $original->unit_price_cents;
                $line['product_id'] = $product->id;
                $line['delivery_mode'] = $original->delivery_mode;
            }
            Data::assert($line['unit'] === $product->unit, 'La unidad no coincide; no se convierten cajas en piezas automáticamente.');
            Data::assert($product->active, 'El artículo «'.$product->display_name.'» está inactivo. Revisa su configuración en Productos.');
            Data::assert($product->tracks_inventory, 'El artículo «'.$product->display_name.'» no tiene control de inventario por cantidad, requerido para crédito y consignación. Revisa su configuración en Productos.');
            Data::assert(! $product->tracks_individual_assets, 'El artículo «'.$product->display_name.'» requiere identificación individual y no admite esta entrega por cantidad.');
            $line['quantity'] = Fixed::quantity($milli);
            $line['quantity_milli'] = $milli;
            $line['unit_price'] = $price === null ? null : Fixed::money($price);
            $line['unit_price_cents'] = $price;
            $line['amount_cents'] = $price === null ? null : Fixed::line($milli, $price);
            if ($p['type'] === 'delivery' && ! empty($line['discount_cents'])) {
                app(\App\Services\Cashier\PosDiscountService::class)->authorize($actor);
                Data::assert($line['discount_cents'] <= $line['amount_cents'], 'El descuento excede el importe.');
                $line['amount_cents'] -= $line['discount_cents'];
            }
            if ($p['type'] !== 'delivery') {
                $used = (int) DB::table('commercial_lines as l')->join('commercial_operations as o', 'o.id', '=', 'l.operation_id')->where('l.delivery_line_id', $original->id)->where('o.status', 'confirmed')->whereIn('o.type', ['sale', 'return'])->lockForUpdate()->get(['l.quantity_milli'])->sum('quantity_milli');
                $before = $used + ($allocated[$original->id] ?? 0);
                Data::assert($before + $milli <= $original->quantity_milli, 'La cantidad excede lo que permanece bajo custodia.');
                $line['amount_cents'] = $original->discount_cents > 0 ? \App\Services\Cashier\PosDiscountService::proportion($original->amount_cents, $before + $milli, $original->quantity_milli) - \App\Services\Cashier\PosDiscountService::proportion($original->amount_cents, $before, $original->quantity_milli) : Fixed::line($before + $milli, $price) - Fixed::line($before, $price);
                $allocated[$original->id] = ($allocated[$original->id] ?? 0) + $milli;
            }
            $line['name'] = $product->display_name;
            $line['consumer_amount_cents'] = ($line['consumer_amount'] ?? null) !== null && $line['consumer_amount'] !== '' ? Fixed::parse($line['consumer_amount']) : null;
            $total += $line['amount_cents'];
        }
        unset($line);
        if (in_array($p['type'], ['delivery', 'sale', 'return'])) {
            $p['amount'] = Fixed::money($total);
        }

        return $p;
    }

    public function save(int $account, int $id, User $actor, int $version, array $input): array
    {
        return app(\App\Services\Inventory\InventoryTransaction::class)->run(function () use ($account, $id, $actor, $version, $input) {
            $op = $this->load($account, $id, $actor, true);
            $capture = $this->draft($op, $actor, $version);
            $p = $this->proposal($account, $actor, $input, $op->mode === 'consignment');
            $this->seasonProposal($op, $p);
            Data::update('inventory_capture_drafts', $capture->id, ['proposal' => $p, 'version' => $version + 1, 'status' => 'pending_confirmation', 'error' => null]);
            Data::update('commercial_operations', $id, ['type' => $p['type'], 'business_date' => $p['date'], 'amount_cents' => isset($p['amount']) ? Fixed::parse($p['amount'], 2, true) : 0, 'method' => $p['method'] ?? null, 'reference' => $p['reference'] ?? null, 'notes' => $p['notes'] ?? null, 'related_id' => $p['related_id'] ?? null]);
            app(AuditService::class)->record($actor->id, 'commercial_draft_reviewed', 'commercial_operation', $id);

            return $this->present(Data::get('commercial_operations', $id));
        }, 3);
    }

    public function submit(int $account, int $id, User $actor, int $version): array
    {
        return app(\App\Services\Inventory\InventoryTransaction::class)->run(function () use ($account, $id, $actor, $version) {
            $op = $this->load($account, $id, $actor, true);
            if ($op->status === 'pending') {
                return $this->present($op);
            }
            $capture = $this->draft($op, $actor, $version);
            $p = $this->proposal($account, $actor, Data::json($capture->proposal), $op->mode === 'consignment');
            $this->seasonProposal($op, $p);
            Data::assert($capture->status === 'pending_confirmation', 'Revisa y guarda primero el borrador.');
            $this->openDate($account, $p['date']);
            $a = Data::get('commercial_accounts', $account);
            Data::assert($a->authorization === 'approved' && ($a->active || ! in_array($p['type'], ['delivery', 'sale'])), 'Cuenta inactiva o sin autorización administrativa.');
            Data::update('commercial_operations', $id, ['status' => 'pending', 'requires_resolution' => $p['type'] === 'incident']);
            Data::update('inventory_capture_drafts', $capture->id, ['version' => $version + 1]);
            $this->auditNotify($actor, $account, $id, 'submitted');

            return $this->present(Data::get('commercial_operations', $id));
        }, 3);
    }

    public function openDate(int $account, string $date): void
    {
        $closed = DB::table('commercial_cuts')->where('account_id', $account)->orderByDesc('to_date')->lockForUpdate()->value('to_date');
        Data::assert(! $closed || $date > $closed, 'El periodo está cerrado. Registra la corrección en un periodo abierto.', 'COMMERCIAL_PERIOD_CLOSED');
    }

    private function confirmAccess(object $op, User $actor): void
    {
        $ability = match ($op->type) {
            'payment', 'adjustment', 'payment_reversal' => 'finance', 'delivery' => 'deliver', 'receipt' => 'receive', default => 'review'
        };
        app(CommercialAccess::class)->authorize($actor, $op->account_id, $ability);
        if ($op->type === 'payment' && app(\App\Services\Authorization\AuthorizationService::class)->scoped($actor)) {
            $intent = DB::table('pos_season_payment_requests')->where('operation_id', $op->id)->first();
            if ($intent) {
                $body = json_decode(\Illuminate\Support\Facades\Crypt::decryptString($intent->body), true, flags: JSON_THROW_ON_ERROR);
                abort_unless(app(\App\Services\Cashier\PosAccess::class)->at($actor, 'sales.payment.approve', $body['location_id']), 403);
            } elseif (! $op->pos_checkout_id) {
                app(\App\Services\Authorization\AuthorizationService::class)->authorize($actor, 'finance.payment.approve', new \App\Services\Authorization\AccessContext('commercial_account', $op->account_id));
            }
        }
        if ($op->type === 'payment' && $op->created_by === $actor->id) {
            if (app(\App\Services\Authorization\AuthorizationService::class)->scoped($actor)) {
                $checkout = $op->pos_checkout_id ? DB::table('pos_checkouts')->find($op->pos_checkout_id) : null;
                abort_unless($checkout && $checkout->owner_id === $actor->id, 403, 'El abono requiere validación de otra persona.');
            }
            $partner = DB::table('commercial_members')->where('account_id', $op->account_id)->where('user_id', $actor->id)->where('active', true)->exists();
            $explicitPartner = $actor->roles()->where('name', 'commercial_partner')->exists() || $actor->role?->name === 'commercial_partner';
            Data::assert(! $partner || (! $explicitPartner && app(\App\Services\Inventory\InventoryAccess::class)->allows($actor, 'platform.admin')), 'El pago reportado por un miembro de la cuenta requiere validación de otra persona.', 'COMMERCIAL_INDEPENDENT_REVIEW_REQUIRED');
        }
        if ($op->type === 'delivery') {
            app(CommercialAccess::class)->authorize($actor, $op->account_id, 'prices');
        }
    }

    public function confirm(int $account, int $id, User $actor, int $version): array
    {
        return app(\App\Services\Inventory\InventoryTransaction::class)->run(function () use ($account, $id, $actor, $version) {
            $op = $this->load($account, $id, $actor, true);
            $this->confirmAccess($op, $actor);
            if ($op->status === 'confirmed') {
                return $this->present($op);
            }
            Data::assert($op->status === 'pending' && $op->type !== 'incident', 'El reporte no está pendiente de validación.');
            $capture = Data::get('inventory_capture_drafts', $op->capture_id, true);
            Data::assert($capture->version === $version, 'La versión cambió. Recarga el reporte.', 'DRAFT_CONFLICT');
            $this->openDate($account, $op->business_date);
            $p = $this->proposalForConfirmation($op, $actor, Data::json($capture->proposal));
            $a = Data::get('commercial_accounts', $account);
            Data::assert($a->authorization === 'approved' && ($a->active || ! in_array($op->type, ['delivery', 'sale'])), 'Cuenta sin autorización o inactiva.');
            if (collect($this->present($op)['evidence'])->contains('possible_duplicate', true)) {
                Data::assert($p['duplicate_reviewed'] ?? false, 'Revisa el posible comprobante duplicado.');
            }
            if (in_array($op->type, ['delivery', 'sale', 'return'])) {
                $this->confirmGoods($op, $p, $a, $actor);
            }
            if ($op->type === 'payment') {
                if ($op->season_id) {
                    $this->entry($op, 'season-payment', -$op->amount_cents, $actor);
                }
            }
            if ($op->type === 'adjustment') {
                $this->entry($op, 'adjustment', $op->amount_cents, $actor);
            }
            if ($op->type === 'receipt') {
                $delivery = $op->related_id ? $this->load($account, $op->related_id, $actor, true) : null;
                Data::assert($delivery && $delivery->type === 'delivery' && $delivery->status === 'confirmed', 'Selecciona una entrega confirmada de esta cuenta.');
                $previous = DB::table('commercial_operations')->where('receipt_for', $delivery->id)->lockForUpdate()->first();
                Data::assert(! $previous, 'Esta entrega ya tiene una confirmación de recepción.');
                Data::update('commercial_operations', $id, ['receipt_for' => $delivery->id, 'requires_resolution' => $p['difference'] ?? false]);
            }
            $pendingPrices = DB::table('commercial_lines')->where('operation_id', $id)->whereNull('unit_price_cents')->count();
            $lineCount = DB::table('commercial_lines')->where('operation_id', $id)->count();
            Data::update('commercial_operations', $id, ['pricing_status' => $pendingPrices === 0 ? 'valued' : ($pendingPrices === $lineCount ? 'pending' : 'partial')]);
            $receipt = ['pricing_status' => $pendingPrices === 0 ? 'valued' : ($pendingPrices === $lineCount ? 'pending' : 'partial'), 'folio' => 'COM-'.str_pad((string) $id, 8, '0', STR_PAD_LEFT), 'currency' => 'MXN', 'type' => $op->type, 'amount' => Fixed::money($op->amount_cents), 'amount_cents' => $op->amount_cents, 'proposal' => $p, 'season_id' => $op->season_id, 'registered_by' => $op->created_by, 'confirmed_by' => $actor->id, 'confirmed_at' => now()->toIso8601String()];
            Data::update('commercial_operations', $id, ['status' => 'confirmed', 'confirmed_by' => $actor->id, 'confirmed_at' => now(), 'receipt' => $receipt]);
            Data::update('inventory_capture_drafts', $capture->id, ['status' => 'confirmed', 'version' => $version + 1, 'receipt' => $receipt]);
            $this->auditNotify($actor, $account, $id, 'confirmed');

            return $this->present(Data::get('commercial_operations', $id));
        }, 3);
    }

    private function seasonProposal(object $op, array $p): void
    {
        app(SeasonService::class)->validate($op->account_id, $op->season_id, $p['date']);
        Data::assert(! $op->season_id || $p['type'] !== 'adjustment', 'Los ajustes de temporada requieren una corrección identificada, no un cargo general.');
        foreach ($p['items'] as $line) {
            if (! empty($line['delivery_line_id'])) {
                $season = DB::table('commercial_lines as l')->join('commercial_operations as o', 'o.id', '=', 'l.operation_id')->where('l.id', $line['delivery_line_id'])->value('o.season_id');
                Data::assert($season === $op->season_id, 'La entrega pertenece a otra temporada.', 'SEASON_DELIVERY_MISMATCH');
            }
        }
        if (! empty($p['related_id'])) {
            $related = DB::table('commercial_operations')->where('account_id', $op->account_id)->where('id', $p['related_id'])->first();
            Data::assert($related && $related->season_id === $op->season_id, 'La referencia pertenece a otra temporada.', 'SEASON_OPERATION_MISMATCH');
        }
    }

    private function proposalForConfirmation(object $op, User $actor, array $p): array
    {
        // Reviewers validate the immutable submitted proposal; membership report grants are not required for staff validation.
        $data = $p;
        $this->seasonProposal($op, $p);
        Data::assert(($p['type'] ?? null) === $op->type && ($p['date'] ?? null) === $op->business_date, 'El reporte cambió.');
        if ($op->related_id) {
            $this->load($op->account_id, $op->related_id, $actor);
        }

        return $data;
    }

    private function confirmGoods(object $op, array $p, object $a, User $actor): void
    {
        if ($op->type === 'delivery') {
            Data::assert(User::whereKey($a->principal_id)->where('status', 'active')->lockForUpdate()->first() !== null, 'La cuenta necesita un responsable principal activo.');
            Data::assert($op->pos_checkout_id !== null || $op->mode === $a->mode, 'La modalidad cambió. Crea un borrador con las condiciones vigentes.');
            Data::assert(! empty($p['location_id']), 'Selecciona el almacén de origen.');
            app(InventoryAccess::class)->authorize($actor, 'inventory.dispatch');
            app(InventoryLocationService::class)->assertStorage(Data::get('inventory_locations', $p['location_id']));
        }
        if ($op->type === 'return') {
            app(InventoryAccess::class)->authorize($actor, 'inventory.return');
            Data::assert(! empty($p['location_id']), 'Selecciona el almacén de recepción.');
            app(InventoryLocationService::class)->assertStorage(Data::get('inventory_locations', $p['location_id']));
        }
        $products = Product::whereIn('id', array_column($p['items'], 'product_id'))->orderBy('id')->lockForUpdate()->get()->keyBy('id');
        foreach ($p['items'] as $line) {
            $product = $products[$line['product_id']];
            Data::assert($product->active && $product->tracks_inventory && ! $product->tracks_individual_assets && $product->unit === $line['unit'], 'El artículo cambió o no admite esta operación.');
            if ($product->requires_document_review) {
                app(InventoryAccess::class)->authorize($actor, 'inventory.capture.regulated');
                Data::assert(($p['document_reviewed'] ?? false) && $op->reference && collect($this->present($op)['evidence'])->contains(fn ($e) => str_starts_with($e['mime'], 'image/') || $e['mime'] === 'application/pdf'), 'Requiere referencia, documento y revisión humana de distribución autorizada.');
            }
            $milli = $line['quantity_milli'];
            $origin = null;
            if ($op->type !== 'delivery') {
                $origin = DB::table('commercial_lines as l')->join('commercial_operations as o', 'o.id', '=', 'l.operation_id')->where('l.id', $line['delivery_line_id'])->where('o.account_id', $op->account_id)->where('o.type', 'delivery')->where('o.status', 'confirmed')->select('l.*', 'o.mode as delivery_mode', 'o.business_date as delivery_date', 'o.pos_checkout_id as original_checkout_id')->lockForUpdate()->first();
                Data::assert($origin && $origin->product_id === $product->id && $origin->unit_price_cents === $line['unit_price_cents'], 'Entrega original inválida.');
                Data::assert($op->business_date >= $origin->delivery_date, 'La operación no puede ser anterior a la entrega.');
                $used = DB::table('commercial_lines as l')->join('commercial_operations as o', 'o.id', '=', 'l.operation_id')->where('l.delivery_line_id', $origin->id)->where('o.status', 'confirmed')->whereIn('o.type', ['sale', 'return'])->lockForUpdate()->get(['l.quantity_milli'])->sum('quantity_milli');
                $inThisOperation = DB::table('commercial_lines')->where('operation_id', $op->id)->where('delivery_line_id', $origin->id)->lockForUpdate()->get(['quantity_milli'])->sum('quantity_milli');
                Data::assert($used + $inThisOperation + $milli <= $origin->quantity_milli, 'Cantidad superior a la mercancía pendiente de esta entrega.');
                $expectedAmount = $origin->discount_cents > 0 ? \App\Services\Cashier\PosDiscountService::proportion($origin->amount_cents, $used + $inThisOperation + $milli, $origin->quantity_milli) - \App\Services\Cashier\PosDiscountService::proportion($origin->amount_cents, $used + $inThisOperation, $origin->quantity_milli) : Fixed::line($used + $inThisOperation + $milli, $origin->unit_price_cents) - Fixed::line($used + $inThisOperation, $origin->unit_price_cents);
                Data::assert($expectedAmount === $line['amount_cents'], 'La conciliación de centavos cambió; solicita revisión del borrador.');
            }
            $from = $op->type === 'delivery' ? $p['location_id'] : $a->location_id;
            $to = $op->type === 'sale' ? null : ($op->type === 'delivery' ? $a->location_id : $p['location_id']);
            $pendingStock = 0;
            $moveMilli = $milli;
            if ($op->type === 'delivery' && empty($line['inventory_movement_id'])) {
                $stock = app(InventoryAvailabilityService::class)->stock($product, $from, demandProjection: []);
                if ($milli > (int) round($stock['available_stock'] * 1000)) {
                    Data::assert($op->pos_checkout_id !== null, 'La entrega comercial requiere existencias disponibles; los faltantes del POS se concilian por separado.', 'PHYSICAL_STOCK_CONFIRMATION_REQUIRED');
                    $moveMilli = max(0, (int) round($stock['available_stock'] * 1000));
                    $pendingStock = $milli - $moveMilli;
                }
            }
            if ($line['inventory_movement_id'] ?? null) {
                $move = Data::get('inventory_movements', $line['inventory_movement_id'], true);
                Data::assert($move->product_id === $product->id && $move->from_location_id === $from && $move->to_location_id === $to && (int) round((float) $move->quantity * 1000) === $milli && ! DB::table('commercial_lines')->where('inventory_movement_id', $move->id)->exists() && ! DB::table('inventory_movements')->where('source_type', 'movement_correction')->where('source_id', $move->id)->exists(), 'Movimiento inválido, revertido o ya vinculado.');
                $movement = $move->id;
            } else {
                $type = match ($op->type) {
                    'delivery' => 'stand_transfer', 'sale' => 'sale', 'return' => 'stand_return'
                };
                $movement = $moveMilli > 0 ? app(InventoryMovementService::class)->record($product->id, $moveMilli / 1000, $from, $to, $type, $actor->id, $op->notes ?: 'Operación comercial #'.$op->id, 'commercial_'.$op->type, $op->id, $op->reference) : null;
            }
            $lineId = Data::insert('commercial_lines', ['operation_id' => $op->id, 'delivery_line_id' => $origin?->id, 'product_id' => $product->id, 'product_name' => $product->display_name, 'unit' => $product->unit, 'quantity_milli' => $milli, 'unit_price_cents' => $line['unit_price_cents'], 'amount_cents' => $line['amount_cents'], 'presentation_id' => $line['presentation_id'] ?? null, 'presentation_label' => $line['presentation_label'] ?? null, 'presentation_quantity' => $line['presentation_quantity'] ?? null, 'discount_cents' => $op->type === 'delivery' ? ($line['discount_cents'] ?? 0) : 0, 'consumer_amount_cents' => $line['consumer_amount_cents'], 'inventory_movement_id' => $movement]);
            if ($pendingStock > 0) {
                $pendingId = Data::insert('commercial_stock_reconciliations', ['line_id' => $lineId, 'product_id' => $product->id, 'source_location_id' => $from, 'destination_location_id' => $to, 'quantity_milli' => $pendingStock]);
                app(\App\Services\Inventory\InventoryAlertService::class)->stock($product->id, $from, $actor->id);
                app(AuditService::class)->record($actor->id, 'pos_commercial_stock_pending', 'commercial_stock_reconciliation', $pendingId, ['operation_id' => $op->id, 'quantity_milli' => $pendingStock, 'physical_stock_confirmed' => (bool) ($p['physical_stock_confirmed'] ?? false)]);
            }
            if ($op->type === 'delivery' && $op->mode === 'credit') {
                $this->entry($op, 'delivery-line-'.$lineId, $line['amount_cents'], $actor);
            }
            if ($op->type === 'sale' && $origin->delivery_mode === 'consignment') {
                $this->entry($op, 'sale-'.$movement, $line['amount_cents'], $actor);
            }
            if ($op->type === 'return' && $origin->original_checkout_id) {
                $header = Data::get('pos_checkouts', $origin->original_checkout_id);
                $receipt = json_decode(\Illuminate\Support\Facades\Crypt::decryptString($header->receipt), true, flags: JSON_THROW_ON_ERROR);
                if (($receipt['sale_mode'] ?? null) === 'mixed' && ($receipt['delivery_value_cents'] ?? 0) > 0) {
                    $returned = (int) DB::table('commercial_lines as l')->join('commercial_operations as o', 'o.id', '=', 'l.operation_id')->where('o.type', 'return')->where(fn ($q) => $q->where('o.status', 'confirmed')->orWhere('o.id', $op->id))->whereIn('l.delivery_line_id', DB::table('commercial_lines')->where('operation_id', DB::table('commercial_operations')->where('pos_checkout_id', $header->id)->where('type', 'delivery')->value('id'))->select('id'))->sum('l.amount_cents');
                    $basis = max(0, $receipt['totals_by_mode']['cash'] + $receipt['totals_by_mode']['credit'] - (int) ($receipt['shipping_cents'] ?? 0));
                    $total = $receipt['delivery_value_cents'];
                    $after = \App\Services\Cashier\PosDiscountService::proportion($basis, $returned, $total);
                    $before = \App\Services\Cashier\PosDiscountService::proportion($basis, $returned - $line['amount_cents'], $total);
                    $this->entry($op, 'pos-return-'.$lineId, -($after - $before), $actor);
                }
            }
            if ($op->type === 'return' && $origin->delivery_mode === 'credit') {
                app(CommercialAccess::class)->authorize($actor, $op->account_id, 'finance');
                $this->entry($op, 'return-'.$movement, -$line['amount_cents'], $actor);
            }
        }
    }

    public function entry(object $op, string $key, int $amount, User $actor, ?int $application = null, ?string $date = null): int
    {
        return Data::insert('commercial_ledger', ['account_id' => $op->account_id, 'operation_id' => $op->id, 'application_id' => $application, 'entry_key' => $key, 'kind' => $op->type, 'amount_cents' => $amount, 'business_date' => $date ?? $op->business_date, 'created_by' => $actor->id]);
    }

    public function apply(int $account, int $payment, User $actor, array $input): array
    {
        app(CommercialAccess::class)->authorize($actor, $account, 'finance');
        $data = Validator::make($input, ['request_id' => ['required', 'uuid'], 'amount' => ['required'], 'charge_id' => ['nullable', 'integer', 'exists:commercial_operations,id']])->validate();
        $amount = Fixed::parse($data['amount']);
        Data::assert($amount > 0, 'El abono debe ser positivo.');

        return app(\App\Services\Inventory\InventoryTransaction::class)->run(function () use ($account, $payment, $actor, $data, $amount) {
            $op = $this->load($account, $payment, $actor, true);
            Data::assert(! $op->season_id, 'El abono ya pertenece a la cuenta de temporada; no se reparte entre ventas.', 'SEASON_PAYMENT_ALREADY_POSTED');
            $this->openDate($account, $this->today());
            $existing = DB::table('commercial_applications')->where('created_by', $actor->id)->where('request_id', $data['request_id'])->lockForUpdate()->first();
            if ($existing) {
                Data::assert($existing->account_id === $account && $existing->payment_id === $payment && $existing->amount_cents === $amount && $existing->charge_id === ($data['charge_id'] ?? null), 'La solicitud ya tiene otra aplicación.', 'IDEMPOTENCY_KEY_CONFLICT');

                return (array) $existing;
            }
            Data::assert($op->type === 'payment' && $op->status === 'confirmed', 'El pago no está confirmado.');
            $used = (int) DB::table('commercial_applications')->where('payment_id', $payment)->lockForUpdate()->get(['amount_cents'])->sum('amount_cents');
            Data::assert($used + $amount <= $op->amount_cents, 'La aplicación excede el pago disponible.');
            if ($data['charge_id'] ?? null) {
                $charge = $this->load($account, $data['charge_id'], $actor, true);
                Data::assert(! $charge->season_id, 'No se puede aplicar dinero del historial a otra cuenta de temporada.', 'SEASON_PAYMENT_MISMATCH');
                $debit = (int) DB::table('commercial_ledger')->where('operation_id', $charge->id)->where('amount_cents', '>', 0)->lockForUpdate()->get(['amount_cents'])->sum('amount_cents');
                $allocated = (int) DB::table('commercial_applications as a')->join('commercial_operations as p', 'p.id', '=', 'a.payment_id')->where('a.charge_id', $charge->id)->where('p.status', 'confirmed')->lockForUpdate()->get(['a.amount_cents'])->sum('amount_cents');
                Data::assert($charge->status === 'confirmed' && $debit > 0 && $allocated + $amount <= $debit, 'El cargo no admite esta aplicación.');
            }
            $id = Data::insert('commercial_applications', ['account_id' => $account, 'payment_id' => $payment, 'charge_id' => $data['charge_id'] ?? null, 'amount_cents' => $amount, 'business_date' => $this->today(), 'created_by' => $actor->id, 'request_id' => $data['request_id']]);
            $this->entry($op, 'application-'.$id, -$amount, $actor, $id, $this->today());
            $this->auditNotify($actor, $account, $payment, 'applied-'.$id);

            return (array) Data::get('commercial_applications', $id);
        }, 3);
    }

    public function reversePayment(int $account, int $payment, User $actor, array $input): array
    {
        app(CommercialAccess::class)->authorize($actor, $account, 'finance');
        $data = Validator::make($input, ['request_id' => ['required', 'uuid'], 'reason' => ['required', 'string', 'min:5', 'max:2000']])->validate();

        return app(\App\Services\Inventory\InventoryTransaction::class)->run(function () use ($account, $payment, $actor, $data) {
            $op = $this->load($account, $payment, $actor, true);
            $previous = DB::table('commercial_operations')->where('account_id', $account)->where('related_id', $payment)->where('type', 'payment_reversal')->lockForUpdate()->first();
            if ($previous) {
                return $this->present($previous);
            }
            Data::assert($op->type === 'payment' && $op->status === 'confirmed', 'No se puede revertir este pago.');
            if ($op->season_id) {
                Data::assert(DB::table('commercial_seasons')->where('id', $op->season_id)->whereNull('closed_at')->exists(), 'La temporada está cerrada.', 'SEASON_CLOSED');
            }
            $this->openDate($account, $this->today());
            $new = $this->create($account, $actor, ['request_id' => $data['request_id'], 'text' => 'Reversión: '.$data['reason'], 'season_id' => $op->season_id]);
            $reversal = Data::get('commercial_operations', $new['id']);
            Data::assert($reversal->status === 'draft', 'La solicitud ya fue utilizada.');
            $applied = (int) DB::table('commercial_applications')->where('payment_id', $payment)->lockForUpdate()->get(['amount_cents'])->sum('amount_cents');
            $receipt = ['folio' => $new['folio'], 'type' => 'payment_reversal', 'amount_cents' => $op->amount_cents, 'reversed_applied_cents' => $applied, 'season_id' => $op->season_id, 'original_id' => $payment, 'reason' => $data['reason'], 'confirmed_by' => $actor->id, 'confirmed_at' => now()->toIso8601String()];
            Data::update('commercial_operations', $reversal->id, ['type' => 'payment_reversal', 'status' => 'confirmed', 'related_id' => $payment, 'business_date' => $this->today(), 'amount_cents' => $op->amount_cents, 'notes' => $data['reason'], 'confirmed_by' => $actor->id, 'confirmed_at' => now(), 'receipt' => $receipt]);
            $reversal = Data::get('commercial_operations', $reversal->id);
            if ($applied || $op->season_id) {
                $this->entry($reversal, 'reversal', $op->season_id ? $op->amount_cents : $applied, $actor);
            }
            Data::update('commercial_operations', $payment, ['status' => 'reverted']);
            Data::update('inventory_capture_drafts', $reversal->capture_id, ['status' => 'confirmed', 'receipt' => $receipt]);
            $this->auditNotify($actor, $account, $reversal->id, 'reversed');

            return $this->present($reversal);
        }, 3);
    }

    public function decide(int $account, int $id, User $actor, string $action, string $reason): array
    {
        Data::assert(mb_strlen(trim($reason)) >= 5 && mb_strlen($reason) <= 2000, 'Explica el motivo o resolución.');

        return app(\App\Services\Inventory\InventoryTransaction::class)->run(function () use ($account, $id, $actor, $action, $reason) {
            $op = $this->load($account, $id, $actor, true);
            if ($action === 'cancel') {
                abort_unless($op->created_by === $actor->id || app(CommercialAccess::class)->staff($actor, 'review'), 403);
                Data::assert(in_array($op->status, ['draft', 'pending']), 'La operación confirmada no se elimina ni cancela.');
                $status = 'cancelled';
            } else {
                app(CommercialAccess::class)->authorize($actor, $account, in_array($op->type, ['payment', 'adjustment']) && in_array($action, ['reject', 'revise']) ? 'finance' : 'review');
                if ($action === 'resolve') {
                    Data::assert($op->requires_resolution && ! $op->resolved_at && ! in_array($op->status, ['cancelled', 'rejected']), 'La incidencia ya no está abierta.');
                    Data::update('commercial_operations', $id, ['resolved_by' => $actor->id, 'resolved_at' => now(), 'resolution' => $reason]);
                    $status = 'confirmed';
                } else {
                    Data::assert(in_array($action, ['reject', 'revise']) && $op->status === 'pending', 'Solo se revisan reportes pendientes.');
                    $status = $action === 'revise' ? 'draft' : 'rejected';
                }
            }
            $values = ['status' => $status, 'resolution' => $reason];
            if ($status === 'confirmed' && ! $op->confirmed_at) {
                $values += ['confirmed_by' => $actor->id, 'confirmed_at' => now(), 'receipt' => ['folio' => 'COM-'.str_pad((string) $id, 8, '0', STR_PAD_LEFT), 'resolution' => $reason, 'confirmed_by' => $actor->id]];
            }
            Data::update('commercial_operations', $id, $values);
            Data::update('inventory_capture_drafts', $op->capture_id, ['status' => $status, 'version' => DB::raw('version + 1')]);
            $this->auditNotify($actor, $account, $id, $action);

            return $this->present(Data::get('commercial_operations', $id));
        }, 3);
    }

    private function auditNotify(User $actor, int $account, int $id, string $action): void
    {
        app(AuditService::class)->record($actor->id, 'commercial_'.$action, 'commercial_operation', $id, ['account_id' => $account]);
        app(CommercialNotifications::class)->send($account, $id, $action);
    }
}
