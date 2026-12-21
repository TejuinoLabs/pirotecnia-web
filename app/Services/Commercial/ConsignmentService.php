<?php

namespace App\Services\Commercial;

use App\Models\Product;
use App\Models\User;
use App\Services\Inventory\AuditService;
use App\Services\Inventory\IdempotencyService;
use App\Services\Inventory\InventoryAvailabilityService;
use App\Services\Inventory\InventoryData as Data;
use App\Services\Inventory\InventoryMovementService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

/** Hybrid use cases share the existing commercial documents, custody and ledger. */
final class ConsignmentService
{
    public function __construct(private ConsignmentAccess $access) {}

    public function preview(User $actor, int $season, array $input): array
    {
        $v = Validator::make($input, ['action' => 'required|in:payment,refund,return', 'amount' => 'nullable|string', 'items' => 'sometimes|array'])->validate();
        $s = $this->season($season);
        $a = $this->account($s->account_id);
        $this->access->authorize($actor, $v['action'] === 'refund' ? 'refund.execute' : $v['action'], $a);
        $sum = $this->summary($season);
        $amount = $v['action'] === 'return' ? $this->returnProposal($s, $v)[1] : Fixed::parse($v['amount'] ?? null);
        Data::assert($amount > 0, 'Captura un importe o cantidad mayor que cero.');

        return ['before_cents' => $sum['balance_cents'], 'amount_cents' => $amount, 'after_cents' => $sum['balance_cents'] + ($v['action'] === 'refund' ? $amount : -$amount), 'provisional' => $sum['provisional'], 'requires_review' => true];
    }

    public function scan(User $actor, int $season, array $input): array
    {
        $v = Validator::make($input, ['scan_code' => 'required|string|max:255', 'scan_format' => 'sometimes|in:exact,ean_13,upc_a,upc_e'])->validate();
        $s = $this->season($season);
        $a = $this->account($s->account_id);
        $this->access->authorize($actor, 'return', $a);
        $lookup = app(\App\Services\Inventory\ProductIdentifierLookup::class)->resolve($v['scan_code'], $v['scan_format'] ?? 'exact');
        if ($lookup['status'] !== 'recognized') {
            return ['status' => 'unknown', 'message' => 'No hay una identificación única en esta consignación. Elige una entrega del listado.'];
        }
        $identity = $lookup['identity'];
        $lines = array_values(array_filter($this->goods($season), fn ($l) => (int) $l['product_id'] === (int) $identity['product_id'] && (! $identity['presentation_id'] || (int) $l['presentation_id'] === (int) $identity['presentation_id']) && $l['returnable_milli'] > 0));
        if (! $lines) {
            return ['status' => 'unknown', 'message' => 'Este código no corresponde a mercancía disponible para devolver en esta cuenta.'];
        }

        return ['status' => 'recognized', 'identity' => $identity, 'lines' => $lines, 'product' => ['name' => $lines[0]['product_name'], 'sku' => (string) ($lines[0]['sku'] ?? ''), 'active' => (bool) DB::table('products')->where('id', $identity['product_id'])->value('active'), 'presentation' => $lines[0]['presentation_label'], 'review_reason' => 'Selecciona la entrega y cantidad cerrada. No se registra una devolución al escanear.', 'cart_eligible' => false]];
    }

    public function document(User $actor, int $season, \Illuminate\Http\UploadedFile $file, string $request): array
    {
        Validator::make(['request_id' => $request, 'file' => $file], ['request_id' => 'required|uuid', 'file' => 'required|file|max:10240|mimetypes:application/pdf,image/jpeg,image/png,image/webp'])->validate();
        $s = $this->season($season);
        $a = $this->account($s->account_id);
        $this->access->authorize($actor, 'deliver', $a);
        abort_unless(app(\App\Services\Cashier\PosAccess::class)->at($actor, 'inventory.capture.regulated', (int) $a->pos_location_id), 403);

        return app(IdempotencyService::class)->run($actor->id, $request, 'hybrid:document:'.$season, ['sha256' => hash_file('sha256', $file->getRealPath())], function () use ($actor, $s, $a, $file, $request) {
            DB::table('commercial_accounts')->where('id', $a->id)->lockForUpdate()->first();
            $locked = $this->season($s->id, true);
            Data::assert($locked->operating_status === 'open', 'La cuenta no está abierta.');
            $op = $this->operation($actor, $s, 'document', ['request_id' => $request, 'date' => app(OperationService::class)->today()], 0, [], false);
            $row = Data::get('commercial_operations', $op);
            $capture = Data::get('inventory_capture_drafts', $row->capture_id);
            app(\App\Services\IntelligentInventory\CaptureMedia::class)->upload($file, $capture->version, fn () => Data::get('inventory_capture_drafts', $capture->id, true), fn () => ['document_id' => $op]);
            Data::update('commercial_operations', $op, ['status' => 'confirmed', 'confirmed_by' => $actor->id, 'confirmed_at' => now()]);
            Data::update('inventory_capture_drafts', $capture->id, ['status' => 'confirmed']);

            return ['document_id' => $op];
        });
    }

    public function draftIntent(User $actor, string $uuid, array $input): array
    {
        $v = Validator::make($input, ['request_id' => 'required|uuid', 'season_id' => 'nullable|integer', 'revision' => 'required|integer'])->validate();
        app(\App\Services\Cashier\PosDraftService::class)->show($actor, $uuid);

        return app(IdempotencyService::class)->run($actor->id, $v['request_id'], 'hybrid:draft:'.$uuid, $v, function () use ($actor, $uuid, $v) {
            $d = DB::table('pos_drafts')->where('uuid', $uuid)->lockForUpdate()->first();
            if (! empty($d->is_account)) {
                app(\App\Services\Cashier\PosAccountAccess::class)->authorize($actor, $d, 'edit');
            }
            Data::assert(empty($d->ready_at), 'Vuelve la cuenta a selección antes de cambiar la consignación.');
            Data::assert($d->status === 'open' && (int) $d->revision === (int) $v['revision'], 'El carrito cambió.');
            if (! empty($v['season_id'])) {
                $s = $this->season($v['season_id']);
                $a = $this->account($s->account_id);
                $this->access->authorize($actor, 'deliver', $a);
                Data::assert((int) $d->customer_id === (int) $a->client_id && (int) $d->location_id === (int) $a->pos_location_id && $s->operating_status === 'open', 'Selecciona el cliente y sucursal de esta cuenta abierta.');
            }
            Data::assert(empty($v['season_id']) || (int) ($d->shipping_cents ?? 0) === 0, 'Retira el costo de envío de la venta antes de vincular una entrega de consignación.');
            Data::update('pos_drafts', $d->id, ['consignment_season_id' => $v['season_id'] ?? null, 'revision' => $d->revision + 1]);

            return ['consignment_season_id' => $v['season_id'] ?? null, 'revision' => $d->revision + 1];
        });
    }

    private function account(int $id): object
    {
        $a = DB::table('commercial_accounts')->where('id', $id)->where('consignment_model', 'hybrid')->first();
        abort_unless($a, 404);

        return $a;
    }

