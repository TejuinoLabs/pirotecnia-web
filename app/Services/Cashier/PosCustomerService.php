<?php

namespace App\Services\Cashier;

use App\Models\User;
use App\Services\Inventory\AuditService;
use App\Services\Cashier\PosAccess as InventoryAccess;
use App\Services\Inventory\InventoryData as Data;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class PosCustomerService
{
    public function search(User $actor, array $input): array
    {
        app(InventoryAccess::class)->authorize($actor, 'sales.record_own');
        $f = Validator::make($input, ['q' => ['required', 'string', 'min:2', 'max:100']])->setCustomMessages(\App\Support\SpanishValidation::messages())->setAttributeNames(\App\Support\SpanishValidation::attributes())->validate();

        return ['customers' => DB::table('clients')->where('active', true)->where(function ($q) use ($f) {
            $term = '%'.$f['q'].'%';
            $q->where('name', 'like', $term)->orWhere('phone', 'like', $term)->orWhere('email', 'like', $term);
            if (ctype_digit($f['q'])) {
                $q->orWhere('id', (int) $f['q']);
            }
            $phone = self::phoneKey($f['q']);
            if (strlen($phone) >= 4) {
                $q->orWhere('pos_phone_key', 'like', '%'.$phone.'%');
            }
        })->orderBy('name')->orderBy('id')->limit(25)->get(['id', 'name', 'phone', 'email', 'client_type_id']),
            'can_create' => app(InventoryAccess::class)->allows($actor, 'customers.manage') || app(InventoryAccess::class)->allows($actor, 'sales.customers.create')];
    }

    public static function phoneKey(string $value): string
    {
        $digits = preg_replace('/\D/', '', $value);
        // Mexican national/international forms refer to the same phone.
        if (strlen($digits) === 12 && str_starts_with($digits, '52')) {
            $digits = substr($digits, 2);
        }
        if (strlen($digits) === 13 && str_starts_with($digits, '521')) {
            $digits = substr($digits, 3);
        }

        return $digits;
    }

    public function customer(User $actor, int $id): object
    {
        app(InventoryAccess::class)->authorize($actor, 'sales.record_own');
        $row = DB::table('clients')->where('id', $id)->where('active', true)->first();
        abort_unless($row, 404);
        Data::assert($row->client_type_id !== null, 'Completa el tipo de este cliente antes de seleccionarlo.');

        return $row;
    }

    public function editable(User $actor, int $id): array
    {
        app(InventoryAccess::class)->authorize($actor, 'customers.manage');

        return (array) Data::get('clients', $id);
    }

    public function save(User $actor, array $input, ?int $id = null): array
    {
        abort_unless(app(InventoryAccess::class)->allows($actor, 'customers.manage') || app(InventoryAccess::class)->allows($actor, 'sales.customers.create'), 403);
        if ($id !== null) app(InventoryAccess::class)->authorize($actor, 'customers.manage');
        $data = Validator::make($input, ['request_id' => ['required', 'uuid'], 'name' => ['required', 'string', 'max:255'], 'email' => ['nullable', 'email', 'max:255', \Illuminate\Validation\Rule::unique('clients')->ignore($id)],
            'phone' => ['required', 'string', 'max:100'], 'address' => ['nullable', 'string', 'max:255'], 'client_type_id' => ['required', 'integer', 'exists:client_types,id'], 'active' => ['required', 'boolean']])->setCustomMessages(\App\Support\SpanishValidation::messages())->setAttributeNames(\App\Support\SpanishValidation::attributes())->validate();

        if (app(PosAccess::class)->scoped($actor) && ! app(InventoryAccess::class)->allows($actor, 'customers.manage')) abort_unless((int) $data['client_type_id'] === (int) app(PosPriceService::class)->defaultClientTypeId() && $data['active'], 403, 'El alta de mostrador solo permite clientes públicos activos.');

        $requestId = $data['request_id'];
        unset($data['request_id']);

        return app(\App\Services\Inventory\IdempotencyService::class)->run($actor->id, $requestId, 'pos:customer:'.($id ?? 'new'), $data, function () use ($actor, $id, $data) {
            // Serialize new registrations; the unique key also protects concurrent requests.
            DB::table('client_types')->orderBy('id')->lockForUpdate()->get(['id']);
            $phone = self::phoneKey($data['phone']);
            Data::assert(strlen($phone) >= 7 && strlen($phone) <= 15, 'Captura un teléfono válido.');
            $duplicate = DB::table('clients')->when($id, fn ($q) => $q->where('id', '!=', $id))->get(['id', 'phone'])->contains(fn ($row) => self::phoneKey($row->phone) === $phone);
            Data::assert(! $duplicate, 'Ya existe un cliente con este teléfono. Búscalo y selecciónalo.', 'CUSTOMER_DUPLICATE');
            $data['pos_phone_key'] = $phone;
            $old = $id ? Data::get('clients', $id, true) : null;
            $key = $id ?: Data::insert('clients', $data);
            if ($id) {
                Data::update('clients', $id, $data);
            }
            app(\App\Services\Promotions\CustomerIdentityResolver::class)->syncContact(DB::table('clients')->find($key));
            app(AuditService::class)->record($actor->id, 'pos_customer_saved', 'client', $key, ['client_type_id' => $data['client_type_id'], 'active' => $data['active']]);

            return ['id' => $key, 'name' => $data['name'], 'client_type_id' => $data['client_type_id']];
        });
    }
}
