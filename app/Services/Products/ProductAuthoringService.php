<?php

namespace App\Services\Products;

use App\Models\Product;
use App\Models\User;
use App\Services\Cashier\PosPriceService;
use App\Services\Inventory\AuditService;
use App\Services\Inventory\IdempotencyService;
use App\Services\Inventory\InventoryAccess;
use App\Services\Inventory\InventoryData as Data;
use App\Services\Inventory\ProductCatalogService;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;
use Ramsey\Uuid\Uuid;

/** Working copies never participate in operational price, search or stock queries. */
class ProductAuthoringService
{
    public const FIELDS = [
        'general' => ['name', 'sku', 'description', 'product_role_id', 'unit', 'caliber', 'image_url'],
        'classification' => ['category_id', 'effects', 'colors', 'family_ids', 'sales_group'],
        'inventory' => ['tracks_inventory', 'minimum_stock', 'inventory_pack_size', 'open_unit_name', 'is_consumable', 'is_returnable'],
        'advanced' => ['active', 'is_sellable', 'is_event_usable', 'tracks_individual_assets', 'requires_document_review', 'legacy_equipment_id', 'reference_value', 'purchase_cost', 'price_package', 'price_wholesale_package', 'price_distributor', 'units_package', 'units_wholesale_package', 'units_distributor', 'attributes'],
    ];

    public function permit(User $actor): void
    {
        app(InventoryAccess::class)->authorize($actor, 'products.manage');
    }

    public function context(User $actor): array
    {
        $this->permit($actor);
        $roles = DB::table('product_attribute_roles')->get()->groupBy('attribute_definition_id');

        return ['content_enabled' => app(ProductContentService::class)->available(),
            'can_publish_content' => app(\App\Services\Authorization\AuthorizationService::class)->allows($actor, 'website.publish'),
            'can_media_library' => app(\App\Services\Authorization\AuthorizationService::class)->allows($actor, 'website.media.manage') || app(\App\Services\Authorization\AuthorizationService::class)->allows($actor, 'settings.manage'),
            'event_types' => DB::table('event_types')->orderBy('name')->get(['id', 'name']),
            'roles' => DB::table('product_roles')->orderBy('name')->get(['id', 'name']),
            'types' => DB::table('client_types')->orderBy('name')->get(['id', 'name']),
            'families' => DB::table('product_families')->orderBy('name')->get(['id', 'name', 'active']),
            'categories' => DB::table('categories')->orderBy('name')->get(['id', 'name']),
            'effects' => DB::table('effects')->orderBy('name')->get(['id', 'name']), 'colors' => DB::table('colors')->orderBy('name')->get(['id', 'name']),
            'attributes' => DB::table('attribute_definitions')->where('active', true)->get()->map(fn ($d) => (array) $d + ['role_ids' => ($roles[$d->id] ?? collect())->pluck('product_role_id')->all()]),
            'can_regulated' => app(InventoryAccess::class)->allows($actor, 'inventory.capture.regulated'),
            'can_inventory' => app(InventoryAccess::class)->allows($actor, 'inventory.view'),
            'can_prices' => app(InventoryAccess::class)->allows($actor, 'prices.view'),
            'can_rules' => app(InventoryAccess::class)->allows($actor, 'rules.manage')];
    }