    public function create(User $actor, array $input): array
    {
        $v = Validator::make($input, ['request_id' => 'required|uuid', 'client_id' => 'required|integer|exists:clients,id', 'location_id' => 'required|integer|exists:inventory_locations,id', 'kind' => 'required|in:stand,person', 'year' => 'required|integer|between:1900,2100', 'name' => 'required|string|max:120', 'account_id' => 'nullable|integer', 'separate_account' => 'sometimes|boolean', 'account_name' => 'nullable|string|max:120'])->validate();
        if (! str_contains($v['name'], (string) $v['year'])) {
            $v['name'] = \Illuminate\Support\Str::limit($v['name'], 108, '').' · '.$v['year'];
        }
        $hint = (object) ['id' => $v['account_id'] ?? 0, 'pos_location_id' => $v['location_id']];
        $this->access->authorize($actor, 'create', $hint);

        return app(IdempotencyService::class)->run($actor->id, $v['request_id'], 'consignment:create', $v, function () use ($actor, $v) {
            $client = DB::table('clients')->where('id', $v['client_id'])->where('active', true)->lockForUpdate()->first();
            Data::assert($client !== null, 'Selecciona un cliente activo.');
            $location = DB::table('inventory_locations')->where('id', $v['location_id'])->where('active', true)->whereIn('type', ['warehouse', 'stand'])->first();
            Data::assert($location !== null, 'Selecciona una sucursal activa.');
            $a = DB::table('commercial_accounts')->where('client_id', $client->id)->where('consignment_model', 'hybrid')->where('pos_location_id', $location->id)->when(! empty($v['account_id']), fn ($q) => $q->where('id', $v['account_id']))->lockForUpdate()->first();
            if ($v['separate_account'] ?? false) {
                Data::assert(empty($v['account_id']) && mb_strlen(trim($v['account_name'] ?? '')) >= 3, 'Identifica el nuevo puesto o cuenta independiente.');
                Data::assert(! DB::table('commercial_accounts')->where('client_id', $client->id)->where('consignment_model', 'hybrid')->where('pos_location_id', $location->id)->where('name', $v['account_name'])->exists(), 'Ese nombre ya tiene una cuenta de consignación. Selecciónala.');
                $a = null;
            }
            if (! $a) {
                Data::assert(empty($v['account_id']), 'La cuenta seleccionada no es una cuenta híbrida compatible.');
                $id = Data::insert('commercial_accounts', ['name' => ! empty($v['account_name']) ? $v['account_name'] : $client->name, 'type' => $v['kind'] === 'stand' ? 'stand' : 'distributor', 'mode' => 'consignment', 'principal_id' => $actor->id, 'client_id' => $client->id, 'consignment_model' => 'hybrid', 'pos_location_id' => $location->id, 'authorization' => 'approved', 'created_by' => $actor->id]);
                $custody = Data::insert('inventory_locations', ['name' => 'Consignación '.$client->name, 'code' => 'COMMERCIAL-'.$id, 'type' => 'commercial']);
                Data::update('commercial_accounts', $id, ['location_id' => $custody]);
                $a = $this->account($id);
            }
            // Existing calendar accounts are reused, never auto-converted from legacy data.
            $old = DB::table('commercial_seasons')->where('account_id', $a->id)->where('year', $v['year'])->first();
            Data::assert(! $old, 'Esta cuenta ya tiene temporada para el año. Selecciónala en el listado.');
            $season = Data::insert('commercial_seasons', ['account_id' => $a->id, 'principal_id' => $actor->id, 'principal_name' => $actor->name, 'name' => $v['name'], 'year' => $v['year'], 'from_date' => $v['year'].'-01-01', 'to_date' => $v['year'].'-12-31', 'consignment_kind' => $v['kind'], 'operating_status' => 'open', 'created_by' => $actor->id]);
            app(AuditService::class)->record($actor->id, 'hybrid_consignment_created', 'commercial_account', $a->id, ['season_id' => $season, 'kind' => $v['kind']]);

            return $this->show($actor, $season);
        });
    }

    private function season(int $id, bool $lock = false): object
    {
        $q = DB::table('commercial_seasons')->where('id', $id)->whereNotNull('consignment_kind');
        $s = ($lock ? $q->lockForUpdate() : $q)->first();
        abort_unless($s, 404);

        return $s;
    }

    public function listing(User $actor, array $filters = [], bool $all = false): array
    {
        Validator::make($filters, ['q' => 'nullable|string|max:255', 'client_id' => 'nullable|integer', 'kind' => 'nullable|in:stand,person', 'year' => 'nullable|integer', 'state' => 'nullable|in:open,reconciling,pending_settlement,settled,cancelled', 'balance' => 'nullable|in:due,credit,zero', 'pending_prices' => 'nullable|boolean', 'from' => 'nullable|date_format:Y-m-d', 'to' => 'nullable|date_format:Y-m-d', 'page' => 'nullable|integer|min:1'])->validate();
        $q = DB::table('commercial_seasons as s')->join('commercial_accounts as a', 'a.id', '=', 's.account_id')->where('a.consignment_model', 'hybrid')->whereNotNull('s.consignment_kind')->orderByDesc('s.id');
        foreach (['client_id' => 'a.client_id', 'kind' => 's.consignment_kind', 'year' => 's.year', 'state' => 's.operating_status'] as $key => $column) {
            if (! empty($filters[$key])) {
                $q->where($column, $filters[$key]);
            }
        }
        if (! empty($filters['q'])) {
            $term = '%'.$filters['q'].'%';
            $q->where(fn ($query) => $query->where('a.name', 'like', $term)->orWhereIn('a.client_id', DB::table('clients')->where('name', 'like', $term)->select('id')));
        }
        $rows = [];
        foreach ($q->get(['s.id', 'a.id as account']) as $row) {
            $a = $this->account($row->account);
            if (! $this->access->readable($actor, $a)) {
                continue;
            }
            $view = $this->summary($row->id);
            if (($filters['balance'] ?? null) === 'due' && $view['balance_cents'] <= 0) {
                continue;
            }
            if (($filters['balance'] ?? null) === 'credit' && $view['balance_cents'] >= 0) {
                continue;
            }
            if (($filters['balance'] ?? null) === 'zero' && $view['balance_cents'] !== 0) {
                continue;
            }
            if (! empty($filters['pending_prices']) && ! $view['pending_prices']) {
                continue;
            }
            if (! empty($filters['from']) && ($view['last_movement_at'] ?? '') < $filters['from']) {
                continue;
            }
            if (! empty($filters['to']) && substr($view['last_movement_at'] ?? '', 0, 10) > $filters['to']) {
                continue;
            }
            $rows[] = $view + ['client_name' => $a->name, 'client_id' => $a->client_id, 'account_id' => $a->id];
        }
        $totals = ['active' => 0, 'delivered_cents' => 0, 'returned_cents' => 0, 'paid_cents' => 0, 'refunded_cents' => 0, 'due_cents' => 0, 'credit_cents' => 0, 'pending_prices' => 0, 'pending_settlement' => 0, 'pending_payments_cents' => 0];
        foreach ($rows as $row) {
            $totals['pending_payments_cents'] += $row['pending_payments_cents'];
            $totals['active'] += (int) ! in_array($row['state'], ['settled', 'cancelled']);
            foreach (['delivered_cents', 'returned_cents', 'paid_cents', 'refunded_cents'] as $key) {
                $totals[$key] += $row[$key];
            }
            $totals['due_cents'] += max(0, $row['balance_cents']);
            $totals['credit_cents'] += max(0, -$row['balance_cents']);
            $totals['pending_prices'] += (int) ($row['pending_prices'] > 0);
            $totals['pending_settlement'] += (int) ($row['state'] === 'pending_settlement');
        }
        $page = max(1, (int) ($filters['page'] ?? 1));

        return ['data' => $all ? $rows : array_slice($rows, ($page - 1) * 20, 20), 'total' => count($rows), 'page' => $page, 'last_page' => max(1, (int) ceil(count($rows) / 20)), 'totals' => $totals];
    }

