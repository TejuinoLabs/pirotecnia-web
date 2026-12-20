<?php

namespace App\Services\Commercial;

use App\Models\User;
use App\Services\Inventory\AuditService;
use App\Services\Inventory\InventoryData as Data;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class AccountService
{
    public function save(User $actor, array $input, ?int $id = null): array
    {
        abort_unless(app(CommercialAccess::class)->staff($actor, 'manage'), 403);
        $data = Validator::make($input, ['name' => ['required', 'string', 'max:255'], 'type' => ['required', 'in:distributor,stand'],
            'mode' => ['required', 'in:consignment,credit'], 'principal_id' => ['required', 'integer', 'exists:users,id'],
            'client_id' => ['nullable', 'integer', 'exists:clients,id'], 'contact' => ['nullable', 'string', 'max:255'],
            'notes' => ['nullable', 'string', 'max:2000'], 'document_reference' => ['nullable', 'string', 'max:255'],
            'active' => ['required', 'boolean'], 'authorization' => ['required', 'in:pending,approved,blocked']])->validate();

        return app(\App\Services\Inventory\InventoryTransaction::class)->run(function () use ($actor, $data, $id) {
            $old = $id ? app(CommercialAccess::class)->account($actor, $id, true) : null;
            Data::assert(($old->consignment_model ?? 'legacy') !== 'hybrid', 'Esta cuenta se administra desde Consignaciones del POS.');
            Data::assert(User::whereKey($data['principal_id'])->where('status', 'active')->lockForUpdate()->first() !== null, 'El responsable debe tener una cuenta activa.');
            $key = $id ?: Data::insert('commercial_accounts', $data + ['created_by' => $actor->id]);
            if ($id) {
                Data::update('commercial_accounts', $id, $data);
            } else {
                $location = Data::insert('inventory_locations', ['name' => $data['name'], 'code' => 'COMMERCIAL-'.$key, 'type' => 'commercial']);
                Data::update('commercial_accounts', $key, ['location_id' => $location]);
            }
            DB::table('commercial_members')->updateOrInsert(['account_id' => $key, 'user_id' => $data['principal_id']], ['can_report' => true, 'can_receive' => true, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
            app(AuditService::class)->record($actor->id, 'commercial_account_saved', 'commercial_account', $key, $data, (array) $old);

            app(SeasonService::class)->ensureCurrent((int) $key, $actor);

            return (array) Data::get('commercial_accounts', $key);
        });
    }

    public function member(User $actor, int $account, array $input): array
    {
        app(CommercialAccess::class)->authorize($actor, $account, 'manage');
        $data = Validator::make($input, ['user_id' => ['required', 'integer', 'exists:users,id'], 'active' => ['required', 'boolean'], 'can_report' => ['required', 'boolean'], 'can_receive' => ['required', 'boolean']])->validate();

        return app(\App\Services\Inventory\InventoryTransaction::class)->run(function () use ($actor, $account, $data) {
            $a = app(CommercialAccess::class)->account($actor, $account, true);
            Data::assert($data['active'] || $a->principal_id !== $data['user_id'], 'Cambia primero el responsable principal.');
            Data::assert(! $data['active'] || User::whereKey($data['user_id'])->where('status', 'active')->lockForUpdate()->first() !== null, 'Usuario inactivo.');
            DB::table('commercial_members')->updateOrInsert(['account_id' => $account, 'user_id' => $data['user_id']], $data + ['created_at' => now(), 'updated_at' => now()]);
            app(AuditService::class)->record($actor->id, 'commercial_member_changed', 'commercial_account', $account, $data);

            return $data;
        });
    }
}
