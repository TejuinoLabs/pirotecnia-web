<?php

namespace App\Services\Packages;

use App\Models\Package;
use App\Models\PackageVersion;
use App\Models\User;
use App\Models\WebsiteCommercialProfile;
use App\Services\Authorization\AuthorizationService;
use App\Services\Commercial\Fixed;
use App\Services\Inventory\AuditService;
use App\Services\Inventory\IdempotencyService;
use App\Services\Inventory\InventoryAccess;
use App\Services\Inventory\InventoryData as Data;
use App\Services\Inventory\PackageRequirementService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Validator;

final class PackageEditions
{
    private ?bool $available = null;

    public function available(): bool
    {
        return $this->available ??= Schema::hasTable('package_versions');
    }

    public function authorize(User $actor): void
    {
        app(InventoryAccess::class)->authorize($actor, 'packages.manage');
        abort_unless($this->available(), 503, 'Actualiza el esquema de paquetes.');
    }

    public function show(User $actor, int $id): array
    {
        $this->authorize($actor);
        $p = Package::findOrFail($id);
        $versions = PackageVersion::where('package_id', $id)->orderByDesc('number')->get();
        $draft = $versions->firstWhere('status', 'draft');
        $current = $versions->firstWhere('id', $p->current_version_id);
        $content = $draft?->content ?? $current?->content ?? app(PackageConfiguration::class)->adopt($p);
        $profile = WebsiteCommercialProfile::where('package_id', $id)->first();
        $events = DB::table('event_package')->where('package_id', $id)->whereNull('contract_snapshot')->count();
        $ids = [];
        foreach ($content['requirements'] as $r) {
            if (! empty($r['product_id'])) {
                $ids[] = $r['product_id'];
            }foreach ($r['references'] ?? [] as $ref) {
                $ids[] = $ref['product_id'];
            }
        }
        $products = \App\Models\Product::whereIn('id', array_unique($ids))->get();
        $presentations = \App\Models\ProductPresentation::whereIn('inventory_product_id', $products->pluck('id'))->get()->groupBy('inventory_product_id');
        $catalog = $products->map(fn ($p) => ['id' => $p->id, 'name' => $p->display_name, 'sku' => $p->sku, 'unit' => $p->unit, 'presentations' => ($presentations[$p->id] ?? collect())->map(fn ($v) => ['id' => $v->id, 'name' => $v->name])->all()])->all();

        return ['kit_templates' => DB::table('event_kit_templates')->where('active', true)->orderBy('name')->get(['id', 'name', 'version'])->toArray(), 'web_url' => route('packages.edit', $id), 'catalog' => $catalog, 'package' => ['id' => $p->id, 'name' => $p->name, 'status' => $p->status, 'kind' => $p->package_kind, 'current_version_id' => $p->current_version_id],
            'draft' => $draft?->only(['id', 'number', 'revision', 'based_on_id']), 'content' => app(PackageConfiguration::class)->editable($content),
            'versions' => $versions->map(fn ($v) => $v->only(['id', 'number', 'status', 'revision', 'created_by', 'published_by', 'created_at', 'published_at', 'based_on_id']))->all(),
            'legacy_observations_pending' => $events, 'media_url' => route('organizer.admin.profile', ['kind' => 'package', 'subject' => $id]),
            'public_preview_url' => url('/inventory/operations/packages/'.$id.'/configuration/preview'),
            'allowed_actions' => ['save' => true, 'publish' => true, 'public_publish' => app(AuthorizationService::class)->allows($actor, 'website.publish'), 'duplicate' => true, 'archive' => true]];
    }