    /** Compatibility projection for existing account/portal readers; no second calculation policy. */
    public function accountProjection(int $account, array $filters = []): array
    {
        $a = $this->account($account);
        Data::assert(empty($filters['from']) && empty($filters['to']) && empty($filters['season']) && empty($filters['type']) && empty($filters['status']), 'Filtra este modelo por cuenta/temporada desde Consignaciones.');
        $seasons = DB::table('commercial_seasons')->where('account_id', $account)->whereNotNull('consignment_kind')->pluck('id');
        $sums = $seasons->map(fn ($id) => $this->summary($id));
        $all = DB::table('commercial_ledger as l')->join('commercial_operations as o', 'o.id', '=', 'l.operation_id')->where('l.account_id', $account)->orderBy('l.id')->get(['l.*', 'o.type as operation_type', 'o.status as operation_status']);
        $balance = 0;
        $timeline = [];
        foreach ($all as $row) {
            $balance += (int) $row->amount_cents;
            $timeline[] = (array) $row + ['folio' => 'COM-'.str_pad((string) $row->operation_id, 8, '0', STR_PAD_LEFT), 'balance_cents' => $balance];
        }
        $page = max(1, (int) ($filters['page'] ?? 1));
        $custody = $seasons->flatMap(fn ($id) => $this->goods($id))->all();

        return ['model' => 'hybrid', 'account' => (array) $a, 'currency' => 'MXN', 'from' => '1900-01-01', 'to' => app(OperationService::class)->today(), 'opening_cents' => 0, 'balance_cents' => $balance, 'due_cents' => max(0, $balance), 'credit_cents' => max(0, -$balance), 'paid_cents' => (int) $sums->sum('paid_cents'), 'applied_cents' => (int) $sums->sum('paid_cents'), 'unapplied_cents' => 0, 'season_paid_cents' => (int) $sums->sum('paid_cents'), 'received_cents' => (int) $sums->sum('delivered_cents'), 'returned_cents' => (int) $sums->sum('returned_cents'), 'refunded_cents' => (int) $sums->sum('refunded_cents'), 'sold_cents' => (int) DB::table('commercial_lines as l')->join('commercial_operations as o', 'o.id', '=', 'l.operation_id')->where('o.account_id', $account)->where('o.hybrid_action', 'final_cut')->where('o.type', 'sale')->sum('l.amount_cents'), 'custody_cents' => (int) collect($custody)->sum(fn ($l) => $l['unit_price_cents'] === null ? 0 : Fixed::line($l['remaining_milli'], $l['unit_price_cents'])), 'pending_payments_cents' => 0, 'pending_returns' => 0, 'open_incidents' => 0, 'amounts_are_partial' => $sums->sum('pending_prices') > 0, 'pending_valuation_count' => (int) $sums->sum('pending_prices'), 'custody' => $custody, 'reconciliation' => ['physical_matches' => false, 'physical_differences' => [], 'financial_matches' => $balance === (int) $sums->sum('balance_cents'), 'financial_expected_cents' => (int) $sums->sum('balance_cents'), 'note' => 'La mercancía se concilia por temporada en Consignaciones.'], 'timeline' => ['data' => array_slice($timeline, ($page - 1) * 50, 50), 'current_page' => $page, 'last_page' => max(1, (int) ceil(count($timeline) / 50)), 'total' => count($timeline)]];
    }

    public function report(User $actor, array $filters): array
    {
        $rows = $this->listing($actor, $filters, true)['data'];
        $allowed = array_values(array_filter($rows, function ($r) use ($actor) {
            $a = $this->account($r['account_id']);

            return $this->access->allows($actor, 'reports', $a) && app(\App\Services\Cashier\PosAccess::class)->at($actor, 'finance.export', (int) $a->pos_location_id);
        }));
        abort_unless($allowed, 403, 'Falta consultar reportes y exportar en las cuentas seleccionadas.');

        return $allowed;
    }

    public function summary(int $season): array
    {
        $s = $this->season($season);
        $ops = DB::table('commercial_operations')->where('season_id', $season)->whereNotNull('hybrid_action')->orderBy('id')->get();
        $totals = ['delivered_cents' => 0, 'returned_cents' => 0, 'paid_cents' => 0, 'refunded_cents' => 0];
        foreach ($ops->whereNotNull('confirmed_at') as $op) {
            foreach (Data::json($op->receipt)['deltas'] ?? [] as $key => $amount) {
                $totals[$key] += (int) $amount;
            }
        }
        $pending = DB::table('commercial_lines as l')->join('commercial_operations as o', 'o.id', '=', 'l.operation_id')->where('o.season_id', $season)->where('o.hybrid_action', 'delivery')->whereNotNull('o.confirmed_at')->whereNull('l.unit_price_cents')->whereNotIn('o.id', DB::table('commercial_operations')->where('season_id', $season)->whereNotNull('reverses_id')->whereNotNull('confirmed_at')->select('reverses_id'))->count();
        $ledger = (int) DB::table('commercial_ledger as l')->join('commercial_operations as o', 'o.id', '=', 'l.operation_id')->where('o.season_id', $season)->sum('l.amount_cents');
        $balance = $totals['delivered_cents'] - $totals['returned_cents'] - $totals['paid_cents'] + $totals['refunded_cents'];

        return $totals + ['id' => $s->id, 'name' => $s->name, 'kind' => $s->consignment_kind, 'year' => $s->year, 'state' => $s->operating_status, 'balance_cents' => $balance, 'ledger_balance_cents' => $ledger, 'financial_matches' => $balance === $ledger, 'pending_prices' => $pending, 'provisional' => $pending > 0, 'pending_payments_cents' => (int) $ops->where('hybrid_action', 'payment')->where('status', 'pending')->sum('amount_cents'), 'last_movement_at' => $ops->max('updated_at'), 'pending_movements' => $ops->whereNull('confirmed_at')->whereIn('status', ['pending', 'approved'])->count(), 'message' => $balance < 0 ? 'Debes devolver $'.Fixed::money(-$balance).' al cliente.' : ($balance > 0 ? 'El cliente debe entregar $'.Fixed::money($balance).'.' : 'Cuenta financieramente equilibrada.')];
    }

    public function goods(int $season): array
    {
        $ops = DB::table('commercial_operations')->where('season_id', $season)->whereNotNull('hybrid_action')->get()->keyBy('id');
        $lines = DB::table('commercial_lines')->whereIn('operation_id', $ops->keys())->orderBy('id')->get();
        $byDelivery = $lines->groupBy('delivery_line_id');
        $skus = DB::table('products')->whereIn('id', $lines->pluck('product_id'))->pluck('sku', 'id');
        $reversedOperations = $ops->whereNotNull('reverses_id')->whereNotNull('confirmed_at')->pluck('reverses_id')->flip();
        $reversalReturns = [];
        foreach ($ops->where('hybrid_action', 'reversal')->whereNotNull('confirmed_at') as $rev) {
            foreach (Data::json($rev->receipt)['goods_delta'] ?? [] as $key => $delta) {
                $reversalReturns[$key] = ($reversalReturns[$key] ?? 0) + (int) ($delta['returned_milli'] ?? 0);
            }
        }
        $result = [];
        $reports = [];
        foreach ($ops->whereIn('hybrid_action', ['partial_cut', 'final_cut'])->whereNotNull('confirmed_at')->sortBy('id') as $cut) {
            foreach (Data::json($cut->receipt)['reconciliation'] ?? [] as $r) {
                $reports[$r['line_id']] = ['reported_sold_milli' => Fixed::parse($r['sold'], 3), 'reported_kept_milli' => Fixed::parse($r['kept'], 3), 'reported_at' => $cut->updated_at];
            }
        }
        foreach ($lines as $l) {
            $op = $ops[$l->operation_id];
            if ($op->hybrid_action !== 'delivery' || ! $op->confirmed_at) {
                continue;
            }
            $returns = 0;
            $sold = 0;
            $reserved = 0;
            foreach ($byDelivery[$l->id] ?? [] as $other) {
                $o = $ops[$other->operation_id];
                if ($o->hybrid_action === 'return' && $o->confirmed_at) {
                    $returns += $other->commercial_quantity_milli;
                }
                if ($o->hybrid_action === 'return' && $o->status === 'pending') {
                    $reserved += $other->commercial_quantity_milli;
                }
                if ($o->hybrid_action === 'final_cut' && $o->confirmed_at && $o->type === 'sale') {
                    $sold += $other->commercial_quantity_milli;
                }
            }
            $returns += $reversalReturns[$l->id] ?? 0;
            $reversed = isset($reversedOperations[$op->id]);
            $result[] = (array) $l + ($reports[$l->id] ?? ['reported_sold_milli' => null, 'reported_kept_milli' => null, 'reported_at' => null]) + ['delivery_date' => $op->business_date, 'sku' => $skus[$l->product_id] ?? null, 'delivered_milli' => $reversed ? 0 : (int) $l->commercial_quantity_milli, 'returned_milli' => $returns, 'sold_milli' => $sold, 'remaining_milli' => ($reversed ? 0 : (int) $l->commercial_quantity_milli) - $returns - $sold, 'returnable_milli' => max(0, ($reversed ? 0 : (int) $l->commercial_quantity_milli) - $returns - $sold - $reserved)];
        }

        return $result;
    }

