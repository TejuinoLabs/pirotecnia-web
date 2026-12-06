<?php

namespace App\Services\Cashier;

use App\Models\User;
use App\Services\Inventory\AuditService;
use App\Services\Inventory\InventoryAccess;
use App\Services\Inventory\InventoryData as Data;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class PosCustomerService
{
    public function search(User $actor, array $input): array
    {
        app(InventoryAccess::class)->authorize($actor, 'sales.record_own');
        $f = Validator::make($input, ['q' => ['required', 'string', 'min:2', 'max:100']])->validate();

        return ['customers' => DB::table('clients')->where('active', true)->where('name', 'like', '%'.$f['q'].'%')->orderBy('name')->orderBy('id')->limit(25)->get(['id', 'name', 'client_type_id']),
            'can_create' => app(InventoryAccess::class)->allows($actor, 'customers.manage')];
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
        app(InventoryAccess::class)->authorize($actor, 'customers.manage');
        $data = Validator::make($input, ['request_id' => ['required', 'uuid'], 'name' => ['required', 'string', 'max:255'], 'email' => ['nullable', 'email', 'max:255', \Illuminate\Validation\Rule::unique('clients')->ignore($id)],
            'phone' => ['required', 'string', 'max:100'], 'address' => ['nullable', 'string', 'max:255'], 'client_type_id' => ['required', 'integer', 'exists:client_types,id'], 'active' => ['required', 'boolean']])->validate();

        $requestId = $data['request_id'];
        unset($data['request_id']);

        return app(\App\Services\Inventory\IdempotencyService::class)->run($actor->id, $requestId, 'pos:customer:'.($id ?? 'new'), $data, function () use ($actor, $id, $data) {
            $old = $id ? Data::get('clients', $id, true) : null;
            $key = $id ?: Data::insert('clients', $data);
            if ($id) {
                Data::update('clients', $id, $data);
            }
            app(AuditService::class)->record($actor->id, 'pos_customer_saved', 'client', $key, ['client_type_id' => $data['client_type_id'], 'active' => $data['active']]);

            return ['id' => $key, 'name' => $data['name'], 'client_type_id' => $data['client_type_id']];
        });
    }
}
