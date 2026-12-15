<?php

namespace App\Services\PublicCatalog;

use App\Models\PublicRequestFamilyAccess;
use App\Models\User;
use App\Services\Inventory\AuditService;
use App\Services\Inventory\InventoryAccess;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

/** Request-scoped catalog grants. Never changes the public publication flags. */
class RequestCatalogAccess
{
    public const EDITABLE = ['received', 'under_review', 'pending_information', 'confirmed', 'preparing', 'ready'];

    public function available(): bool
    {
        return Schema::hasTable('public_request_family_access');
    }

    public function editable(object $request): bool
    {
        return ! $request->draft_id && in_array($request->status, self::EDITABLE, true);
    }

    private function accountHash(string $email): string
    {
        return hash_hmac('sha256', 'request-family-account:'.mb_strtolower(trim($email)), config('app.key'));
    }

    public function familyIds(?object $request): array
    {
        if (! $request || ! $this->available() || ! $this->editable($request)) {
            return [];
        }

        return PublicRequestFamilyAccess::query()->join('product_families as family', 'family.id', '=', 'public_request_family_access.family_id')
            ->where('request_id', $request->id)->where('family.active', true)->pluck('family_id')->map(fn ($id) => (int) $id)->all();
    }

    public function privatePresentations(?object $request): \Illuminate\Database\Query\Builder
    {
        $families = $this->familyIds($request);
        $hidden = array_values(array_diff(app(\App\Services\Website\WebsiteSettings::class)->read()['configuration']['hidden_family_ids'], $families));

        return DB::table('product_presentations as grant_p')
            ->join('products as grant_root', 'grant_root.id', '=', 'grant_p.product_id')
            ->join('products as grant_stock', 'grant_stock.id', '=', 'grant_p.inventory_product_id')
            ->where('grant_p.is_active', true)->whereNull('grant_root.catalog_parent_id')
            ->where('grant_root.active', true)->where('grant_root.is_sellable', true)->where('grant_root.tracks_individual_assets', false)
            ->where('grant_stock.active', true)->where('grant_stock.is_sellable', true)->where('grant_stock.tracks_individual_assets', false)
            ->where(function ($query) use ($families) {
                $members = fn () => DB::table('product_family_product')->whereIn('family_id', $families)->select('product_id');
                $query->whereIn('grant_root.id', $members())->orWhereIn('grant_stock.id', $members());
            })
            ->whereNotIn('grant_root.id', DB::table('product_family_product')->whereIn('family_id', $hidden)->select('product_id'))
            ->whereNotIn('grant_stock.id', DB::table('product_family_product')->whereIn('family_id', $hidden)->select('product_id'));
    }

    private function accountQuery(User $user)
    {
        return DB::table('public_catalog_requests as request')
            ->join('public_request_family_access as access', 'access.request_id', '=', 'request.id')
            ->join('product_families as family', 'family.id', '=', 'access.family_id')
            ->where('access.account_email_hash', $this->accountHash($user->email))
            ->where('family.active', true)->whereNull('request.draft_id')->whereIn('request.status', self::EDITABLE);
    }

    public function accountRequests(?User $user): \Illuminate\Support\Collection
    {
        if (! $user?->email_verified_at || $user->status !== 'active' || ! filter_var($user->email, FILTER_VALIDATE_EMAIL) || ! $this->available()) {
            return collect();
        }

        return $this->accountQuery($user)->select('request.id', 'request.reference')->distinct()->orderByDesc('request.id')->get();
    }

    public function accountRequest(?User $user, int $id): object
    {
        abort_unless($user?->email_verified_at && $user->status === 'active' && filter_var($user->email, FILTER_VALIDATE_EMAIL) && $this->available(), 404);
        abort_unless($this->accountQuery($user)->where('request.id', $id)->exists(), 404);

        return DB::table('public_catalog_requests')->where('id', $id)->firstOrFail();
    }

    public function configuration(User $actor, int $id): array
    {
        app(InventoryAccess::class)->authorize($actor, 'settings.manage');
        abort_unless($this->available(), 503, 'Falta instalar la actualización de acceso al catálogo.');
        $request = DB::table('public_catalog_requests')->where('id', $id)->firstOrFail();
        $customer = json_decode(Crypt::decryptString($request->customer), true);

        return ['revision' => (int) $request->revision, 'editable' => $this->editable($request),
            'family_ids' => PublicRequestFamilyAccess::where('request_id', $id)->pluck('family_id')->map(fn ($family) => (int) $family)->all(),
            'families' => DB::table('product_families')->where('active', true)->orderBy('name')->get(['id', 'name']),
            'account_available' => (bool) filter_var($customer['email'] ?? '', FILTER_VALIDATE_EMAIL)];
    }

    public function save(User $actor, int $id, array $input): array
    {
        app(InventoryAccess::class)->authorize($actor, 'settings.manage');
        abort_unless($this->available(), 503, 'Falta instalar la actualización de acceso al catálogo.');
        $data = Validator::make($input, [
            'revision' => ['required', 'integer', 'min:0'], 'family_ids' => ['present', 'array', 'max:500'],
            'family_ids.*' => ['integer', 'distinct', 'exists:product_families,id'],
        ])->setCustomMessages(\App\Support\SpanishValidation::messages())->setAttributeNames(['revision' => 'revisión', 'family_ids' => 'familias'])->validate();
        DB::transaction(function () use ($actor, $id, $data) {
            $request = DB::table('public_catalog_requests')->where('id', $id)->lockForUpdate()->firstOrFail();
            abort_unless($this->editable($request), 409, 'La solicitud ya no permite cambiar su catálogo.');
            abort_unless((int) $request->revision === (int) $data['revision'], 409, 'La solicitud cambió. Recarga antes de guardar.');
            $selected = array_map('intval', $data['family_ids']);
            abort_unless(DB::table('product_families')->whereIn('id', $selected)->where('active', true)->count() === count($selected), 422, 'Selecciona únicamente familias activas.');
            $previous = PublicRequestFamilyAccess::where('request_id', $id)->pluck('family_id')->all();
            $customer = json_decode(Crypt::decryptString($request->customer), true);
            $email = $customer['email'] ?? '';
            $accountHash = filter_var($email, FILTER_VALIDATE_EMAIL) ? $this->accountHash($email) : null;
            PublicRequestFamilyAccess::where('request_id', $id)->delete();
            foreach ($selected as $family) {
                DB::table('public_request_family_access')->insert(['request_id' => $id, 'family_id' => $family, 'account_email_hash' => $accountHash,
                    'granted_by' => $actor->id, 'created_at' => now(), 'updated_at' => now()]);
            }
            DB::table('public_catalog_requests')->where('id', $id)->update(['revision' => $request->revision + 1, 'updated_at' => now()]);
            app(AuditService::class)->record($actor->id, 'public_request_catalog_families_updated', 'public_catalog_request', $id, ['family_ids' => $selected], ['family_ids' => $previous]);
        });

        return $this->configuration($actor, $id);
    }
}