    public function show(User $actor, int $season): array
    {
        $s = $this->season($season);
        $a = $this->account($s->account_id);
        abort_unless($this->access->readable($actor, $a), 404);
        $can = [];
        foreach (ConsignmentAccess::ACTIONS as $action) {
            $can[$action] = $this->access->allows($actor, $action, $a);
        }
        $operationRows = DB::table('commercial_operations')->where('season_id', $season)->whereNotNull('hybrid_action')->orderByDesc('id')->get();
        $operationLines = DB::table('commercial_lines')->whereIn('operation_id', $operationRows->pluck('id'))->get()->groupBy('operation_id');
        $operations = $operationRows->map(function ($o) use ($operationLines) {
            $receipt = Data::json($o->receipt);

            return ['id' => $o->id, 'type' => $o->hybrid_action, 'status' => $o->status, 'amount_cents' => (int) $o->amount_cents, 'date' => $o->business_date, 'actor_id' => $o->created_by, 'reviewer_id' => $o->confirmed_by, 'receipt' => $receipt, 'notes' => $o->notes, 'method' => $o->method, 'reference' => $o->reference, 'lines' => ($operationLines[$o->id] ?? collect())->all()];
        })->all();
        $data = ['account' => ['id' => $a->id, 'client_id' => $a->client_id, 'name' => $a->name, 'location_id' => $a->pos_location_id], 'summary' => $this->summary($season), 'goods' => $this->goods($season), 'movements' => $operations, 'permissions' => $can];
        if ($can['audit']) {
            $data['audit'] = DB::table('inventory_audits')->where('entity_type', 'commercial_account')->where('entity_id', $a->id)->where('action', 'like', 'hybrid_%')->latest('id')->limit(100)->get()->all();
        }

        return $data;
    }

    public function command(User $actor, int $season, string $action, array $input): array
    {
        Data::assert(in_array($action, ['delivery', 'payment', 'return', 'approve', 'reject', 'refund', 'refund_execute', 'price', 'partial_cut', 'final_cut', 'reopen', 'reverse'], true), 'Acción inválida.');
        $v = Validator::make($input, ['request_id' => 'required|uuid', 'date' => 'required|date_format:Y-m-d', 'reason' => 'nullable|string|max:2000', 'items' => 'sometimes|array|max:100', 'document_id' => 'nullable|integer', 'operation_id' => 'nullable|integer', 'amount' => 'nullable|string', 'method' => 'nullable|in:cash,transfer,card,other', 'reference' => 'nullable|string|max:255', 'cash_received_cents' => 'nullable|integer|min:0', 'overpay_confirmed' => 'sometimes|boolean', 'closed_goods' => 'sometimes|boolean', 'document_reviewed' => 'sometimes|boolean', 'physical_stock_confirmed' => 'sometimes|boolean', 'draft_uuid' => 'nullable|uuid', 'revision' => 'nullable|integer'])->validate();
        // Keep nested fields for action-specific validation; no unvalidated mass assignment.
        $s = $this->season($season);
        $a = $this->account($s->account_id);
        $permission = match ($action) {
            'delivery' => 'deliver','refund' => 'refund.execute','refund_execute' => 'refund.execute','partial_cut' => 'cut.partial','final_cut' => 'cut.final','reverse' => 'reverse',default => $action
        };
        if (! in_array($action, ['approve', 'reject'], true)) {
            $this->access->authorize($actor, $permission, $a);
        }

        return app(IdempotencyService::class)->run($actor->id, $v['request_id'], 'hybrid:'.$season.':'.$action, $input, function () use ($actor, $season, $action, $v, $a, $permission) {
            DB::table('commercial_accounts')->where('id', $a->id)->lockForUpdate()->first();
            $a = $this->account($a->id);
            if (! in_array($action, ['approve', 'reject'], true)) {
                $this->access->authorize($actor, $permission, $a);
            }
            $s = $this->season($season, true);
            Data::assert($v['date'] >= $s->from_date && $v['date'] <= $s->to_date && $v['date'] <= app(OperationService::class)->today(), 'La fecha no corresponde a la temporada o es futura.');
            Data::assert($action === 'reopen' || ! in_array($s->operating_status, ['settled', 'cancelled'], true), 'La consignación está cerrada.');
            Data::assert($a->active && $a->authorization === 'approved', 'Cuenta inactiva o bloqueada.');
            if (in_array($action, ['approve', 'reject'], true)) {
                return $this->approve($actor, $s, $a, $v, $action === 'reject');
            }
            if ($action === 'refund_execute') {
                return $this->executeRefund($actor, $s, $a, $v);
            }
            if ($action === 'price') {
                return $this->price($actor, $s, $a, $v);
            }
            if ($action === 'reopen') {
                Data::assert(mb_strlen(trim($v['reason'] ?? '')) >= 5, 'Explica la reapertura.');
                Data::assert(in_array($s->operating_status, ['settled', 'pending_settlement', 'reconciling'], true), 'La cuenta ya está abierta.');
                Data::assert($s->closed_by !== $actor->id, 'La reapertura requiere otra identidad autorizada.');
                Data::update('commercial_seasons', $s->id, ['operating_status' => 'open', 'closed_at' => null, 'closed_by' => null]);
                $op = $this->operation($actor, $s, 'reopen', $v, 0, [], true);

                return $this->result($actor, $s->id, $op);
            }
            if ($action === 'reverse') {
                return $this->reverse($actor, $s, $a, $v);
            }
            if (in_array($action, ['partial_cut', 'final_cut'], true)) {
                return $this->cut($actor, $s, $a, $v, $action === 'final_cut');
            }
            if ($action === 'delivery') {
                return $this->deliver($actor, $s, $a, $v);
            }
            if ($action === 'return') {
                return $this->requestReturn($actor, $s, $a, $v);
            }
            $amount = Fixed::parse($v['amount'] ?? null);
            Data::assert($amount > 0, 'El importe debe ser positivo.');
            $sum = $this->summary($s->id);
            if ($action === 'payment') {
                $pending = $this->pendingMoney($s->id, 'payment');
                if ($s->consignment_kind === 'person') {
                    Data::assert($amount <= $sum['balance_cents'] - $pending, 'Una persona no admite sobrepago ordinario.');
                } elseif ($amount > $sum['balance_cents'] - $pending) {
                    $this->access->authorize($actor, 'overpay', $a);
                    Data::assert($v['overpay_confirmed'] ?? false, 'Confirma el saldo a favor del puesto.');
                }
                Data::assert(! empty($v['method']), 'Selecciona el método.');
                Data::assert(($v['method'] === 'cash') || ! empty($v['reference']), 'Identifica la referencia del pago.');
                $cash = $v['method'] === 'cash' ? ($v['cash_received_cents'] ?? $amount) : 0;
                Data::assert($cash >= $amount || $v['method'] !== 'cash', 'Efectivo insuficiente.');
                $op = $this->operation($actor, $s, 'payment', $v, $amount, ['paid_cents' => $amount], false, ['cash_received_cents' => $cash, 'applied_cents' => $amount, 'change_cents' => $v['method'] === 'cash' ? $cash - $amount : 0]);
                $this->cash($actor, $a, $op, $v['method'] === 'cash' ? $amount : 0, $v['method'] === 'transfer' ? $amount : 0, $v['method'], $amount);
            } else {
                $this->access->authorize($actor, 'refund.execute', $a);
                Data::assert($amount <= max(0, -$sum['balance_cents']) - $this->pendingMoney($s->id, 'refund'), 'El reembolso excede el saldo a favor disponible.');
                Data::assert(mb_strlen(trim($v['reason'] ?? '')) >= 5, 'Explica el reembolso.');
                $op = $this->operation($actor, $s, 'refund', $v, $amount, ['refunded_cents' => $amount], false);
            }

            return $this->result($actor, $s->id, $op);
        });
    }