    public function save(User $actor, ?int $id, array $input): array
    {
        $this->authorize($actor);
        $v = Validator::make($input, ['request_id' => 'required|uuid', 'expected_revision' => 'required|integer|min:0', 'content' => 'required|array'])->validate();
        $content = app(PackageConfiguration::class)->normalize($v['content']);

        return app(IdempotencyService::class)->run($actor->id, $v['request_id'], 'package-draft:'.($id ?? 'new'), $v, function () use ($actor, $id, $v, $content) {
            $p = $id ? Package::whereKey($id)->lockForUpdate()->firstOrFail() : Package::forceCreate(['name' => $content['commercial']['name'], 'description' => $content['commercial']['description'] ?? null, 'price' => '0.00', 'status' => 'draft']);
            $draft = PackageVersion::where('package_id', $p->id)->where('status', 'draft')->lockForUpdate()->first();
            abort_unless((int) ($draft?->revision ?? 0) === $v['expected_revision'], 409, 'Otro usuario cambió el borrador. Recarga y compara tus cambios.');
            if (! $draft) {
                $draft = new PackageVersion(['package_id' => $p->id, 'number' => (int) PackageVersion::where('package_id', $p->id)->max('number') + 1, 'status' => 'draft', 'based_on_id' => $p->current_version_id, 'created_by' => $actor->id, 'revision' => 0]);
            }
            $draft->content = $content + ['provenance' => $draft->content['provenance'] ?? ($p->current_version_id ? 'new_version' : 'configuration_observed_at_adoption')];
            $draft->revision++;
            $draft->save();
            app(AuditService::class)->record($actor->id, 'package_draft_saved', 'package', $p->id, ['version_id' => $draft->id, 'revision' => $draft->revision]);

            return $this->show($actor, $p->id);
        }, conflictStatus: 409);
    }