    public function project(User $actor, int $id): array
    {
        $this->permit($actor);
        $p = Product::findOrFail($id);
        if ($p->catalog_parent_id) {
            return $this->project($actor, (int) $p->catalog_parent_id);
        }
        $source = app(ProductCatalogService::class)->show($id);
        $source['name'] = $p->catalog_name ?: $p->name;
        $source['image_url'] = $p->image_url;
        $search = app(ProductSearchCatalog::class)->show($actor, $id);
        $sections = [];
        foreach (self::FIELDS as $section => $fields) {
            $sections[$section] = collect($source)->only($fields)->all();
        }
        $sections['classification']['family_ids'] = $search['family_ids'];
        $sections['search'] = collect($search)->only(['aliases', 'keywords'])->all();
        $sections['presentations'] = app(ProductPresentationCatalog::class)->rows($actor, $id)['presentations'];
        $sections['prices'] = [];
        $types = DB::table('client_types')->orderBy('id')->get(['id', 'name']);
        if (app(InventoryAccess::class)->allows($actor, 'prices.view')) {
            $prices = DB::table('price_list_items')->whereIn('product_presentetion_id', array_column($sections['presentations'], 'id'))->whereNotNull('client_type_id')->get()->keyBy(fn ($r) => $r->product_presentetion_id.':'.$r->client_type_id);
            foreach ($sections['presentations'] as $presentation) {
                foreach ($types as $type) {
                    $row = $prices[$presentation['id'].':'.$type->id] ?? null;
                    $value = $row ? \App\Services\Commercial\Fixed::money((int) $row->price) : null;
                    $sections['prices'][] = ['presentation_id' => $presentation['id'], 'presentation_name' => $presentation['name'], 'client_type_id' => $type->id, 'client_type_name' => $type->name, 'price' => $value, 'expected_price' => $value];
                }
            }
        }

        $media = app(\App\Services\Admin\AdminMediaService::class);
        $photo = $media->productPhotoSources([$p])[$id] ?? null;
        $sections = array_merge($sections, app(ProductContentService::class)->sections($p));

        return ['product_id' => $id, 'default_reference' => Product::findOrFail($id)->sku ?: DB::table('product_csv_variants')->where('product_id', $id)->value('reference'), 'sections' => $sections, 'versions' => array_map(fn ($s) => $this->hash($s), $sections), 'preview_url' => $media->present($photo)];
    }

    private function hash(array $data): string
    {
        return hash('sha256', json_encode($data, JSON_THROW_ON_ERROR));
    }

    public function drafts(User $actor, ?int $product): array
    {
        $this->permit($actor);

        return DB::table('product_authoring_drafts')->where('owner_id', $actor->id)->where('status', 'open')->where('product_id', $product)->latest('id')->get()->map(fn ($d) => $this->draft($actor, $d->uuid))->all();
    }

    public function draft(User $actor, string $uuid): array
    {
        $this->permit($actor);
        $d = DB::table('product_authoring_drafts')->where('uuid', $uuid)->where('owner_id', $actor->id)->first();
        abort_unless($d, 404);

        $payload = json_decode(Crypt::decryptString($d->payload), true, flags: JSON_THROW_ON_ERROR);

        return ['preview_url' => is_string($payload['general']['image_url'] ?? null) ? app(\App\Services\Admin\AdminMediaService::class)->present($payload['general']['image_url']) : null, 'uuid' => $d->uuid, 'product_id' => $d->product_id, 'status' => $d->status, 'revision' => $d->revision, 'step' => $d->step, 'payload' => $payload, 'updated_at' => $d->updated_at];
    }

