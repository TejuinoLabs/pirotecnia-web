<?php

namespace App\Services\Cashier;

use App\Models\User;
use App\Services\Commercial\Fixed;
use App\Services\Inventory\AuditService;
use App\Services\Cashier\PosAccess as InventoryAccess;
use App\Services\Inventory\InventoryData as Data;
use App\Services\Inventory\InventoryTransaction;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;

class CashierCustomerService
{
    private function decimal(mixed $v, int $scale = 2): string
    {
        return is_float($v) ? number_format($v, $scale, '.', '') : (string) $v;
    }

    public function update(User $actor, int $saleId, array $data): array
    {
        app(InventoryAccess::class)->authorize($actor, 'sales.manage');

        return app(InventoryTransaction::class)->run(function () use ($actor, $saleId, $data) {
            $sale = Data::get('sales', $saleId, true);
            $record = DB::table('cashier_receipts')->where('sale_id', $saleId)->lockForUpdate()->first();
            abort_unless($record, 404);
            Data::assert($sale->status === 'completed', 'Los datos del cliente se actualizan en una venta confirmada activa.');
            foreach (['date', 'warehouse_location_id', 'status', 'notes', 'client_id', 'client_type_id'] as $field) {
                if (array_key_exists($field, $data)) {
                    Data::assert((string) ($data[$field] ?? '') === (string) ($sale->$field ?? ''), 'La venta confirmada solo admite cambios de datos del cliente.');
                }
            }
            foreach (['discount', 'tax'] as $field) {
                if (array_key_exists($field, $data)) {
                    Data::assert(Fixed::parse($this->decimal($data[$field] ?? 0)) === Fixed::parse($this->decimal($sale->$field)), 'No se pueden cambiar importes en una venta confirmada.');
                }
            }
            $normalize = function ($rows) {
                return collect($rows)->map(fn ($l) => ['product_id' => (int) $l['product_id'], 'quantity' => Fixed::parse($this->decimal($l['quantity'], 3), 3), 'unit_price' => Fixed::parse($this->decimal($l['unit_price'])), 'price_tier' => $l['price_tier'] ?? 'unit', 'presentation_id' => isset($l['presentation_id']) ? (int) $l['presentation_id'] : null])->sortBy(fn ($l) => json_encode($l))->values()->all();
            };
            if (isset($data['items'])) {
                Data::assert($normalize($data['items']) === $normalize(app(\App\Services\Inventory\SaleService::class)->items($saleId)->get()->map(fn ($l) => (array) $l)->all()), 'Las partidas e importes confirmados se conservan; solicita una corrección independiente.');
            }
            $receipt = Data::json($record->receipt);
            $old = $receipt['customer'] ?? ['name' => $sale->client_name, 'address' => $sale->client_address ?? '', 'phone' => $sale->client_phone ?? '', 'permit' => ''];
            $customer = ['name' => array_key_exists('client_name', $data) ? (string) ($data['client_name'] ?? '') : $old['name'], 'address' => array_key_exists('client_address', $data) ? (string) ($data['client_address'] ?? '') : $old['address'] ?? '', 'phone' => array_key_exists('client_phone', $data) ? (string) ($data['client_phone'] ?? '') : $old['phone'] ?? '', 'permit' => array_key_exists('client_permit', $data) ? (string) ($data['client_permit'] ?? '') : $old['permit'] ?? ''];
            if (array_key_exists('id', $old)) {
                $customer['id'] = $old['id'];
            }
            $values = ['client_name' => $customer['name'], 'client_address' => $customer['address'], 'client_phone' => $customer['phone'], 'client_email' => array_key_exists('client_email', $data) ? (string) ($data['client_email'] ?? '') : ($sale->client_email ?? '')];
            if ($customer == $old && $values['client_email'] === ($sale->client_email ?? '')) {
                return app(\App\Services\Inventory\SaleService::class)->show($saleId);
            }
            $revision = (int) ($receipt['customer_revision'] ?? 0) + 1;
            Data::insert('cashier_customer_revisions', ['sale_id' => $saleId, 'revision' => $revision, 'actor_id' => $actor->id, 'snapshot' => Crypt::encryptString(json_encode(['before' => $old, 'after' => $customer, 'previous_email' => $sale->client_email, 'email' => $values['client_email']], JSON_THROW_ON_ERROR))]);
            $receipt['customer'] = $customer;
            $receipt['customer_revision'] = $revision;
            $receipt['customer_updated_at'] = now()->toIso8601String();
            Data::update('sales', $saleId, $values);
            Data::update('cashier_receipts', $record->id, ['receipt' => $receipt]);
            app(AuditService::class)->record($actor->id, 'cashier_customer_updated', 'sale', $saleId, ['customer_revision' => $revision]);

            return app(\App\Services\Inventory\SaleService::class)->show($saleId);
        });
    }
}