    public function publish(User $actor, int $id, array $input, bool $syncPublicProfile = true): array
    {
        $this->authorize($actor);
        $v = Validator::make($input, ['request_id' => 'required|uuid', 'expected_revision' => 'required|integer|min:1', 'rights_confirmed' => 'sometimes|boolean', 'preserve_legacy_observation' => 'sometimes|boolean'])->validate();

        if (! $syncPublicProfile) {
            $v['sync_public_profile'] = false;
        }

        return app(IdempotencyService::class)->run($actor->id, $v['request_id'], 'package-publish:'.$id, $v, function () use ($actor, $id, $v, $syncPublicProfile) {
            $p = Package::whereKey($id)->lockForUpdate()->firstOrFail();
            $draft = PackageVersion::where('package_id', $id)->where('status', 'draft')->lockForUpdate()->first();
            abort_unless($draft, 409, 'El borrador ya no está disponible. Revisa la versión publicada antes de continuar.');
            abort_unless($draft->revision === $v['expected_revision'], 409, 'El borrador cambió. Revisa su última versión.');
            $content = $draft->content;
            $c = $content['commercial'];
            $content['reference_snapshots'] = [];
            $references = collect($content['requirements'])->flatMap(fn ($r) => $r['references'] ?? []);
            $referenceProducts = \App\Models\Product::whereIn('id', $references->pluck('product_id')->unique())->get()->keyBy('id');
            $referencePresentations = \App\Models\ProductPresentation::whereIn('id', $references->pluck('presentation_id')->filter()->unique())->get()->keyBy('id');
            foreach ($content['requirements'] as $r) {
                foreach ($r['references'] ?? [] as $ref) {
                    $product = $referenceProducts[$ref['product_id']];
                    $presentation = $referencePresentations[$ref['presentation_id'] ?? null] ?? null;
                    $content['reference_snapshots'][$r['key']][] = array_merge($ref, ['name' => $product->display_name, 'sku' => $product->sku, 'unit' => $product->unit, 'presentation' => $presentation?->name]);
                }
            }
            $draft->content = $content;
            abort_unless((int) ($draft->based_on_id ?? 0) === (int) ($p->current_version_id ?? 0), 409, 'Se publicó otra versión mientras editabas. Compara la vigente y confirma la base del borrador.');
            abort_unless(filled($c['summary'] ?? null) && filled($c['description'] ?? null), 422, 'Completa la descripción corta y completa antes de publicar.');
            abort_if(in_array($c['price_mode'], ['fixed', 'from']) && ($c['price_cents'] ?? 0) <= 0, 422, 'Configura el precio o selecciona cotización individual.');
            abort_if($content['kind'] !== 'custom' && ! count($content['requirements']), 422, 'Agrega los requerimientos del servicio o elige personalizado.');
            $profile = WebsiteCommercialProfile::where('package_id', $id)->lockForUpdate()->first();
            if ($syncPublicProfile && ($c['public_visible'] || $profile?->status === 'published')) {
                app(AuthorizationService::class)->authorize($actor, 'website.packages.manage');
                app(AuthorizationService::class)->authorize($actor, 'website.publish');
                abort_unless(! empty($v['rights_confirmed']), 422, 'Confirma los derechos del contenido comercial.');
            }
            foreach (collect($content['options'])->where('kind', 'variant')->groupBy('group') as $group) {
                abort_if($group->contains(fn ($o) => $o['required']) && ! $group->contains(fn ($o) => $o['active']), 422, 'Cada grupo obligatorio necesita una variante disponible.');
            }
            abort_if(collect($content['options'])->contains(fn ($o) => $o['kind'] === 'addon' && $o['required'] && ! $o['active']), 422, 'Un complemento obligatorio no puede estar inactivo.');
            if ($syncPublicProfile && $c['public_visible']) {
                abort_unless($profile && $profile->media()->whereNotNull('admin_media_id')->exists(), 422, 'Agrega una fotografía autorizada desde el gestor multimedia antes de publicar en la landing.');
            }
            if (! $syncPublicProfile && $profile?->status === 'published' && $profile->package_projection === null) {
                $profile->package_projection = app(PackagePublicContent::class)->project($profile);
                $profile->revision++;
                $profile->save();
            }
            app(PackageContracts::class)->preserveLegacyObservations($p, $actor, (bool) ($v['preserve_legacy_observation'] ?? false));
            // New version rows are never substituted for requirements already referenced by an event.
            DB::table('package_requirements')->where('package_id', $id)->whereNotNull('package_version_id')->where('active', true)->update(['active' => false, 'updated_at' => now()]);
            foreach ($content['requirements'] as $order => $r) {
                $metadata = ['definition_key' => $r['key'], 'option_key' => $r['option_key'] ?? null, 'references' => $content['reference_snapshots'][$r['key']] ?? ($r['references'] ?? []), 'notes' => $r['notes'] ?? null, 'kit_template_id' => $r['kit_template_id'] ?? null];
                $specificProduct = ! empty($r['product_id']) ? DB::table('products')->find($r['product_id']) : null;
                $requiresValidation = in_array($r['type'], ['generic', 'custom']) || ($specificProduct && mb_strtolower(trim($r['unit'] ?? '')) !== mb_strtolower(trim($specificProduct->unit)));
                $row = Data::insert('package_requirements', ['package_id' => $id, 'package_version_id' => $draft->id, 'requirement_type' => $r['type'], 'label' => $r['label'], 'description' => $r['description'] ?? null, 'product_id' => $r['product_id'] ?? null, 'presentation_id' => $r['presentation_id'] ?? null, 'profile_id' => $r['profile_id'] ?? null, 'category_id' => $r['category_id'] ?? null, 'quantity' => $r['quantity'] ?? '0.000', 'commercial_quantity' => $r['quantity'] ?? null, 'commercial_unit' => $r['unit'] ?? null, 'requires_validation' => (bool) $requiresValidation, 'allow_substitution' => $r['allow_substitution'] ?? false, 'sort_order' => $order, 'active' => true, 'metadata' => $metadata]);
                app(PackageRequirementService::class)->saveConstraints('package_requirement', $row, $r['constraints'] ?? []);
            }
            $draft->status = 'published';
            $draft->published_by = $actor->id;
            $draft->published_at = now();
            $draft->save();
            $p->fill(['name' => $c['name'], 'description' => $c['description'], 'duration' => $c['duration'] ?? null, 'price' => isset($c['price_cents']) ? Fixed::money($c['price_cents']) : '0.00', 'status' => 'active']);
            $p->forceFill(['package_kind' => $content['kind'], 'current_version_id' => $draft->id])->save();
            if ($syncPublicProfile && ($c['public_visible'] || $profile)) {
                $profile ??= new WebsiteCommercialProfile(['package_id' => $id]);
                $profile->fill([...(Schema::hasColumn('website_commercial_profiles', 'package_projection') ? ['package_projection' => null] : []), 'name' => $c['name'], 'summary' => $c['summary'], 'description' => $c['description'], 'commercial_terms' => $c['terms'] ?? null, 'visual_category' => $c['category'] ?? null, 'price_cents' => $c['price_cents'], 'price_mode' => $c['price_mode'], 'show_price' => in_array($c['price_mode'], ['fixed', 'from']), 'sort_order' => $c['sort_order'], 'status' => $c['public_visible'] ? 'published' : 'hidden', 'updated_by' => $actor->id, 'revision' => (int) ($profile->revision ?? 0) + 1, 'slug' => \Illuminate\Support\Str::slug($c['name']) ?: 'paquete-'.$id]);
                $profile->save();
            }
            app(AuditService::class)->record($actor->id, 'package_version_published', 'package', $id, ['version_id' => $draft->id, 'number' => $draft->number, 'public' => $c['public_visible']]);

            return $this->show($actor, $id);
        }, conflictStatus: 409);
    }