    public function saveDraft(User $actor, string $uuid, array $input): array
    {
        $this->permit($actor);
        $v = Validator::make($input, ['request_id' => ['required', 'uuid'], 'revision' => ['required', 'integer', 'min:0'], 'product_id' => ['nullable', 'integer', 'exists:products,id'], 'step' => ['required', 'integer', 'between:1,4'], 'payload' => ['present', 'array']])->validate();
        Data::assert(strlen(json_encode($v['payload'])) <= 250000, 'El borrador excede el tamaño permitido.');

        $result = app(IdempotencyService::class)->run($actor->id, $v['request_id'], 'product:draft:'.$uuid, $v, function () use ($actor, $uuid, $v) {
            $old = DB::table('product_authoring_drafts')->where('uuid', $uuid)->lockForUpdate()->first();
            abort_if($old && $old->owner_id !== $actor->id, 404);
            Data::assert(! $old || ($old->status === 'open' && (int) $old->revision === $v['revision'] && $old->product_id === ($v['product_id'] ?? null)), 'El borrador cambió en otra sesión. Recupera su versión actual.', 'PRODUCT_DRAFT_CONFLICT');
            Data::assert($old || $v['revision'] === 0, 'El borrador no existe.');
            $mediaId = null;
            $image = $v['payload']['general']['image_url'] ?? null;
            if (is_string($image) && preg_match('~/admin/media/([a-f0-9-]{36})(?:\?|$)~i', $image, $match)) {
                $media = DB::table('admin_media')->where('id', $match[1])->lockForUpdate()->first();
                Data::assert($media && $media->kind === 'image', 'La fotografía ya no está disponible. Vuelve a cargarla.');
                $mediaId = $match[1];
            }
            $values = ['step' => $v['step'], 'payload' => Crypt::encryptString(json_encode($v['payload'], JSON_THROW_ON_ERROR)), 'revision' => $v['revision'] + 1];
            if ($old) {
                Data::update('product_authoring_drafts', $old->id, $values);
            } else {
                Data::insert('product_authoring_drafts', $values + ['uuid' => $uuid, 'owner_id' => $actor->id, 'product_id' => $v['product_id'] ?? null]);
            }

            $draftId = DB::table('product_authoring_drafts')->where('uuid', $uuid)->value('id');
            DB::table('product_authoring_media')->where('draft_id', $draftId)->delete();
            $ids = collect($v['payload']['multimedia']['items'] ?? [])->pluck('admin_media_id')->filter()->push($mediaId)->filter()->unique()->values();
            Data::assert($ids->count() <= 60, 'El borrador admite hasta 60 fotografías.');
            foreach ($ids as $id) {
                Data::assert(DB::table('admin_media')->where('id', $id)->where('kind', 'image')->exists(), 'Una fotografía del borrador dejó de estar disponible.');
                DB::table('product_authoring_media')->insert(['draft_id' => $draftId, 'media_id' => $id]);
            }

            return ['snapshot' => Crypt::encryptString(json_encode($this->draft($actor, $uuid), JSON_THROW_ON_ERROR))];
        });

        return json_decode(Crypt::decryptString($result['snapshot']), true, flags: JSON_THROW_ON_ERROR);
    }

    public function validateSection(User $actor, string $section, array $data, ?int $product = null): array
    {
        $this->permit($actor);
        abort_unless(in_array($section, array_merge(array_keys(self::FIELDS), ['search', 'presentations', 'prices']), true), 404);
        $rules = match ($section) {
            'general' => ['name' => ['required', 'string', 'max:255'], 'product_role_id' => ['required', 'integer', 'exists:product_roles,id'], 'unit' => ['required', 'string', 'max:100'], 'sku' => ['nullable', 'string', 'max:255'], 'description' => ['nullable', 'string'], 'caliber' => ['nullable', 'string', 'max:100'], 'image_url' => ['nullable', 'url:http,https', 'max:4096']],
            'presentations' => ['rows' => ['present', 'array', 'max:50'], 'rows.*.name' => ['required', 'string', 'max:255'], 'rows.*.sku' => ['nullable', 'string', 'max:255', 'distinct'], 'rows.*.unit' => ['required', 'string', 'max:100'], 'rows.*.is_active' => ['required', 'boolean']],
            'search' => ['aliases' => ['present', 'array', 'max:100'], 'aliases.*' => ['string', 'max:255'], 'keywords' => ['present', 'array', 'max:100'], 'keywords.*' => ['string', 'max:255']],
            default => [],
        };
        Validator::make($data, $rules)->validate();
        if (isset(self::FIELDS[$section])) {
            app(ProductCatalogService::class)->validatePayload(collect($data)->only(self::FIELDS[$section])->all(), $product, true);
        }

        return ['valid' => true];
    }