    private function operation(User $actor, object $s, string $action, array $v, int $amount, array $deltas, bool $confirmed, array $extra = []): int
    {
        $capture = Data::insert('inventory_capture_drafts', ['context' => 'commercial', 'commercial_account_id' => $s->account_id, 'request_id' => (string) \Illuminate\Support\Str::uuid(), 'user_id' => $actor->id, 'conversation' => [], 'status' => $confirmed ? 'confirmed' : 'pending_confirmation']);
        $id = Data::insert('commercial_operations', ['account_id' => $s->account_id, 'capture_id' => $capture, 'season_id' => $s->id, 'mode' => 'consignment', 'type' => $action === 'delivery' ? 'delivery' : ($action === 'return' ? 'return' : $action), 'hybrid_action' => $action, 'business_date' => $v['date'], 'status' => $confirmed ? 'confirmed' : 'pending', 'amount_cents' => $amount, 'method' => $v['method'] ?? null, 'reference' => $v['reference'] ?? null, 'notes' => $v['reason'] ?? null, 'created_by' => $actor->id, 'confirmed_by' => $confirmed ? $actor->id : null, 'confirmed_at' => $confirmed ? now() : null]);
        $receipt = ['folio' => 'COM-'.str_pad((string) $id, 8, '0', STR_PAD_LEFT), 'operation_id' => $id, 'season_id' => $s->id, 'type' => $action, 'currency' => 'MXN', 'amount_cents' => $amount, 'deltas' => $deltas, 'method' => $v['method'] ?? null, 'reference' => $v['reference'] ?? null, 'registered_by' => $actor->id, 'registered_at' => now()->toIso8601String(), 'status' => $confirmed ? 'confirmed' : 'pending'] + $extra;
        Data::update('commercial_operations', $id, ['receipt' => $receipt]);
        Data::update('inventory_capture_drafts', $capture, ['receipt' => $receipt]);
        if ($confirmed && $action !== 'price') {
            $this->post($id, $actor);
        }
        app(AuditService::class)->record($actor->id, 'hybrid_'.$action, 'commercial_account', $s->account_id, ['season_id' => $s->id, 'operation_id' => $id, 'amount_cents' => $amount]);

        return $id;
    }

    private function post(int $id, User $actor): void
    {
        $op = Data::get('commercial_operations', $id);
        $d = Data::json($op->receipt)['deltas'] ?? [];
        $amount = ($d['delivered_cents'] ?? 0) - ($d['returned_cents'] ?? 0) - ($d['paid_cents'] ?? 0) + ($d['refunded_cents'] ?? 0);
        app(OperationService::class)->entry($op, 'hybrid', $amount, $actor);
    }

    private function result(User $actor, int $season, int $op): array
    {
        $o = Data::get('commercial_operations', $op);

        return ['operation_id' => $op, 'receipt' => Data::json($o->receipt), 'status' => $o->status, 'account' => $this->show($actor, $season)];
    }

    private function pendingMoney(int $season, string $action): int
    {
        return (int) DB::table('commercial_operations')->where('season_id', $season)->where('hybrid_action', $action)->whereIn('status', ['pending', 'approved'])->sum('amount_cents');
    }

    private function cash(User $actor, object $a, int $op, int $cash, int $bank, string $method, int $amount): void
    {
        // PosShiftService records authoritative net cash once, keyed to this commercial document.
        app(\App\Services\Cashier\PosShiftService::class)->attach($actor, (int) $a->pos_location_id, 'consignment', $op, ['amount_cents' => $cash + $bank, 'transfer_received_cents' => $bank, 'card_cents' => $method === 'card' ? $amount : 0, 'other_cents' => $method === 'other' ? $amount : 0]);
        app(AuditService::class)->record($actor->id, 'hybrid_cash', 'commercial_account', $a->id, ['operation_id' => $op, 'cash_cents' => $cash, 'transfer_cents' => $bank, 'method' => $method, 'amount_cents' => $amount]);
    }

    private function deliver(User $actor, object $s, object $a, array $v): array
    {
        Data::assert($s->operating_status === 'open', 'Reabre la cuenta antes de resurtir.');
        $existing = DB::table('commercial_operations')->where('season_id', $s->id)->where('hybrid_action', 'delivery')->exists();
        if ($existing) {
            $this->access->authorize($actor, 'restock', $a);
        }
        $items = $v['items'] ?? [];
        $draft = null;
        if (! empty($v['draft_uuid'])) {
            app(\App\Services\Cashier\PosDraftService::class)->show($actor, $v['draft_uuid']);
            $draft = DB::table('pos_drafts')->where('uuid', $v['draft_uuid'])->lockForUpdate()->first();
            if ($draft && ! empty($draft->is_account)) {
                app(\App\Services\Cashier\PosAccountAccess::class)->authorize($actor, $draft, 'checkout');
            }
            Data::assert(empty($draft->ready_at), 'Vuelve la cuenta a selección antes de entregar.');
            Data::assert((int) ($draft->shipping_cents ?? 0) === 0, 'El envío de una venta ordinaria debe cobrarse antes de preparar esta entrega de consignación.');
            Data::assert($draft && (int) $draft->consignment_season_id === (int) $s->id && $draft->status === 'open' && $draft->revision === ($v['revision'] ?? null), 'El carrito cambió; recarga antes de entregar.');
            Data::assert((int) $draft->customer_id === (int) $a->client_id && (int) $draft->location_id === (int) $a->pos_location_id, 'El cliente o sucursal del carrito no coincide.');
            Data::assert(! Data::json($draft->discounts), 'Retira descuentos del carrito; una entrega no es una venta definitiva.');
            $items = DB::table('pos_draft_items')->where('draft_id', $draft->id)->orderBy('position')->get()->map(fn ($l) => ['product_id' => $l->product_id, 'presentation_id' => $l->presentation_id, 'price_tier' => $l->price_tier, 'quantity' => Fixed::quantity(Fixed::parse((string) $l->quantity, 3)), 'unit_price' => $l->unit_price === null ? null : Fixed::money(Fixed::parse((string) $l->unit_price))])->all();
        }
        $items = Validator::make(['items' => $items], ['items' => 'required|array|min:1|max:100', 'items.*.product_id' => 'required|integer|exists:products,id', 'items.*.presentation_id' => 'nullable|integer', 'items.*.price_tier' => 'sometimes|in:unit,package,wholesale_package,distributor', 'items.*.quantity' => 'required|string', 'items.*.unit_price' => 'nullable|string'])->validate()['items'];
        Product::whereIn('id', array_column($items, 'product_id'))->orderBy('id')->lockForUpdate()->get();
        $client = DB::table('clients')->where('id', $a->client_id)->where('active', true)->first();
        Data::assert($client !== null, 'El cliente está inactivo.');
        $prepared = [];
        $total = 0;
        foreach ($items as $item) {
            $p = Product::findOrFail($item['product_id']);
            Data::assert($p->active && $p->is_sellable && $p->tracks_inventory && ! $p->tracks_individual_assets, 'Selecciona mercancía activa controlada por cantidad.');
            if ($p->requires_document_review) {
                abort_unless(app(\App\Services\Cashier\PosAccess::class)->at($actor, 'inventory.capture.regulated', (int) $a->pos_location_id), 403);
                Data::assert(($v['document_reviewed'] ?? false) && ! empty($v['reference']), 'Identifica el documento y confirma la revisión de mercancía regulada.');
                $proof = DB::table('commercial_operations')->where('id', $v['document_id'] ?? 0)->where('season_id', $s->id)->where('hybrid_action', 'document')->where('status', 'confirmed')->first();
                Data::assert($proof && DB::table('inventory_capture_evidence')->where('draft_id', $proof->capture_id)->where(fn ($q) => $q->where('mime', 'application/pdf')->orWhere('mime', 'like', 'image/%'))->exists(), 'Adjunta el documento de distribución antes de entregar mercancía regulada.');
            }
            $offer = app(\App\Services\Cashier\PosPriceService::class)->offer($p, $item['presentation_id'] ?? null, $item['price_tier'] ?? 'unit', $client->client_type_id);
            Data::assert($offer['units'] % max(1, (int) $p->inventory_pack_size) === 0, 'Esta presentación abre un empaque; usa una presentación cerrada o regulariza primero las piezas.');
            $qty = Fixed::parse($item['quantity'], 3);
            Data::assert($qty > 0 && $qty <= 1000000000, 'Cantidad inválida o fuera del rango técnico.');
            $units = intdiv(Fixed::parse((string) $offer['units'], 3), max(1, (int) $p->inventory_pack_size));
            Data::assert($units > 0 && $units <= 1000000000, 'Equivalencia fuera de rango.');
            Data::assert(($qty * $units) % 1000 === 0, 'La equivalencia requiere más de tres decimales.');
            $physical = intdiv($qty * $units, 1000);
            Data::assert($physical <= 1000000000, 'La cantidad física excede el rango técnico.');
            $price = isset($item['unit_price']) ? Fixed::parse($item['unit_price']) : null;
            if ($price === null) {
                $this->access->authorize($actor, 'price.pending', $a);
            } elseif ($offer['requires_price'] || Fixed::parse($offer['unit_price']) !== $price || $price === 0) {
                $this->access->authorize($actor, 'price', $a);
            }
            $amount = $price === null ? null : Fixed::line($qty, $price);
            $total += $amount ?? 0;
            $prepared[] = [$p, $offer, $qty, $physical, $units, $price, $amount];
        }
        $op = $this->operation($actor, $s, 'delivery', $v, $total, ['delivered_cents' => $total], true, ['document_id' => $v['document_id'] ?? null, 'draft_uuid' => $draft?->uuid, 'products_count' => count($prepared), 'pricing_status' => collect($prepared)->contains(fn ($l) => $l[5] === null) ? 'pending' : 'valued']);
        foreach ($prepared as [$p,$offer,$qty,$physical,$units,$price,$amount]) {
            $stock = app(InventoryAvailabilityService::class)->stock($p, (int) $a->pos_location_id, demandProjection: []);
            $available = Fixed::parse(number_format(max(0, $stock['available_stock']), 3, '.', ''), 3);
            $move = min($physical, $available);
            if ($move < $physical) {
                abort_unless(app(\App\Services\Cashier\PosAccess::class)->at($actor, 'sales.stock.exception', (int) $a->pos_location_id), 403, 'Falta autorización de existencia digital.');
                Data::assert($v['physical_stock_confirmed'] ?? false, 'Confirma existencia física; quedará pendiente actualizar inventario.');
            }
            $movement = $move > 0 ? $this->move($actor, $a, $op, $p->id, $move, (int) $a->pos_location_id, (int) $a->location_id, 'stand_transfer') : null;
            $line = Data::insert('commercial_lines', ['operation_id' => $op, 'product_id' => $p->id, 'product_name' => $p->display_name, 'unit' => $p->unit, 'quantity_milli' => $physical, 'commercial_quantity_milli' => $qty, 'units_per_presentation_milli' => $units, 'unit_price_cents' => $price, 'amount_cents' => $amount, 'presentation_id' => $offer['presentation_id'] ?? null, 'presentation_label' => $offer['label'], 'presentation_quantity' => Fixed::quantity($qty), 'inventory_movement_id' => $movement]);
            if ($move < $physical) {
                Data::insert('commercial_stock_reconciliations', ['line_id' => $line, 'product_id' => $p->id, 'source_location_id' => $a->pos_location_id, 'destination_location_id' => $a->location_id, 'quantity_milli' => $physical - $move]);
            }
        }
        Data::update('commercial_operations', $op, ['pricing_status' => collect($prepared)->contains(fn ($line) => $line[5] === null) ? 'partial' : 'valued']);
        if ($draft) {
            Data::update('pos_drafts', $draft->id, ['status' => 'consigned', 'active_device_key' => null, 'revision' => $draft->revision + 1]);
            if (! empty($draft->is_account)) {
                app(\App\Services\Cashier\PosAccountService::class)->finished($draft->id, $actor);
            }
        }

        return $this->result($actor, $s->id, $op);
    }