    public function rebase(User $actor, int $id, array $input): array
    {
        $this->authorize($actor);
        $v = Validator::make($input, ['request_id' => 'required|uuid', 'expected_revision' => 'required|integer|min:1', 'expected_current_version_id' => 'required|integer', 'reason' => 'required|string|max:2000'])->validate();

        return app(IdempotencyService::class)->run($actor->id, $v['request_id'], 'package-rebase:'.$id, $v, function () use ($actor, $id, $v) {
            $p = Package::whereKey($id)->lockForUpdate()->firstOrFail();
            $draft = PackageVersion::where('package_id', $id)->where('status', 'draft')->lockForUpdate()->first();
            abort_unless($draft, 409, 'El borrador ya no está disponible. Revisa la versión publicada antes de continuar.');
            abort_unless($p->current_version_id === $v['expected_current_version_id'] && $draft->revision === $v['expected_revision'], 409, 'La versión o el borrador cambiaron. Actualiza y compara nuevamente.');
            $before = $draft->based_on_id;
            $draft->based_on_id = $p->current_version_id;
            $draft->revision++;
            $draft->save();
            app(AuditService::class)->record($actor->id, 'package_draft_rebased', 'package', $id, ['version_id' => $draft->id, 'based_on_id' => $draft->based_on_id, 'reason' => $v['reason']], ['based_on_id' => $before]);

            return $this->show($actor, $id);
        }, conflictStatus: 409);
    }

    public function duplicate(User $actor, int $id, array $input): array
    {
        $this->authorize($actor);
        $s = $this->show($actor, $id);
        $s['content']['commercial']['name'] .= ' · copia';
        $s['content']['commercial']['public_visible'] = false;

        return $this->save($actor, null, ['request_id' => $input['request_id'] ?? null, 'expected_revision' => 0, 'content' => $s['content']]);
    }

    public function archive(User $actor, int $id, array $input): array
    {
        $this->authorize($actor);
        $v = Validator::make($input, ['request_id' => 'required|uuid', 'state' => 'required|in:inactive,archived', 'reason' => 'required|string|max:2000'])->validate();

        return app(IdempotencyService::class)->run($actor->id, $v['request_id'], 'package-state:'.$id, $v, function () use ($actor, $id, $v) {
            Package::whereKey($id)->lockForUpdate()->firstOrFail();
            $profile = WebsiteCommercialProfile::where('package_id', $id)->first();
            if ($profile?->status === 'published') {
                app(AuthorizationService::class)->authorize($actor, 'website.publish');
            }
            DB::table('packages')->where('id', $id)->update(['status' => $v['state'], 'updated_at' => now()]);
            $profile?->update(['status' => 'hidden', 'revision' => $profile->revision + 1]);
            app(AuditService::class)->record($actor->id, 'package_'.$v['state'], 'package', $id, ['reason' => $v['reason']]);

            return $this->show($actor, $id);
        }, conflictStatus: 409);
    }
}