    private function productFields(User $actor, int $id, string $section, array $data): void
    {
        $fields = collect($data)->only(self::FIELDS[$section])->all();
        if (array_key_exists('requires_document_review', $fields) && ! $fields['requires_document_review'] && Product::findOrFail($id)->requires_document_review) {
            app(\App\Services\Authorization\AuthorizationService::class)->authorize($actor, 'inventory.capture.regulated');
        }
        if ($section === 'general') {
            $this->validateSection($actor, $section, $fields, $id);
            if (array_key_exists('sku', $fields) && DB::table('product_presentations')->where('product_id', $id)->exists()) {
                Data::assert(($fields['sku'] ?? '') === (Product::findOrFail($id)->sku ?? ''), 'Edita la referencia física desde Presentaciones.');
            }
            if (Product::findOrFail($id)->catalog_handle) {
                $fields['catalog_name'] = $fields['name'];
                unset($fields['name']);
            }
        }
        if ($section === 'advanced' && ! empty($fields['active'])) {
            $this->validateSection($actor, 'general', $this->project($actor, $id)['sections']['general'], $id);
        }
        if ($section === 'advanced' && isset($fields['attributes'])) {
            $product = Product::findOrFail($id);
            $previous = app(ProductCatalogService::class)->show($id)['attributes'];
            foreach ($fields['attributes'] as $code => $value) {
                $definition = DB::table('attribute_definitions')->where('code', $code)->first();
                if ($definition && DB::table('product_attribute_roles')->where('attribute_definition_id', $definition->id)->exists()) {
                    Data::assert(DB::table('product_attribute_roles')->where('attribute_definition_id', $definition->id)->where('product_role_id', $product->product_role_id)->exists() || ($previous[$code] ?? null) === $value, 'El atributo '.$code.' no aplica a este tipo de artículo.');
                }
            }
        }
        app(ProductCatalogService::class)->save($fields, $actor->id, $id);
        if ($section === 'classification') {
            $terms = app(ProductSearchCatalog::class)->show($actor, $id);
            app(ProductSearchCatalog::class)->save($actor, $id, array_replace($terms, ['family_ids' => $data['family_ids'] ?? $terms['family_ids']]));
        }
    }

    private function apply(User $actor, int $id, string $section, array $data, string $key): void
    {
        if (in_array($section, ['commercial', 'multimedia'], true)) {
            app(ProductContentService::class)->save($actor, $id, $section, $data);

            return;
        }
        if (isset(self::FIELDS[$section])) {
            $this->productFields($actor, $id, $section, $data);

            return;
        }
        if ($section === 'search') {
            $terms = app(ProductSearchCatalog::class)->show($actor, $id);
            app(ProductSearchCatalog::class)->save($actor, $id, array_replace($terms, collect($data)->only(['aliases', 'keywords'])->all()));
        } elseif ($section === 'presentations') {
            $this->validateSection($actor, $section, $data);
            foreach ($data['rows'] as $row) {
                app(ProductPresentationCatalog::class)->save($actor, $id, $row, isset($row['id']) ? (int) $row['id'] : null);
            }
        } elseif ($section === 'prices') {
            $rows = $data['rows'] ?? [];
            if (! $rows) {
                return;
            }
            app(InventoryAccess::class)->authorize($actor, 'prices.view');
            Data::assert(count($rows) <= 1000, 'Guarda hasta 1000 combinaciones por operación.');
            foreach ($rows as $row) {
                Data::assert(DB::table('product_presentations')->where('id', $row['presentation_id'] ?? 0)->where('product_id', $id)->exists(), 'La presentación no pertenece al producto.');
            }
            foreach (array_chunk($rows, 200) as $i => $batch) {
                app(PresentationPriceMatrix::class)->save($actor, ['request_id' => Uuid::uuid5(Uuid::NAMESPACE_URL, $key.':'.$i)->toString(), 'rows' => $batch]);
            }
        } else {
            abort(404);
        }
    }

    public function saveSection(User $actor, int $id, string $section, array $input): array
    {
        $this->permit($actor);
        $v = Validator::make($input, ['request_id' => ['required', 'uuid'], 'expected_version' => ['required', 'string', 'size:64'], 'data' => ['present', 'array']])->validate();
        Data::assert(strlen(json_encode($v['data'])) <= 250000, 'La sección excede el tamaño permitido.');

        return app(IdempotencyService::class)->run($actor->id, $v['request_id'], 'product:section:'.$id.':'.$section, $v, function () use ($actor, $id, $section, $v) {
            Product::whereKey($id)->lockForUpdate()->firstOrFail();
            $current = $this->project($actor, $id);
            abort_unless($current['product_id'] === $id && isset($current['versions'][$section]), 404);
            Data::assert(hash_equals($current['versions'][$section], $v['expected_version']), 'Esta sección cambió. Recupera la versión actual antes de sobrescribirla.', 'PRODUCT_SECTION_CONFLICT');
            $this->apply($actor, $id, $section, $v['data'], $v['request_id']);

            return $this->project($actor, $id);
        });
    }