    private function returnProposal(object $s, array $v): array
    {
        $items = Validator::make($v, ['items' => 'required|array|min:1|max:100', 'items.*.line_id' => 'required|integer|distinct', 'items.*.quantity' => 'required|string'])->validate()['items'];
        $goods = collect($this->goods($s->id))->keyBy('id');
        $rows = [];
        $total = 0;
        foreach ($items as $item) {
            $line = $goods[$item['line_id']] ?? null;
            Data::assert($line !== null, 'Selecciona una entrega original de esta cuenta.');
            Data::assert(empty($v['date']) || $v['date'] >= $line['delivery_date'], 'Una devolución no puede ser anterior a su entrega.');
            $q = Fixed::parse($item['quantity'], 3);
            Data::assert($q > 0 && $q <= $line['returnable_milli'], 'La devolución excede la mercancía disponible de esta entrega.');
            Data::assert($q % 1000 === 0 || $line['unit'] === 'kg', 'Devuelve presentaciones completas y cerradas.');
            Data::assert($line['unit_price_cents'] !== null, 'Asigna el precio pendiente antes de valorar esta devolución.');
            $amount = Fixed::line($line['returned_milli'] + $q, $line['unit_price_cents']) - Fixed::line($line['returned_milli'], $line['unit_price_cents']);
            Data::assert(($q * $line['units_per_presentation_milli']) % 1000 === 0, 'Equivalencia inválida.');
            $rows[] = [$line, $q, $amount];
            $total += $amount;
        }

        return [$rows, $total];
    }

    private function requestReturn(User $actor, object $s, object $a, array $v): array
    {
        Data::assert($v['closed_goods'] ?? false, 'Solo se reciben presentaciones cerradas.');
        [$rows,$total] = $this->returnProposal($s, $v);
        $op = $this->operation($actor, $s, 'return', $v, $total, ['returned_cents' => $total], false, ['closed_goods' => true]);
        foreach ($rows as [$line,$q,$amount]) {
            Data::insert('commercial_lines', ['operation_id' => $op, 'delivery_line_id' => $line['id'], 'product_id' => $line['product_id'], 'product_name' => $line['product_name'], 'unit' => $line['unit'], 'quantity_milli' => intdiv($q * $line['units_per_presentation_milli'], 1000), 'commercial_quantity_milli' => $q, 'units_per_presentation_milli' => $line['units_per_presentation_milli'], 'unit_price_cents' => $line['unit_price_cents'], 'amount_cents' => $amount, 'presentation_id' => $line['presentation_id'], 'presentation_label' => $line['presentation_label'], 'presentation_quantity' => Fixed::quantity($q)]);
        }

        return $this->result($actor, $s->id, $op);
    }

