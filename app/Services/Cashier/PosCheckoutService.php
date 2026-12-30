<?php

namespace App\Services\Cashier;

use App\Models\Product;
use App\Models\User;
use App\Services\Cashier\PosAccess as InventoryAccess;
use App\Services\Commercial\CommercialAccess;
use App\Services\Commercial\Fixed;
use App\Services\Commercial\OperationService;
use App\Services\Inventory\InventoryData as Data;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

/** Orchestrates existing cash and commercial documents inside the caller's inventory transaction. */
class PosCheckoutService
{
    public function show(User $actor, string $uuid, bool $salesView = false): array
    {
        app(InventoryAccess::class)->authorize($actor, $salesView ? 'sales.view' : 'sales.view_own');
        $account = \Illuminate\Support\Facades\Schema::hasColumn('pos_drafts', 'is_account') ? DB::table('pos_drafts')->where('uuid', $uuid)->where('is_account', true)->first() : null;
        $accountView = $account && app(PosAccountAccess::class)->allows($actor, $account);
        $row = DB::table('pos_checkouts')->where('uuid', $uuid)->when(! $salesView && ! $accountView, fn ($q) => $q->where('owner_id', $actor->id))->first();
        abort_unless($row && ($salesView || app(CashierService::class)->locations($actor)->where('id', $row->location_id)->exists()), 404);
        $receipt = json_decode(Crypt::decryptString($row->receipt), true, flags: JSON_THROW_ON_ERROR);
        $season = Data::get('commercial_seasons', $receipt['season']['id']);
        if (! $accountView) {
            app(CommercialAccess::class)->account($actor, $season->account_id);
        }
        $cashPending = $row->cash_sale_id ? ($salesView ? app(CashierService::class)->showForSales($actor, $row->cash_sale_id) : app(CashierService::class)->show($actor, $row->cash_sale_id))['stock_reconciliation'] : [];

        $delivery = DB::table('commercial_operations')->where('pos_checkout_id', $row->id)->where('type', 'delivery')->first();
        $valuation = $delivery ? ['operation_id' => $delivery->id, 'status' => $delivery->pricing_status, 'revision' => $delivery->pricing_revision, 'known_amount_cents' => (int) $delivery->amount_cents, 'pending_lines' => DB::table('commercial_lines')->where('operation_id', $delivery->id)->whereNull('unit_price_cents')->count()] : null;

        return ['valuation_summary' => $valuation, 'checkout' => ['uuid' => $uuid, 'cash_sale_id' => $row->cash_sale_id], 'receipt' => $receipt, 'items' => $receipt['items'], 'stock_reconciliation' => array_merge(array_map(fn ($p) => array_merge((array) $p, ['id' => 'cash-'.((array) $p)['id']]), $cashPending), DB::table('commercial_stock_reconciliations as s')->join('commercial_lines as l', 'l.id', '=', 's.line_id')->join('commercial_operations as o', 'o.id', '=', 'l.operation_id')->where('o.pos_checkout_id', $row->id)->select('s.id', 's.product_id', 's.status', 's.quantity_milli')->get()->map(fn ($p) => array_merge((array) $p, ['quantity' => Fixed::quantity((int) $p->quantity_milli)]))->all()), 'commercial_operations' => $receipt['commercial_operations']];
    }