    public function publish(User $actor, string $uuid, array $input): array
    {
        $this->permit($actor);
        $v = Validator::make($input, ['request_id' => ['required', 'uuid'], 'revision' => ['required', 'integer', 'min:1']])->validate();

        return app(IdempotencyService::class)->run($actor->id, $v['request_id'], 'product:publish:'.$uuid, $v, function () use ($actor, $uuid, $v) {
            $draft = $this->draft($actor, $uuid);
            if ($draft['status'] === 'published') {
                return $this->project($actor, $draft['product_id']);
            }
            Data::assert($draft['product_id'] === null && $draft['revision'] === $v['revision'], 'El borrador cambió o corresponde a una edición.', 'PRODUCT_DRAFT_CONFLICT');
            $payload = $draft['payload'];
            Data::assert(empty($payload['_attributeDraft']), 'Corrige los atributos que aún contienen información inválida.');
            $this->validateSection($actor, 'general', $payload['general'] ?? []);
            $rows = $payload['presentations'] ?? [];
            $this->validateSection($actor, 'presentations', ['rows' => $rows]);
            Data::assert(count($rows) > 0, 'Agrega una presentación identificada antes de crear el producto.');
            $general = collect($payload['general'])->only(self::FIELDS['general'])->all();
            foreach ($rows as $i => &$row) {
                if (trim((string) ($row['sku'] ?? '')) === '') {
                    $row['sku'] = $i === 0 && ! empty($general['sku'])
                        ? $general['sku']
                        : app(ProductCatalogService::class)->generateSku();
                }
            }
            unset($row);
            Data::assert(empty($general['sku']) || $general['sku'] === $rows[0]['sku'], 'La referencia principal debe coincidir con la primera presentación.');
            $general['sku'] = $rows[0]['sku'];
            $p = app(ProductCatalogService::class)->save($general + ['active' => false, 'is_sellable' => false], $actor->id);
            $id = (int) $p['id'];
            $base = app(PosPriceService::class)->presentation(Product::findOrFail($id));
            $mapping = [];
            foreach ($rows as $i => $row) {
                $existing = $i === 0 ? $base : null;
                $response = app(ProductPresentationCatalog::class)->save($actor, $id, $row, $existing);
                $mapping[$row['key'] ?? (string) $i] = collect($response['presentations'])->firstWhere('sku', $row['sku'])['id'];
            }
            foreach (['classification', 'search', 'inventory', 'advanced'] as $section) {
                if (isset($payload[$section])) {
                    $this->apply($actor, $id, $section, $payload[$section], $v['request_id']);
                }
            }
            $prices = [];
            foreach ($rows as $i => $row) {
                foreach ($row['prices'] ?? [] as $type => $price) {
                    if ($price === null || $price === '') {
                        continue;
                    }
                    $prices[] = ['presentation_id' => $mapping[$row['key'] ?? (string) $i], 'client_type_id' => (int) $type, 'price' => (string) $price, 'expected_price' => null];
                }
            }
            $this->apply($actor, $id, 'prices', ['rows' => $prices], $v['request_id']);
            DB::table('product_authoring_drafts')->where('uuid', $uuid)->update(['product_id' => $id, 'status' => 'published', 'updated_at' => now()]);
            app(AuditService::class)->record($actor->id, 'product_authoring_published', 'product', $id, ['draft_uuid' => $uuid]);

            return $this->project($actor, $id);
        });
    }