    private function approve(User $actor, object $s, object $a, array $v, bool $reject = false): array
    {
        $op = DB::table('commercial_operations')->where('id', $v['operation_id'] ?? 0)->where('season_id', $s->id)->lockForUpdate()->first();
        abort_unless($op, 404);
        Data::assert($op->created_by !== $actor->id, 'La operación requiere revisión de otra persona.');
        $ability = match ($op->hybrid_action) {
            'return' => 'return.approve','payment' => 'payment.approve','refund' => 'refund.authorize',default => null
        };
        Data::assert($ability !== null, 'Esta operación no admite aprobación.');
        $this->access->authorize($actor, $ability, $a);
        Data::assert(mb_strlen(trim($v['reason'] ?? '')) >= 5, 'Explica la revisión.');
        if ($reject) {
            Data::assert(in_array($op->hybrid_action, ['return', 'refund'], true) && $op->status === 'pending', 'Solo puedes rechazar devoluciones o reembolsos pendientes; el dinero recibido requiere conciliación.');
            $r = Data::json($op->receipt);
            $r['status'] = 'rejected';
            $r['reviewed_by'] = $actor->id;
            $r['review_reason'] = $v['reason'];
            Data::update('commercial_operations', $op->id, ['status' => 'rejected', 'receipt' => $r]);
            app(AuditService::class)->record($actor->id, 'hybrid_rejected', 'commercial_account', $a->id, ['operation_id' => $op->id, 'reason' => $v['reason']]);

            return $this->result($actor, $s->id, $op->id);
        }
        if (in_array($op->status, ['confirmed', 'approved'], true)) {
            return $this->result($actor, $s->id, $op->id);
        }
        Data::assert($op->status === 'pending', 'La operación no está pendiente.');
        $summary = $this->summary($s->id);
        if ($op->hybrid_action === 'payment' && $s->consignment_kind === 'person') {
            Data::assert($op->amount_cents <= $summary['balance_cents'], 'El saldo ya no admite este abono.');
        }
        if ($op->hybrid_action === 'refund') {
            Data::assert($op->amount_cents <= max(0, -$summary['balance_cents']), 'El saldo ya no admite este reembolso.');
        }
        if ($op->hybrid_action === 'return') {
            if ($s->consignment_kind === 'person' && $summary['balance_cents'] - $op->amount_cents < 0) {
                $this->access->authorize($actor, 'return.credit', $a);
            }
            foreach (DB::table('commercial_lines')->where('operation_id', $op->id)->get() as $line) {
                Data::assert(! DB::table('commercial_stock_reconciliations')->where('line_id', $line->delivery_line_id)->where('status', 'pending')->exists(), 'Actualiza el inventario pendiente antes de recibir físicamente esta entrega.');
                $goods = collect($this->goods($s->id))->keyBy('id');
                $origin = $goods[$line->delivery_line_id] ?? null;
                Data::assert($origin && $line->commercial_quantity_milli <= $origin['remaining_milli'], 'La cantidad disponible cambió.');
                $expected = Fixed::line($origin['returned_milli'] + $line->commercial_quantity_milli, $origin['unit_price_cents']) - Fixed::line($origin['returned_milli'], $origin['unit_price_cents']);
                Data::assert($expected === $line->amount_cents, 'Cambió la distribución de centavos. Rechaza este borrador y vuelve a capturar la devolución.');
                if (Product::findOrFail($line->product_id)->requires_document_review) {
                    abort_unless(app(\App\Services\Cashier\PosAccess::class)->at($actor, 'inventory.capture.regulated', (int) $a->pos_location_id), 403);
                }
                $movement = $this->move($actor, $a, $op->id, $line->product_id, $line->quantity_milli, (int) $a->location_id, (int) $a->pos_location_id, 'stand_return');
                Data::update('commercial_lines', $line->id, ['inventory_movement_id' => $movement]);
            }
        }
        $receipt = Data::json($op->receipt) + ['reviewed_by' => $actor->id, 'reviewed_at' => now()->toIso8601String(), 'review_reason' => $v['reason']];
        $receipt['status'] = $op->hybrid_action === 'refund' ? 'approved' : 'confirmed';
        Data::update('commercial_operations', $op->id, ['status' => $receipt['status'], 'confirmed_by' => $actor->id, 'confirmed_at' => $op->hybrid_action === 'refund' ? null : now(), 'receipt' => $receipt]);
        if ($op->hybrid_action !== 'refund') {
            $this->post($op->id, $actor);
        }
        app(AuditService::class)->record($actor->id, 'hybrid_approved', 'commercial_account', $a->id, ['operation_id' => $op->id, 'reason' => $v['reason']]);

        return $this->result($actor, $s->id, $op->id);
    }

    private function executeRefund(User $actor, object $s, object $a, array $v): array
    {
        $op = DB::table('commercial_operations')->where('id', $v['operation_id'] ?? 0)->where('season_id', $s->id)->where('hybrid_action', 'refund')->lockForUpdate()->first();
        abort_unless($op, 404);
        if ($op->status === 'confirmed') {
            return $this->result($actor, $s->id, $op->id);
        }
        Data::assert($op->status === 'approved' && $op->confirmed_by !== $actor->id, 'El reembolso debe estar autorizado por otra persona.');
        $reviewer = User::find($op->confirmed_by);
        Data::assert($reviewer && $this->access->allows($reviewer, 'refund.authorize', $a), 'La autorización ya no está vigente.');
        Data::assert($op->amount_cents <= max(0, -$this->summary($s->id)['balance_cents']), 'El saldo a favor cambió.');
        Data::assert(in_array($v['method'] ?? '', ['cash', 'transfer', 'card', 'other'], true), 'Selecciona el método de reembolso.');
        Data::assert($v['method'] === 'cash' || ! empty($v['reference']), 'Identifica la referencia del egreso.');
        $r = Data::json($op->receipt);
        $r['status'] = 'confirmed';
        $r['executed_by'] = $actor->id;
        $r['method'] = $v['method'];
        $r['reference'] = $v['reference'] ?? null;
        Data::update('commercial_operations', $op->id, ['status' => 'confirmed', 'confirmed_at' => now(), 'method' => $v['method'], 'reference' => $v['reference'] ?? null, 'receipt' => $r]);
        $this->post($op->id, $actor);
        $this->cash($actor, $a, $op->id, $v['method'] === 'cash' ? -$op->amount_cents : 0, $v['method'] === 'transfer' ? -$op->amount_cents : 0, $v['method'], -$op->amount_cents);
        app(AuditService::class)->record($actor->id, 'hybrid_refund_executed', 'commercial_account', $a->id, ['operation_id' => $op->id]);

        return $this->result($actor, $s->id, $op->id);
    }

    private function price(User $actor, object $s, object $a, array $v): array
    {
        $items = Validator::make($v, ['items' => 'required|array|min:1|max:100', 'items.*.line_id' => 'required|integer|distinct', 'items.*.unit_price' => 'required|string', 'reason' => 'required|string|min:5|max:2000'])->validate()['items'];
        $total = 0;
        $op = $this->operation($actor, $s, 'price', $v, 0, [], true);
        foreach ($items as $item) {
            $l = DB::table('commercial_lines as l')->join('commercial_operations as o', 'o.id', '=', 'l.operation_id')->where('l.id', $item['line_id'])->where('o.season_id', $s->id)->where('o.hybrid_action', 'delivery')->select('l.*')->lockForUpdate()->first();
            Data::assert($l && $l->unit_price_cents === null, 'La partida no existe o ya está valorada.');
            Data::assert(! DB::table('commercial_operations')->where('reverses_id', $l->operation_id)->exists(), 'La entrega fue revertida.');
            $price = Fixed::parse($item['unit_price']);
            $amount = Fixed::line($l->commercial_quantity_milli, $price);
            $total += $amount;
            Data::update('commercial_lines', $l->id, ['unit_price_cents' => $price, 'amount_cents' => $amount]);
            // The original receipt remains provisional; the valuation is a new, immutable document.
            app(AuditService::class)->record($actor->id, 'hybrid_price_assigned', 'commercial_account', $a->id, ['line_id' => $l->id, 'valuation_operation' => $op, 'unit_price_cents' => $price, 'reason' => $v['reason']]);
        }
        $r = Data::json(Data::get('commercial_operations', $op)->receipt);
        $r['deltas'] = ['delivered_cents' => $total];
        $r['valuations'] = $items;
        $r['amount_cents'] = $total;
        Data::update('commercial_operations', $op, ['amount_cents' => $total, 'receipt' => $r]);
        $this->post($op, $actor);

        return $this->result($actor, $s->id, $op);
    }

