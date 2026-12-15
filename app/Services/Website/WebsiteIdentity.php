<?php

namespace App\Services\Website;

use App\Models\Role;
use App\Models\User;
use App\Services\Cashier\PosCustomerService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

class WebsiteIdentity
{
    public function register(array $input): User
    {
        $data = Validator::make($input, ['name' => ['required', 'string', 'max:180'], 'email' => ['required', 'email:rfc', 'max:255'], 'phone' => ['required', 'string', 'max:25'], 'password' => ['required', 'string', 'min:12', 'max:200', 'confirmed'], 'consent' => ['required', 'accepted'], 'role_id' => ['prohibited'], 'client_type_id' => ['prohibited']])->validate();
        $data['email'] = mb_strtolower(trim($data['email']));
        $phone = PosCustomerService::phoneKey($data['phone']);
        if (strlen($phone) < 10 || strlen($phone) > 15) {
            throw ValidationException::withMessages(['phone' => 'Escribe un teléfono válido.']);
        }

        return DB::transaction(function () use ($data) {
            $role = Role::firstOrCreate(['name' => 'website_customer'], ['description' => 'Cliente general del portal', 'active' => true, 'permissions_configured' => true]);
            $role = Role::whereKey($role->id)->lockForUpdate()->firstOrFail();
            abort_unless($role->active && $role->permissions_configured && ! DB::table('role_permissions')->where('role_id', $role->id)->exists(), 503, 'El registro requiere revisión de configuración.');
            if (User::whereRaw('LOWER(email) = ?', [$data['email']])->exists()) {
                throw ValidationException::withMessages(['email' => 'No pudimos completar el registro. Si ya tienes una cuenta, inicia sesión o recupera tu contraseña.']);
            }
            $user = User::create(collect($data)->only(['name', 'email', 'phone', 'password'])->all() + ['role_id' => $role->id]);
            DB::table('website_profiles')->insert(['user_id' => $user->id, 'public_registration' => true, 'consented_at' => now(), 'preferences' => json_encode(['push' => true, 'marketing_notifications' => false]), 'created_at' => now(), 'updated_at' => now()]);
            app(WebsitePlatformService::class)->increment('registrations');

            return $user;
        }, 3);
    }

    public function verified(User $user): void
    {
        DB::transaction(function () use ($user) {
            $user = User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $user->forceFill(['email_verified_at' => now()])->save();
            if (! DB::table('website_profiles')->where('user_id', $user->id)->where('public_registration', true)->exists() || DB::table('website_customer_links')->where('user_id', $user->id)->exists()) {
                return;
            }
            $type = app(\App\Services\Cashier\PosPriceService::class)->defaultClientTypeId();
            if (! $type) {
                return; // An administrator must configure the real public customer type first.
            }
            DB::table('client_types')->orderBy('id')->lockForUpdate()->get(['id']);
            $phone = PosCustomerService::phoneKey($user->phone);
            $exists = DB::table('clients')->whereRaw('LOWER(email) = ?', [mb_strtolower($user->email)])->exists()
                || DB::table('clients')->get(['phone'])->contains(fn ($row) => PosCustomerService::phoneKey($row->phone) === $phone);
            if ($exists) {
                return; // Historical identity always requires the explicit administrator link.
            }
            $id = DB::table('clients')->insertGetId(['name' => $user->name, 'email' => $user->email, 'phone' => $user->phone, 'pos_phone_key' => $phone, 'client_type_id' => $type, 'active' => true, 'created_at' => now(), 'updated_at' => now()]);
            app(\App\Services\Promotions\CustomerIdentityResolver::class)->syncContact(DB::table('clients')->find($id));
            DB::table('website_customer_links')->insert(['user_id' => $user->id, 'client_id' => $id, 'granted_by' => $user->id, 'created_at' => now(), 'updated_at' => now()]);
        }, 3);
    }
}