    public function history(User $actor, int $id, int $page): array
    {
        $this->permit($actor);
        Product::findOrFail($id);
        $ids = Product::where('id', $id)->orWhere('catalog_parent_id', $id)->pluck('id');
        $presentations = DB::table('product_presentations')->where('product_id', $id)->pluck('id');
        $labels = ['name' => 'Nombre', 'sku' => 'Referencia', 'barcode' => 'Código de barras', 'qr_code' => 'Código QR', 'unit' => 'Unidad', 'description' => 'Descripción', 'price' => 'Precio MXN', 'cost' => 'Costo MXN', 'purchase_cost' => 'Costo de referencia', 'reference_value' => 'Valor de referencia', 'client_type_id' => 'Tipo de cliente', 'product_role_id' => 'Tipo de artículo', 'category_id' => 'Categoría', 'family_ids' => 'Familias', 'aliases' => 'Alias', 'keywords' => 'Palabras clave', 'effects' => 'Efectos', 'colors' => 'Colores', 'attributes' => 'Atributos', 'active' => 'Producto activo', 'is_active' => 'Presentación activa', 'is_sellable' => 'Disponible para venta', 'is_event_usable' => 'Disponible para eventos', 'tracks_inventory' => 'Control de inventario', 'tracks_individual_assets' => 'Identificación individual', 'requires_document_review' => 'Revisión documental', 'is_consumable' => 'Consumible', 'is_returnable' => 'Retornable', 'inventory_pack_size' => 'Unidades por empaque', 'open_unit_name' => 'Unidad suelta', 'minimum_stock' => 'Mínimo de referencia', 'sales_group' => 'Grupo de venta', 'catalog_name' => 'Nombre del catálogo', 'image_url' => 'Fotografía', 'draft_uuid' => 'Borrador de origen'];
        $references = ['family_ids' => DB::table('product_families')->pluck('name', 'id')->all(), 'client_type_id' => DB::table('client_types')->pluck('name', 'id')->all(), 'product_role_id' => DB::table('product_roles')->pluck('name', 'id')->all(), 'category_id' => DB::table('categories')->pluck('name', 'id')->all(), 'effects' => DB::table('effects')->pluck('name', 'id')->all(), 'colors' => DB::table('colors')->pluck('name', 'id')->all()];
        $display = function ($field, $value) use ($references) {
            if ($value === null || $value === '') {
                return 'Sin definir';
            }
            if (isset($references[$field])) {
                if (is_array($value)) {
                    return implode(', ', array_map(fn ($id) => $references[$field][$id] ?? '#'.$id, $value)) ?: 'Sin selección';
                }

                return $references[$field][$value] ?? '#'.$value;
            }
            if (in_array($field, ['active', 'is_active', 'is_sellable', 'is_event_usable', 'tracks_inventory', 'tracks_individual_assets', 'is_consumable', 'is_returnable'], true)) {
                return $value ? 'Sí' : 'No';
            }
            if ($field === 'image_url') {
                return 'Fotografía asociada';
            }
            if (is_array($value)) {
                return json_encode($value, JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
            }

            return (string) $value;
        };

        return DB::table('inventory_audits as a')->leftJoin('users as u', 'u.id', '=', 'a.actor_id')
            ->where(fn ($q) => $q->where(fn ($q) => $q->where('a.entity_type', 'product')->whereIn('a.entity_id', $ids))->orWhere(fn ($q) => $q->where('a.entity_type', 'product_presentation')->whereIn('a.entity_id', $presentations)))
            ->orderByDesc('a.id')->paginate(20, ['a.id', 'a.actor_id', 'u.name as actor_name', 'a.action', 'a.entity_type', 'a.entity_id', 'a.old_values', 'a.new_values', 'a.created_at'], 'page', max(1, $page))
            ->through(function ($row) use ($labels, $display) {
                $old = Data::json($row->old_values);
                $new = Data::json($row->new_values);
                $changes = [];
                foreach ($new as $field => $value) {
                    if (in_array($field, ['product_id', 'inventory_product_id', 'presentation_id', 'catalog_parent_id', 'catalog_handle', 'catalog_archived_at', 'created_at', 'updated_at', 'previous_price'], true)) {
                        continue;
                    }
                    $known = array_key_exists($field, $old);
                    $before = $old[$field] ?? null;
                    if ($field === 'price' && array_key_exists('previous_price', $new)) {
                        $known = true;
                        $before = $new['previous_price'];
                    }
                    if ($known && $before === $value) {
                        continue;
                    }
                    $changes[] = ['label' => $labels[$field] ?? str_replace('_', ' ', $field), 'before' => $known ? $display($field, $before) : 'No registrado', 'after' => $display($field, $value)];
                }
                unset($row->old_values,$row->new_values);
                $row->changes = $changes;

                return $row;
            })->toArray();
    }
}