    public function create(User $actor, object $draft, array $projection, array $payment, array $salePayload): array
    {
        $existing = DB::table('pos_checkouts')->where('draft_id', $draft->id)->first();
        if ($existing) {
            return $this->show($actor, $existing->uuid);
        }
        Data::assert($draft->season_id !== null, 'Selecciona al responsable de esta operación.');
        $season = Data::get('commercial_seasons', $draft->season_id, true);
        Data::assert((int) $season->year === (int) now(config('mobile.event_timezone'))->format('Y'), 'La operación requiere la temporada actual. Actualiza el borrador.');
        $access = app(CommercialAccess::class);
        $account = $access->account($actor, $season->account_id, true);
        $access->authorize($actor, $account->id, 'deliver');
        $access->authorize($actor, $account->id, 'prices');
        Data::assert($account->principal_id === $season->principal_id, 'El responsable cambió; revisa la temporada.');
        $allocations = $projection['allocations'];
        $cashDue = $allocations['cash'];
        $cash = (int) $payment['cash_received_cents'];
        $bank = (int) ($payment['transfer_received_cents'] ?? 0);
        $method = $payment['method'] ?? 'cash';
        Data::assert($bank <= $cashDue && $cash + $bank >= $cashDue, 'Los medios recibidos deben cubrir solo el importe de contado.', 'CASH_INSUFFICIENT');
        Data::assert($method !== 'cash' || $bank === 0, 'El cobro en efectivo no admite transferencia oculta.');
        Data::assert($method !== 'transfer' || $cash === 0, 'La transferencia no admite efectivo oculto.');
        Data::assert($method !== 'mixed' || ($cash > 0 && $bank > 0), 'Identifica ambos medios recibidos.');
        Data::assert($cashDue > 0 || ($cash === 0 && $bank === 0), 'Registra el dinero como abono de temporada.');
        $checkout = Data::insert('pos_checkouts', ['uuid' => $draft->uuid, 'draft_id' => $draft->id, 'owner_id' => $actor->id, 'location_id' => $draft->location_id, 'receipt' => Crypt::encryptString('{}')]);
        $lines = [];
        $receiptItems = [];
        foreach ($projection['items'] as $line) {
            $product = Product::findOrFail($line['product_id']);
            $offer = app(PosPriceService::class)->offer($product, $line['presentation_id'], $line['price_tier'], $draft->client_type_id);
            Data::assert($line['price_tier'] === 'unit' && $offer['units'] === 1 && (int) $product->inventory_pack_size === 1, 'Selecciona una presentación física independiente; los empaques abiertos requieren su procedimiento.');
            $discount = $projection['discount_summary']['lines'][$line['line_uuid']];
            $lines[] = ['product_id' => $product->id, 'unit' => $product->unit, 'quantity' => $line['quantity'], 'unit_price' => $line['unit_price'], 'discount_cents' => $discount, 'presentation_id' => $line['presentation_id'], 'presentation_label' => $line['presentation_label'], 'presentation_quantity' => $line['quantity']];
            $receiptItems[] = ['id' => $line['line_uuid'], 'product_id' => $product->id, 'product_name' => $line['display_name'], 'quantity' => $line['quantity'], 'unit' => $product->unit, 'presentation_label' => $line['presentation_label'], 'unit_price' => $line['unit_price'], 'reference_unit_price' => $line['reference_price'], 'discount_cents' => $discount, 'subtotal' => $line['unit_price'] === null ? null : Fixed::money($projection['discount_summary']['net_lines'][$line['line_uuid']])];
        }
        $ops = app(OperationService::class);
        $delivery = $ops->posDelivery($account->id, $actor, $checkout, $season->id, $draft->sale_mode === 'credit' ? 'credit' : 'consignment', ['type' => 'delivery', 'date' => $payment['date'], 'currency' => 'MXN', 'items' => $lines, 'location_id' => $draft->location_id, 'physical_stock_confirmed' => $payment['physical_stock_confirmed'], 'document_reviewed' => false, 'notes' => 'Entrega única POS '.$draft->uuid]);
        $shipping = (int) ($draft->shipping_cents ?? 0);
        if ($shipping > 0 && $draft->sale_mode !== 'mixed') {
            $ops->entry(Data::get('commercial_operations', $delivery['id']), 'pos-shipping-'.$checkout, $shipping, $actor);
        }
        $documents = [['id' => $delivery['id'], 'account_id' => $account->id, 'folio' => $delivery['folio'], 'type' => 'delivery']];
        if ($draft->sale_mode === 'mixed' && $allocations['cash'] + $allocations['credit'] > 0) {
            $ops->entry(Data::get('commercial_operations', $delivery['id']), 'pos-allocation-'.$checkout, $allocations['cash'] + $allocations['credit'], $actor);
        }
        if ($cashDue > 0) {
            $paid = app(PosSeasonPaymentService::class)->record($actor, ['request_id' => $draft->uuid, 'season_id' => $season->id, 'date' => $payment['date'], 'amount' => Fixed::money($cashDue), 'method' => $method, 'reference' => $payment['transfer_reference'] ?? null, 'cash_received_cents' => $cashDue - $bank, 'transfer_received_cents' => $bank], true);
            Data::update('commercial_operations', $paid['id'], ['pos_checkout_id' => $checkout]);
            $documents[] = ['id' => $paid['id'], 'account_id' => $account->id, 'folio' => $paid['folio'], 'type' => 'payment'];
        }
        $receipt = ['total_weight_kg' => $projection['total_weight_kg'], 'shipping_cents' => $shipping, 'total_cents' => $projection['totals']['known_total_cents'], 'pricing_status' => $projection['pricing_status'], 'pending_prices' => $projection['pending_prices'], 'folio' => 'POS-'.str_pad((string) $checkout, 8, '0', STR_PAD_LEFT), 'currency' => 'MXN', 'date' => $payment['date'], 'sale_mode' => $draft->sale_mode, 'allocation_version' => 1, 'totals_by_mode' => $allocations, 'amount_cents' => $cashDue, 'delivery_value_cents' => $projection['discount_summary']['total_cents'], 'gross_cents' => $projection['discount_summary']['gross_cents'], 'discount_cents' => $projection['discount_summary']['discount_cents'], 'discount_authorized_by' => $projection['discount_summary']['discount_cents'] > 0 ? app(PosAuthorizationService::class)->discountAuthorizer($actor) : null, 'method' => $method, 'cash_received_cents' => $cash, 'transfer_received_cents' => $bank, 'change_cents' => $cash + $bank - $cashDue, 'received_by' => $actor->id, 'received_at' => now()->toIso8601String(), 'customer' => ['id' => $draft->customer_id, 'name' => $draft->client_name, 'address' => $draft->client_address, 'phone' => $draft->client_phone], 'season' => ['id' => $season->id, 'name' => $season->name, 'principal_id' => $season->principal_id, 'principal_name' => $season->principal_name], 'items' => $receiptItems, 'commercial_operations' => $documents];
        Data::update('pos_checkouts', $checkout, ['receipt' => Crypt::encryptString(json_encode($receipt, JSON_THROW_ON_ERROR))]);

        app(PosShiftService::class)->attach($actor, (int) $draft->location_id, 'checkout', $checkout, $receipt);

        return $this->show($actor, $draft->uuid);
    }
}