    private function cut(User $actor, object $s, object $a, array $v, bool $final): array
    {
        $summary = $this->summary($s->id);
        $goods = $this->goods($s->id);
        $items = Validator::make($v, ['items' => 'present|array', 'items.*.line_id' => 'required|integer|distinct', 'items.*.sold' => 'required|string', 'items.*.kept' => 'required|string'])->validate()['items'];
        $entries = collect($items)->keyBy('line_id');
        $reconciled = true;
        foreach ($goods as $l) {
            if ($l['remaining_milli'] === 0) {
                continue;
            }
            $e = $entries[$l['id']] ?? null;
            if (! $e) {
                $reconciled = false;

                continue;
            }
            $sold = Fixed::parse($e['sold'], 3);
            $kept = Fixed::parse($e['kept'], 3);
            Data::assert($sold + $kept === $l['remaining_milli'], 'La mercancía vendida y cerrada que permanece debe conciliar con la entrega #'.$l['id'].'.');
            if ($final && $kept !== 0) {
                $reconciled = false;
            }
        }
        Data::assert(count($items) === count(array_intersect(array_keys($entries->all()), array_column($goods, 'id'))), 'Hay partidas ajenas a la consignación.');
        $stockPending = DB::table('commercial_stock_reconciliations as p')->join('commercial_lines as l', 'l.id', '=', 'p.line_id')->join('commercial_operations as o', 'o.id', '=', 'l.operation_id')->where('o.season_id', $s->id)->where('p.status', 'pending')->exists();
        $close = $final && $summary['balance_cents'] === 0 && $summary['pending_prices'] === 0 && $summary['pending_movements'] === 0 && $summary['financial_matches'] && $reconciled && ! $stockPending;
        $summary['operation_ids'] = DB::table('commercial_operations')->where('season_id', $s->id)->whereNotNull('hybrid_action')->whereNotNull('confirmed_at')->orderBy('id')->pluck('id')->all();
        $summary['pending_operation_ids'] = DB::table('commercial_operations')->where('season_id', $s->id)->whereIn('status', ['pending', 'approved'])->orderBy('id')->pluck('id')->all();
        $op = $this->operation($actor, $s, $final ? 'final_cut' : 'partial_cut', $v, 0, [], true, ['snapshot' => $summary, 'reconciliation' => $items, 'goods' => $goods, 'finalized' => $close, 'money_due_to' => $summary['balance_cents'] < 0 ? 'client' : 'san_rafael']);
        if ($final) {
            Data::update('commercial_seasons', $s->id, ['operating_status' => $close ? 'settled' : 'pending_settlement', 'closed_at' => $close ? now() : null, 'closed_by' => $close ? $actor->id : null]);
        }
        if ($close) {
            $recognized = (int) collect($goods)->sum(fn ($l) => Fixed::line($l['remaining_milli'], $l['unit_price_cents']));
            $r = Data::json(Data::get('commercial_operations', $op)->receipt);
            $r['recognized_sale_cents'] = $recognized;
            $r['amount_cents'] = $recognized;
            Data::update('commercial_operations', $op, ['type' => 'sale', 'amount_cents' => $recognized, 'receipt' => $r]);
            foreach ($goods as $l) {
                if ($l['remaining_milli'] <= 0) {
                    continue;
                }
                $quantity = intdiv($l['remaining_milli'] * $l['units_per_presentation_milli'], 1000);
                $movement = $this->move($actor, $a, $op, $l['product_id'], $quantity, (int) $a->location_id, null, 'sale');
                Data::insert('commercial_lines', ['operation_id' => $op, 'delivery_line_id' => $l['id'], 'product_id' => $l['product_id'], 'product_name' => $l['product_name'], 'unit' => $l['unit'], 'quantity_milli' => $quantity, 'commercial_quantity_milli' => $l['remaining_milli'], 'unit_price_cents' => $l['unit_price_cents'], 'amount_cents' => Fixed::line($l['remaining_milli'], $l['unit_price_cents']), 'presentation_id' => $l['presentation_id'], 'presentation_label' => $l['presentation_label'], 'presentation_quantity' => Fixed::quantity($l['remaining_milli']), 'units_per_presentation_milli' => $l['units_per_presentation_milli'], 'inventory_movement_id' => $movement]);
            }
        }

        return $this->result($actor, $s->id, $op);
    }

    private function reverse(User $actor, object $s, object $a, array $v): array
    {
        Data::assert(mb_strlen(trim($v['reason'] ?? '')) >= 5, 'Explica la reversión.');
        $original = DB::table('commercial_operations')->where('id', $v['operation_id'] ?? 0)->where('season_id', $s->id)->lockForUpdate()->first();
        Data::assert($original && $original->confirmed_at && in_array($original->hybrid_action, ['payment', 'refund', 'delivery', 'return'], true), 'Este movimiento no admite reversión automática.');
        Data::assert(! DB::table('commercial_operations')->where('reverses_id', $original->id)->exists(), 'El movimiento ya fue revertido.');
        Data::assert($original->created_by !== $actor->id, 'La reversión requiere revisión independiente.');
        $receipt = Data::json($original->receipt);
        $d = array_map(fn ($amount) => -$amount, $receipt['deltas']);
        $compensated = (int) $original->amount_cents;
        if ($original->hybrid_action === 'delivery') {
            $compensated = (int) DB::table('commercial_lines')->where('operation_id', $original->id)->sum('amount_cents');
            $d = ['delivered_cents' => -$compensated];
        }
        $quantityDeltas = [];
        $summary = $this->summary($s->id);
        $next = $summary['balance_cents'] + ($d['delivered_cents'] ?? 0) - ($d['returned_cents'] ?? 0) - ($d['paid_cents'] ?? 0) + ($d['refunded_cents'] ?? 0);
        if ($s->consignment_kind === 'person' && $next < 0) {
            $this->access->authorize($actor, 'return.credit', $a);
        }
        $op = $this->operation($actor, $s, 'reversal', $v, -$compensated, $d, true, ['reversal_of' => $original->id]);
        Data::update('commercial_operations', $op, ['reverses_id' => $original->id]);
        foreach (DB::table('commercial_lines')->where('operation_id', $original->id)->get() as $l) {
            if ($original->hybrid_action === 'delivery') {
                Data::assert(! DB::table('commercial_stock_reconciliations')->where('line_id', $l->id)->where('status', 'pending')->exists(), 'Actualiza primero el inventario pendiente.');
                $g = collect($this->goods($s->id))->firstWhere('id', $l->id);
                Data::assert($g && $g['returned_milli'] === 0 && $g['sold_milli'] === 0, 'La entrega tiene devoluciones o ventas; revierte esas dependencias primero.');
                Data::assert(! DB::table('commercial_lines')->where('delivery_line_id', $l->id)->whereIn('operation_id', DB::table('commercial_operations')->where('status', 'pending')->select('id'))->exists(), 'Hay devoluciones pendientes.');
            }
            if ($l->inventory_movement_id) {
                $m = Data::get('inventory_movements', $l->inventory_movement_id);
                $this->move($actor, $a, $op, $l->product_id, Fixed::parse((string) $m->quantity, 3), $m->to_location_id, $m->from_location_id, 'correction');
            }
            if ($original->hybrid_action === 'return') {
                $quantityDeltas[$l->delivery_line_id] = ['returned_milli' => -$l->commercial_quantity_milli];
            }
        }
        if ($quantityDeltas) {
            $r = Data::json(Data::get('commercial_operations', $op)->receipt);
            $r['goods_delta'] = $quantityDeltas;
            Data::update('commercial_operations', $op, ['receipt' => $r]);
        }
        if (in_array($original->hybrid_action, ['payment', 'refund'], true)) {
            $this->access->authorize($actor, 'refund.execute', $a);
            $amount = $original->hybrid_action === 'payment' ? -$original->amount_cents : $original->amount_cents;
            $this->cash($actor, $a, $op, $original->method === 'cash' ? $amount : 0, $original->method === 'transfer' ? $amount : 0, $original->method, $amount);
        }

        return $this->result($actor, $s->id, $op);
    }

    private function move(User $actor, object $a, int $op, int $product, int $quantity, ?int $from, ?int $to, string $type): int
    {
        return app(InventoryMovementService::class)->record($product, $quantity / 1000, $from, $to, $type, $actor->id, 'Consignación híbrida #'.$op, 'hybrid_consignment', $op);
    }

    /** Narrow trusted-document exception to generic warehouse visibility; never a client-supplied scope. */
    public function movementAllowed(User $actor, int $operation, ?int $from, ?int $to): bool
    {
        $op = DB::table('commercial_operations')->where('id', $operation)->whereNotNull('hybrid_action')->first();
        if (! $op) {
            return false;
        }
        $a = $this->account($op->account_id);
        $permission = match ($op->hybrid_action) {
            'delivery' => 'deliver','return' => 'return.approve','final_cut' => 'cut.final','reversal' => 'reverse',default => null
        };
        if (! $permission || ! $this->access->allows($actor, $permission, $a)) {
            return false;
        }
        $locations = [(int) $a->pos_location_id, (int) $a->location_id];

        return in_array($from, $locations, true) && ($to === null && $op->hybrid_action === 'final_cut' || in_array($to, $locations, true)) && $from !== $to;
    }
}
