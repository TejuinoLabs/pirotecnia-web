<?php

namespace App\Services\PublicCatalog;

use App\Models\User;
use App\Services\Cashier\PosCustomerService;
use App\Services\Cashier\PosPriceService;
use App\Services\Inventory\AuditService;
use App\Services\Inventory\IdempotencyService;
use App\Services\Inventory\InventoryAccess;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

/** Catalog pricing grants do not grant access to statements or historical orders. */
class CustomerCatalogAccess
{
    public function authorizeAdmin(User $actor): void
    {
        app(InventoryAccess::class)->authorize($actor, 'customers.manage');
        app(InventoryAccess::class)->authorize($actor, 'settings.manage');
    }

    public function emailHash(string $email): string
    {
        return hash_hmac('sha256', 'customer-catalog:'.mb_strtolower(trim($email)), config('app.key'));
    }

    public function forUser(?User $user, bool $lock = false): ?object
    {
        if (! $user || ! Schema::hasTable('public_customer_catalog_access')) {
            return null;
        }
        // Reload identity: stale sessions and unverified email changes cannot retain a grant.
        $user = User::find($user->id);
        if (! $user || $user->status !== 'active' || ! $user->email_verified_at || ! filter_var($user->email, FILTER_VALIDATE_EMAIL)) {
            return null;
        }
        if ($lock) {
            // Use the same lock order as customer registration and edits.
            DB::table('client_types')->orderBy('id')->lockForUpdate()->get(['id']);
        }
        $query = DB::table('public_customer_catalog_access as access')
            ->join('clients as client', 'client.id', '=', 'access.client_id')
            ->join('client_types as type', 'type.id', '=', 'access.client_type_id')
            ->where('access.email_hash', $this->emailHash($user->email))->where('client.active', true)
            ->whereColumn('client.client_type_id', 'access.client_type_id');
        $grant = ($lock ? $query->lockForUpdate() : $query)->first(['access.client_id', 'access.client_type_id', 'access.email_hash', 'client.email', 'type.name as type_name']);

        return $grant && hash_equals($grant->email_hash, $this->emailHash($grant->email ?? '')) ? $grant : null;
    }

    public function assertViewer(?object $order): void
    {
        if (! ($order->catalog_client_id ?? null)) {
            return;
        }
        $grant = $this->forUser(request()->user());
        abort_unless($grant && (int) $grant->client_id === (int) $order->catalog_client_id && (int) $grant->client_type_id === (int) $order->catalog_client_type_id, 403, 'Inicia sesión con la cuenta habilitada para consultar este catálogo.');
    }

    public function priceType(?object $order = null): ?int
    {
        // An existing request retains its agreed customer type, including during staff review.
        if ($order) {
            return $order->catalog_client_type_id ?? app(PosPriceService::class)->defaultClientTypeId();
        }

        return $this->forUser(request()->user())?->client_type_id ?? app(PosPriceService::class)->defaultClientTypeId();
    }

    public function version(object $client): string
    {
        $grant = DB::table('public_customer_catalog_access')->where('client_id', $client->id)->first();

        return hash('sha256', json_encode([$client, $grant], JSON_THROW_ON_ERROR));
    }

    public function save(User $actor, array $input, ?int $id = null): array
    {
        $this->authorizeAdmin($actor);
        abort_unless(Schema::hasTable('public_customer_catalog_access'), 503, 'Aplica la migración de acceso al catálogo antes de registrar clientes.');
        $data = Validator::make($input, [
            'request_id' => ['required', 'uuid'], 'catalog_enabled' => ['required', 'boolean'],
            'expected_version' => [$id ? 'required' : 'nullable', 'string', 'size:64'],
            'name' => ['required', 'string', 'max:255'], 'phone' => ['required', 'string', 'max:100'],
            'email' => [\Illuminate\Validation\Rule::requiredIf(($input['catalog_enabled'] ?? false) == 1), 'nullable', 'email', 'max:255'],
            'address' => ['nullable', 'string', 'max:255'], 'active' => ['required', 'boolean'],
            'client_type_id' => ['required', 'integer', 'exists:client_types,id'],
        ])->setCustomMessages(\App\Support\SpanishValidation::messages())
            ->setAttributeNames(\App\Support\SpanishValidation::attributes() + ['email' => 'correo de la cuenta', 'catalog_enabled' => 'habilitación del catálogo', 'expected_version' => 'versión del cliente'])->validate();
        if (! empty($data['email'])) {
            $data['email'] = mb_strtolower(trim($data['email']));
        }

        return app(IdempotencyService::class)->run($actor->id, $data['request_id'], 'catalog:customer:'.($id ?? 'new'), $data, function () use ($actor, $data, $id) {
            // Match POS lock order; serialize grants across administrators as well.
            DB::table('client_types')->orderBy('id')->lockForUpdate()->get(['id']);
            if ($id) {
                $client = DB::table('clients')->where('id', $id)->lockForUpdate()->first();
                abort_unless($client, 404);
                abort_unless(hash_equals($this->version($client), $data['expected_version']), 409, 'El cliente cambió. Recarga antes de guardar.');
            }
            if ($data['catalog_enabled']) {
                $duplicate = DB::table('clients')->when($id, fn ($q) => $q->where('id', '!=', $id))
                    ->whereRaw('LOWER(TRIM(email)) = ?', [$data['email']])->exists();
                \App\Services\Inventory\InventoryData::assert(! $duplicate, 'Ya existe un cliente con este correo. Edita su registro.');
            }
            $result = app(PosCustomerService::class)->save($actor, $data, $id);
            if ($data['catalog_enabled']) {
                DB::table('public_customer_catalog_access')->updateOrInsert(['client_id' => $result['id']], [
                    'client_type_id' => $data['client_type_id'], 'email_hash' => $this->emailHash($data['email']),
                    'granted_by' => $actor->id, 'created_at' => now(), 'updated_at' => now(),
                ]);
            } else {
                DB::table('public_customer_catalog_access')->where('client_id', $result['id'])->delete();
            }
            app(AuditService::class)->record($actor->id, 'customer_catalog_access_saved', 'client', $result['id'], ['enabled' => (bool) $data['catalog_enabled'], 'client_type_id' => (int) $data['client_type_id']]);

            return $result;
        });
    }
}
