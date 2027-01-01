<?php

namespace App\Services\PublicCatalog;

use App\Models\Product;
use App\Models\User;
use App\Services\Cashier\PosAccess as InventoryAccess;
use App\Services\Cashier\PosDraftService;
use App\Services\Cashier\PosPriceService;
use App\Services\Inventory\AuditService;
use App\Services\Inventory\InventoryData as Data;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Validator;

class PublicCatalogService
{
    private const TRANSFER_DEFAULTS = ['enabled' => false, 'bank' => '', 'beneficiary' => '', 'clabe' => '', 'account' => '', 'instructions' => ''];

    public const STATES = ['received', 'under_review', 'pending_information', 'confirmed', 'preparing', 'ready', 'authorized_delivery', 'completed', 'cancelled', 'rejected'];

    public const TRANSITIONS = ['received' => ['under_review', 'rejected', 'cancelled'], 'under_review' => ['pending_information', 'confirmed', 'rejected', 'cancelled'], 'pending_information' => ['under_review', 'rejected', 'cancelled'], 'confirmed' => ['preparing', 'cancelled'], 'preparing' => ['ready', 'cancelled'], 'ready' => ['completed', 'authorized_delivery', 'cancelled'], 'authorized_delivery' => ['completed', 'cancelled']];

    public function settings(): array
    {
        $settings = Data::json(DB::table('public_catalog_settings')->where('id', 1)->value('configuration')) + ['enabled' => false, 'delivery_enabled' => false, 'distance_method' => 'radius', 'ranges' => [], 'minimum_fee' => '0.00', 'rapid_fee' => '120.00', 'scheduled_fee' => '70.00'];
        $settings['bank_transfer'] = array_replace(self::TRANSFER_DEFAULTS, $settings['bank_transfer'] ?? []);

        return $settings;
    }

    /** Only merchant-approved receiving instructions belong in the public projection. */
    public function bankTransferInstructions(): ?array
    {
        $transfer = $this->settings()['bank_transfer'];
        if (! $transfer['enabled'] || ! $transfer['bank'] || ! $transfer['beneficiary'] || (! $transfer['clabe'] && ! $transfer['account'])) {
            return null;
        }

        return array_intersect_key($transfer, array_flip(['bank', 'beneficiary', 'clabe', 'account', 'instructions']));
    }

    public function configure(User $actor, array $input): array
    {
        app(InventoryAccess::class)->authorize($actor, 'settings.manage');
        $data = Validator::make($input, [
            'revision' => ['required', 'integer', 'min:0'], 'enabled' => ['required', 'boolean'], 'delivery_enabled' => ['required', 'boolean'],
            'origin_latitude' => ['required_if:delivery_enabled,true', 'nullable', 'numeric', 'between:-90,90'],
            'origin_longitude' => ['required_if:delivery_enabled,true', 'nullable', 'numeric', 'between:-180,180'],
            'max_km' => ['required_if:delivery_enabled,true', 'nullable', 'numeric', 'gt:0', 'max:1000'],
            'distance_method' => ['required', 'in:radius,road'], 'minimum_fee' => ['required', 'string', 'regex:/^\d{1,9}(?:\.\d{1,2})?$/D'],
            'ranges' => ['present', 'array', 'max:30'], 'ranges.*.up_to_km' => ['required', 'numeric', 'gt:0'], 'ranges.*.fee' => ['required', 'string', 'regex:/^\d{1,9}(?:\.\d{1,2})?$/D'],
            'rapid_fee' => ['sometimes', 'string', 'regex:/^\d{1,9}(?:\.\d{1,2})?$/D'], 'scheduled_fee' => ['sometimes', 'string', 'regex:/^\d{1,9}(?:\.\d{1,2})?$/D'],
            'exceptions' => ['nullable', 'string', 'max:1000'],
            'bank_transfer' => ['sometimes', 'array:enabled,bank,beneficiary,clabe,account,instructions'],
            'bank_transfer.enabled' => ['required_with:bank_transfer', 'boolean'],
            'bank_transfer.bank' => ['required_if:bank_transfer.enabled,true', 'nullable', 'string', 'max:100'],
            'bank_transfer.beneficiary' => ['required_if:bank_transfer.enabled,true', 'nullable', 'string', 'max:150'],
            'bank_transfer.clabe' => ['nullable', 'string', 'regex:/^[0-9]{18}$/D'],
            'bank_transfer.account' => ['nullable', 'string', 'regex:/^[0-9]{6,20}$/D'],
            'bank_transfer.instructions' => ['nullable', 'string', 'max:1000'],
        ])->setCustomMessages(\App\Support\SpanishValidation::messages())->setAttributeNames(\App\Support\SpanishValidation::attributes())->validate();
        if (! empty($data['bank_transfer']['enabled']) && empty($data['bank_transfer']['clabe']) && empty($data['bank_transfer']['account'])) {
            throw \Illuminate\Validation\ValidationException::withMessages(['bank_transfer.clabe' => 'Captura una CLABE de 18 dígitos o un número de cuenta para mostrar los datos de transferencia.']);
        }
        if ($data['delivery_enabled']) {
            $previous = 0;
            foreach ($data['ranges'] as $range) {
                Data::assert($range['up_to_km'] > $previous, 'Ordena los rangos de distancia sin repetir límites.');
                $previous = $range['up_to_km'];
            }
            Data::assert($previous >= $data['max_km'], 'Las tarifas deben cubrir la distancia máxima.');
        }

        return DB::transaction(function () use ($actor, $data) {
            DB::table('users')->where('id', $actor->id)->lockForUpdate()->first();
            $old = DB::table('public_catalog_settings')->where('id', 1)->lockForUpdate()->first();
            Data::assert(($old?->revision ?? 0) === $data['revision'], 'La configuración cambió. Recarga antes de guardar.');
            $previous = Data::json($old?->configuration);
            $data['bank_transfer'] = array_replace(self::TRANSFER_DEFAULTS, $data['bank_transfer'] ?? $previous['bank_transfer'] ?? []);
            DB::table('public_catalog_settings')->updateOrInsert(['id' => 1], ['configuration' => json_encode($data, JSON_THROW_ON_ERROR), 'revision' => $data['revision'] + 1, 'updated_by' => $actor->id, 'created_at' => $old?->created_at ?? now(), 'updated_at' => now()]);
            app(AuditService::class)->record($actor->id, 'public_catalog_configured', 'public_catalog_settings', 1, ['enabled' => $data['enabled'], 'delivery_enabled' => $data['delivery_enabled'], 'revision' => $data['revision'] + 1]);

            return ['revision' => $data['revision'] + 1, 'configuration' => $data];
        });
    }

    public function approveProduct(User $actor, int $product, array $input): array
    {
        app(InventoryAccess::class)->authorize($actor, 'settings.manage');
        $data = Validator::make($input, ['active' => ['required', 'boolean'], 'image_approved' => ['required', 'boolean'], 'publication_state' => ['sometimes', 'in:draft,published,unpublished'], 'public_description' => ['nullable', 'string', 'max:3000'], 'visible_from' => ['nullable', 'date'], 'visible_until' => ['nullable', 'date', 'after:visible_from']])->setCustomMessages(\App\Support\SpanishValidation::messages())->setAttributeNames(\App\Support\SpanishValidation::attributes())->validate();
        $data += ['publication_state' => 'draft', 'public_description' => null, 'visible_from' => null, 'visible_until' => null];
        unset($data['non_regulated_confirmed']);
        foreach (['visible_from', 'visible_until'] as $field) {
            if (! empty($data[$field])) {
                $data[$field] = \Illuminate\Support\Carbon::parse($data[$field], config('public-website.timezone'))->utc()->toDateTimeString();
            }
        }
        $p = Product::findOrFail($product);
        Data::assert(! $data['active'] || ($p->active && $p->is_sellable && ! $p->tracks_individual_assets), 'El producto no admite solicitudes comerciales.');
        DB::transaction(function () use ($actor, $product, $data, $p) {
            DB::table('public_catalog_entries')->updateOrInsert(['product_id' => $product], $data + ['approved_image_url' => $data['image_approved'] ? $p->image_url : null, 'approved_by' => $actor->id, 'created_at' => now(), 'updated_at' => now()]);
            app(AuditService::class)->record($actor->id, 'public_product_authorized', 'product', $product, $data);
        });

        return ['product_id' => $product, 'active' => $data['active']];
    }

    /** Change visibility only; preserve prior media, descriptions, dates and commercial authorization. */
    public function setPublicationState(User $actor, int $product, array $input): void
    {
        app(InventoryAccess::class)->authorize($actor, 'settings.manage');
        $data = Validator::make($input, ['publication_state' => ['required', 'in:published,unpublished'], 'publication_confirmed' => ['required', 'accepted']])->validate();
        DB::transaction(function () use ($actor, $product, $data) {
            $p = Product::whereKey($product)->lockForUpdate()->firstOrFail();
            Data::assert($p->catalog_parent_id === null, 'Selecciona productos principales del catálogo.');
            if ($data['publication_state'] === 'published') {
                Data::assert($p->active && $p->is_sellable && ! $p->tracks_individual_assets, 'Solo se pueden publicar productos activos y habilitados para venta.');
            }
            $old = DB::table('public_catalog_entries')->where('product_id', $product)->lockForUpdate()->first();
            $values = [
                'publication_state' => $data['publication_state'],
                'approved_by' => $actor->id,
                'updated_at' => now()];
            if ($data['publication_state'] === 'published') {
                $values['active'] = true;
            }
            if ($old) {
                DB::table('public_catalog_entries')->where('product_id', $product)->update($values);
            } else {
                DB::table('public_catalog_entries')->insert($values + ['product_id' => $product, 'active' => false, 'image_approved' => false, 'approved_image_url' => null, 'created_at' => now()]);
            }
            app(AuditService::class)->record($actor->id, 'public_product_publication_changed', 'product', $product, $values, (array) $old);
        });
    }

    /** Internal request editing is independent of public catalog publication. */
    public function staffProducts(User $actor, array $input): \Illuminate\Contracts\Pagination\LengthAwarePaginator
    {
        app(InventoryAccess::class)->authorize($actor, 'sales.record_own');
        $filters = Validator::make($input, [
            'q' => ['nullable', 'string', 'max:100'],
            'page' => ['nullable', 'integer', 'min:1'],
        ])->setCustomMessages(\App\Support\SpanishValidation::messages())->validate();
        $products = Product::query()->whereNull('catalog_parent_id')
            ->where('active', true)->where('is_sellable', true)->where('tracks_individual_assets', false);
        $products = app(\App\Services\Products\ProductSearch::class)->apply($products, $filters['q'] ?? '', true)
            ->orderBy('name')->paginate(24, ['products.*'], 'page', $filters['page'] ?? 1);
        $presentations = DB::table('product_presentations as presentation')
            ->join('products as inventory_product', 'inventory_product.id', '=', 'presentation.inventory_product_id')
            ->whereIn('presentation.product_id', $products->pluck('id'))
            ->where('presentation.is_active', true)->where('inventory_product.active', true)
            ->where('inventory_product.is_sellable', true)->where('inventory_product.tracks_individual_assets', false)
            ->get(['presentation.id', 'presentation.product_id', 'presentation.name', 'inventory_product.unit']);
        $publicTypeId = app(PosPriceService::class)->defaultClientTypeId();
        $pricesByPresentation = $publicTypeId ? DB::table('price_list_items')
            ->where('client_type_id', $publicTypeId)->where('currency', 'MXN')
            ->whereIn('product_presentetion_id', $presentations->pluck('id'))->get()->keyBy('product_presentetion_id') : collect();
        $presentationsByProduct = $presentations->groupBy('product_id');
        $products->setCollection($products->getCollection()->map(fn ($product) => [
            'id' => $product->id,
            'name' => $product->catalog_name ?: $product->display_name,
            'can_request' => true,
            'presentations' => ($presentationsByProduct[$product->id] ?? collect())->map(fn ($presentation) => [
                'id' => $presentation->id, 'name' => $presentation->name, 'unit' => $presentation->unit,
                'price' => isset($pricesByPresentation[$presentation->id]) && $pricesByPresentation[$presentation->id]->price !== null
                    ? \App\Services\Commercial\Fixed::money((int) $pricesByPresentation[$presentation->id]->price) : null,
            ])->values(),
        ]));

        return $products;
    }

    public function quoteStaffItems(User $actor, array $lines, ?object $catalogRequest = null): array
    {
        app(InventoryAccess::class)->authorize($actor, 'sales.record_own');

        return $this->resolveItems($lines, false, $catalogRequest);
    }

    public function catalog(array $input, ?object $catalogRequest = null): array
    {
        abort_unless($this->settings()['enabled'], 404, 'El catálogo público aún no está habilitado.');
        app(CustomerCatalogAccess::class)->assertViewer($catalogRequest);
        $f = Validator::make($input, ['q' => ['nullable', 'string', 'max:100'], 'page' => ['nullable', 'integer', 'min:1'], 'tipo' => ['nullable', 'integer', 'min:1'], 'min_price' => ['nullable', 'regex:/^\d{1,9}(?:\.\d{1,2})?$/D'], 'max_price' => ['nullable', 'regex:/^\d{1,9}(?:\.\d{1,2})?$/D']])->setCustomMessages(\App\Support\SpanishValidation::messages())->setAttributeNames(\App\Support\SpanishValidation::attributes())->validate();
        $minimum = isset($f['min_price']) ? \App\Services\Commercial\Fixed::parse($f['min_price']) : null;
        $maximum = isset($f['max_price']) ? \App\Services\Commercial\Fixed::parse($f['max_price']) : null;
        if ($minimum !== null && $maximum !== null && $minimum > $maximum) {
            throw \Illuminate\Validation\ValidationException::withMessages(['max_price' => 'El precio máximo debe ser mayor o igual al mínimo.']);
        }
        $type = app(CustomerCatalogAccess::class)->priceType($catalogRequest);
        $query = Product::query()->whereNull('catalog_parent_id')->where('active', true)->where('is_sellable', true)->where('tracks_individual_assets', false);
        // Editorial publication is independent of POS eligibility. Existing operations remain unchanged.
        $access = app(RequestCatalogAccess::class);
        $query->where(function ($visibility) use ($catalogRequest, $access) {
            $visibility->whereIn('products.id', $this->publishedEntries()->select('product_id'));
            if ($catalogRequest) {
                $visibility->orWhereIn('products.id', $access->privatePresentations($catalogRequest)->select('grant_p.product_id'));
            }
        });
        $hiddenFamilies = array_values(array_diff(app(\App\Services\Website\WebsiteSettings::class)->read()['configuration']['hidden_family_ids'], $access->familyIds($catalogRequest)));
        $query->whereNotIn('products.id', DB::table('product_family_product')->whereIn('family_id', $hiddenFamilies)->select('product_id'));
        $visibleRoots = (clone $query)->select('products.id');
        $visibleReferences = Product::query()->where('active', true)->where('is_sellable', true)->where('tracks_individual_assets', false)
            ->where(fn ($q) => $q->whereIn('id', clone $visibleRoots)->orWhereIn('id', DB::table('product_presentations')->where('is_active', true)->whereIn('product_id', clone $visibleRoots)->select('inventory_product_id')))->select('products.id');
        if ($catalogRequest) {
            // Filter options must use the same authorized variants as the product cards.
            $visibleReferences->where(function ($references) use ($catalogRequest, $access) {
                $references->whereIn('id', $this->publishedEntries()->select('product_id'))
                    ->orWhereIn('catalog_parent_id', $this->publishedEntries()->select('product_id'))
                    ->orWhereIn('id', $access->privatePresentations($catalogRequest)->select('grant_p.product_id'))
                    ->orWhereIn('id', $access->privatePresentations($catalogRequest)->select('grant_p.inventory_product_id'));
            });
        }
        $types = DB::table('product_families as f')->where('f.active', true)->whereNotIn('f.id', $hiddenFamilies)->whereIn('f.id', DB::table('product_family_product')->whereIn('product_id', clone $visibleReferences)->select('family_id'))->orderBy('f.name')->get(['f.id', 'f.name']);
        $matchReferences = function ($q, $references) {
            $q->where(fn ($where) => $where->whereIn('products.id', clone $references)->orWhereIn('products.id', Product::whereIn('id', clone $references)->whereNotNull('catalog_parent_id')->select('catalog_parent_id')));
        };
        if (! empty($f['tipo'])) {
            $references = DB::table('product_family_product')->where('family_id', $f['tipo'])->whereIn('family_id', $types->pluck('id'))->whereIn('product_id', clone $visibleReferences)->select('product_id');
            $matchReferences($query, $references);
        }
        $query = app(\App\Services\Products\ProductSearch::class)->apply($query, $f['q'] ?? '', true);
        if ($minimum !== null || $maximum !== null) {
            $query->whereExists(function ($prices) use ($type, $minimum, $maximum, $catalogRequest, $access) {
                if ($catalogRequest) {
                    $prices->where(fn ($visible) => $visible->whereIn('fp.product_id', $this->publishedEntries()->select('product_id'))
                        ->orWhereIn('fp.id', $access->privatePresentations($catalogRequest)->select('grant_p.id')));
                }
                $prices->selectRaw('1')->from('product_presentations as fp')
                    ->join('products as fs', 'fs.id', '=', 'fp.inventory_product_id')
                    ->join('price_list_items as fl', 'fl.product_presentetion_id', '=', 'fp.id')
                    ->whereColumn('fp.product_id', 'products.id')->where('fp.is_active', true)
                    ->where('fs.active', true)->where('fs.is_sellable', true)->where('fs.tracks_individual_assets', false)
                    ->where('fl.client_type_id', $type ?? 0)->where('fl.currency', 'MXN')
                    ->when($minimum !== null, fn ($q) => $q->where('fl.price', '>=', $minimum))
                    ->when($maximum !== null, fn ($q) => $q->where('fl.price', '<=', $maximum));
            });
        }
        $page = $query->orderBy('name')->paginate(24);
        $presentations = DB::table('product_presentations as p')->join('products as s', 's.id', '=', 'p.inventory_product_id')->whereIn('p.product_id', $page->pluck('id'))->where('p.is_active', true)->where('s.active', true)->where('s.is_sellable', true)->where('s.tracks_individual_assets', false)->select('p.id', 'p.product_id', 'p.name', 'p.inventory_product_id', 's.unit')->get();
        $allowedIds = $this->requestablePresentations($catalogRequest)->whereIn('p.product_id', $page->pluck('id'))->pluck('p.id')->all();
        $requestableRoots = $presentations->whereIn('id', $allowedIds)->pluck('product_id')->unique()->all();
        if ($catalogRequest) {
            $presentations = $presentations->filter(fn ($presentation) => ! in_array($presentation->product_id, $requestableRoots) || in_array($presentation->id, $allowedIds));
        }
        $prices = $type ? DB::table('price_list_items')->where('client_type_id', $type)->where('currency', 'MXN')->whereIn('product_presentetion_id', $presentations->pluck('id'))->get()->keyBy('product_presentetion_id') : collect();
        if ($minimum !== null || $maximum !== null) {
            $presentations = $presentations->filter(fn ($v) => isset($prices[$v->id]) && $prices[$v->id]->price !== null
                && ($minimum === null || (int) $prices[$v->id]->price >= $minimum)
                && ($maximum === null || (int) $prices[$v->id]->price <= $maximum));
        }
        $families = DB::table('product_family_product as p')->join('product_families as f', 'f.id', '=', 'p.family_id')->whereIn('p.product_id', $page->pluck('id'))->where('f.active', true)->get(['p.product_id', 'f.name'])->groupBy('product_id');
        $entries = $this->publishedEntries()->whereIn('product_id', $page->pluck('id'))->get()->keyBy('product_id');
        $images = $this->publishedEntries()->whereIn('product_id', $page->pluck('id'))->where('image_approved', true)->pluck('approved_image_url', 'product_id');
        $contentAvailable = app(\App\Services\Products\ProductContentService::class)->available();
        $commercial = \Illuminate\Support\Facades\Schema::hasTable('website_commercial_profiles') ? \App\Models\WebsiteCommercialProfile::whereIn('product_id', $entries->keys())->where('status', 'published')
            ->with(['media' => fn ($query) => $query->whereNotNull('video_url')->when($contentAvailable, fn ($media) => $media->whereNull('presentation_id')->where('is_public', true))])
            ->get(['id', 'product_id', 'slug', 'summary'])->keyBy('product_id') : collect();
        $videos = $commercial->map(function ($profile) {
            foreach ($profile->media as $media) {
                try {
                    $video = app(\App\Services\Website\Organizer\VideoUrl::class)->normalize($media->video_url);
                    if ($video) {
                        return $video + ['title' => $media->title ?: 'Video demostrativo'];
                    }
                } catch (\Illuminate\Validation\ValidationException) {
                    // A withdrawn provider is not a playable public preview.
                }
            }

            return null;
        });
        $page->setCollection($page->getCollection()->map(fn ($p) => ['public_video' => $videos[$p->id] ?? null, 'commercial_url' => isset($commercial[$p->id]) ? route('organizer.product', ['profile' => $commercial[$p->id]->id, 'slug' => $commercial[$p->id]->slug]) : null, 'id' => $p->id, 'name' => $p->catalog_name ?: $p->display_name, 'description' => $commercial[$p->id]->summary ?? $entries[$p->id]->public_description ?? '', 'can_request' => in_array($p->id, $requestableRoots), 'image_url' => isset($images[$p->id]) && $images[$p->id] === $p->image_url ? '/catalogo/productos/'.$p->id.'/imagen' : null, 'families' => ($families[$p->id] ?? collect())->pluck('name'), 'presentations' => $presentations->where('product_id', $p->id)->map(fn ($v) => ['id' => $v->id, 'name' => $v->name, 'unit' => $v->unit, 'price' => isset($prices[$v->id]) && $prices[$v->id]->price !== null ? \App\Services\Commercial\Fixed::money((int) $prices[$v->id]->price) : null])->values()]));

        return ['pricing' => ['personalized' => $catalogRequest ? (bool) ($catalogRequest->catalog_client_id ?? null) : (bool) app(CustomerCatalogAccess::class)->forUser(request()->user()), 'label' => DB::table('client_types')->where('id', $type)->value('name')], 'requestable_presentations' => $this->requestablePresentations($catalogRequest)->pluck('p.id')->map(fn ($id) => (int) $id)->all(), 'requests_enabled' => $catalogRequest ? true : $this->publishedEntries()->whereIn('product_id', Product::where('active', true)->where('is_sellable', true)->where('tracks_individual_assets', false)->select('id'))->exists(), 'products' => $page, 'filters' => ['types' => $types], 'delivery_enabled' => $this->settings()['delivery_enabled']];
    }

    public function receive(array $input): array
    {
        abort_unless($this->settings()['enabled'], 404);
        $data = $this->validateCustomerRequest($input);
        Data::assert(empty($data['assistance']) || app(RequestCollaboration::class)->available(), 'La asistencia colaborativa no está habilitada. Puedes enviar una solicitud normal.');

        $result = DB::transaction(function () use ($data) {
            // Serialize request UUID creation without storing any network/device fingerprint.
            DB::table('public_catalog_settings')->where('id', 1)->lockForUpdate()->first();
            $grant = app(CustomerCatalogAccess::class)->forUser(request()->user(), true);
            $pricing = $grant ? ['catalog_client_id' => $grant->client_id, 'catalog_client_type_id' => $grant->client_type_id] : [];
            $hash = hash('sha256', json_encode($data + $pricing, JSON_THROW_ON_ERROR));
            $old = DB::table('public_catalog_requests')->where('uuid', $data['request_id'])->first();
            if ($old) {
                Data::assert(hash_equals($old->payload_hash, $hash), 'La referencia ya corresponde a otra solicitud.');

                return ['reference' => $old->reference, 'status' => $old->status, 'tracking_url' => $this->trackingUrl($old)];
            }
            $items = $this->resolveItems($data['items'], true);
            $quote = $data['delivery'] ? app(DeliveryFeeService::class)->quote($this->settings(), $data) : null;
            $customer = array_intersect_key($data, array_flip(['name', 'phone', 'email', 'address', 'address_references', 'notes', 'latitude', 'longitude', 'privacy_consent', 'delivery_method', 'payment_method']));
            $reference = 'SOL-'.strtoupper(substr(str_replace('-', '', $data['request_id']), 0, 16));
            $id = Data::insert('public_catalog_requests', ['uuid' => $data['request_id'], 'reference' => $reference, 'payload_hash' => $hash, 'customer' => Crypt::encryptString(json_encode($customer, JSON_THROW_ON_ERROR)), 'items' => $items, 'delivery_quote' => $quote, 'status' => 'received'] + $pricing);
            app(\App\Services\Promotions\PromotionEligibilityService::class)->refreshRequest($id, request()->hasSession() ? app(\App\Services\Promotions\CustomerIdentityResolver::class)->current(request()) : null, $data['promotion_code'] ?? null);
            app(RequestCollaboration::class)->initialize(Data::get('public_catalog_requests', $id), ! empty($data['assistance']) ? 'draft' : 'submitted');
            app(RequestCollaboration::class)->notifyCustomer(Data::get('public_catalog_requests', $id));
            foreach (User::where('status', 'active')->cursor() as $user) {
                if (! app(InventoryAccess::class)->allows($user, 'sales.record_own')) {
                    continue;
                }
                $uuid = \Ramsey\Uuid\Uuid::uuid5(\Ramsey\Uuid\Uuid::NAMESPACE_URL, 'public-request:'.$id.':'.$user->id)->toString();
                DB::table('notifications')->insertOrIgnore(['id' => $uuid, 'type' => 'public_catalog_request', 'notifiable_type' => $user->getMorphClass(), 'notifiable_id' => $user->id, 'data' => json_encode(['title' => 'Nueva solicitud del catálogo', 'body' => 'Requiere revisión autorizada.', 'request_id' => $id, 'reference' => $reference, 'submitted_at' => now()->toIso8601String()], JSON_THROW_ON_ERROR), 'created_at' => now(), 'updated_at' => now()]);
            }

            if (($data['payment_method'] ?? null) === 'mercadopago') {
                app(MercadoPagoCheckout::class)->snapshot(Data::get('public_catalog_requests', $id));
            }

            return ['reference' => $reference, 'status' => 'received', 'tracking_url' => $this->trackingUrl(Data::get('public_catalog_requests', $id)), 'message' => 'Solicitud recibida. Requiere revisión de disponibilidad, permisos y condiciones; todavía no es una venta confirmada.'];
        });
        if (($data['payment_method'] ?? null) === 'mercadopago') {
            $result += app(MercadoPagoCheckout::class)->start(DB::table('public_catalog_requests')->where('uuid', $data['request_id'])->firstOrFail());
        }

        return $result;
    }

    public function validateCustomerRequest(array $input): array
    {
        if (isset($input['delivery_method'])) {
            $input['delivery'] = $input['delivery_method'] !== 'pickup';
        }
        $data = Validator::make($input, ['delivery_method' => ['sometimes', 'in:rapid,scheduled,pickup,legacy'], 'payment_method' => ['sometimes', 'in:cash,transfer,mercadopago'], 'promotion_code' => ['nullable', 'string', 'max:40'],
            'request_id' => ['required', 'uuid'], 'name' => ['required', 'string', 'max:255'], 'phone' => ['required', 'string', 'max:100'],
            'assistance' => ['sometimes', 'boolean'], 'email' => ['required_if:assistance,true', 'nullable', 'email', 'max:255'], 'address' => ['required_if:delivery,true', 'nullable', 'string', 'max:255'], 'address_references' => ['nullable', 'string', 'max:500'], 'notes' => ['nullable', 'string', 'max:1000'], 'privacy_consent' => ['accepted'],
            'delivery' => ['required', 'boolean'], 'latitude' => ['nullable', 'numeric', 'between:-90,90'], 'longitude' => ['nullable', 'numeric', 'between:-180,180'],
            'items' => ['required', 'array', 'min:1', 'max:50'], 'items.*.presentation_id' => ['required', 'integer', 'distinct'], 'items.*.quantity' => ['required', 'integer', 'min:1', 'max:999999'],
        ], ['privacy_consent.accepted' => 'Acepta el tratamiento de tus datos para atender esta solicitud.'])->setCustomMessages(\App\Support\SpanishValidation::messages())->setAttributeNames(\App\Support\SpanishValidation::attributes())->validate();
        if (($data['payment_method'] ?? null) === 'mercadopago') {
            Data::assert(app(MercadoPagoCheckout::class)->enabled(), 'El pago con Mercado Pago no está disponible en este momento.');
            Data::assert(empty($data['assistance']), 'Envía el pedido completo antes de pagar.');
        }
        $phone = \App\Services\Cashier\PosCustomerService::phoneKey($data['phone']);
        Data::assert(strlen($phone) >= 7 && strlen($phone) <= 15, 'Captura un teléfono válido.');

        return $data;
    }

    public function publishedEntries(): \Illuminate\Database\Query\Builder
    {
        $hidden = app(\App\Services\Website\WebsiteSettings::class)->read()['configuration']['hidden_family_ids'];

        return DB::table('public_catalog_entries')
            ->whereIn('product_id', Product::whereNull('catalog_parent_id')->where('active', true)->where('is_sellable', true)->where('tracks_individual_assets', false)->select('id'))
            ->whereNotIn('product_id', DB::table('product_family_product')->whereIn('family_id', $hidden)->select('product_id'))
            ->whereNotIn('product_id', DB::table('product_presentations as hp')->join('product_family_product as hf', 'hf.product_id', '=', 'hp.inventory_product_id')->where('hp.is_active', true)->whereIn('hf.family_id', $hidden)->select('hp.product_id'))
            ->where('active', true)->where('publication_state', 'published')
            ->where(fn ($q) => $q->whereNull('visible_from')->orWhere('visible_from', '<=', now()))
            ->where(fn ($q) => $q->whereNull('visible_until')->orWhere('visible_until', '>', now()));
    }

    public function requestablePresentations(?object $catalogRequest = null): \Illuminate\Database\Query\Builder
    {
        return DB::table('product_presentations as p')->join('products as stock', 'stock.id', '=', 'p.inventory_product_id')
            ->join('products as root', 'root.id', '=', 'p.product_id')
            ->whereNull('root.catalog_parent_id')->where('root.active', true)->where('root.is_sellable', true)->where('root.tracks_individual_assets', false)
            ->where('p.is_active', true)->where('stock.active', true)->where('stock.is_sellable', true)->where('stock.tracks_individual_assets', false)
            ->where(function ($query) use ($catalogRequest) {
                $query->whereIn('p.product_id', $this->publishedEntries()->select('product_id'));
                if ($catalogRequest) {
                    $query->orWhereIn('p.id', app(RequestCatalogAccess::class)->privatePresentations($catalogRequest)->select('grant_p.id'));
                }
            });
    }

    public function quoteCollaborationItems(array $lines, ?object $catalogRequest = null): array
    {
        app(CustomerCatalogAccess::class)->assertViewer($catalogRequest);

        return $this->resolveItems($lines, true, $catalogRequest);
    }

    private function resolveItems(array $lines, bool $publicRequest = false, ?object $catalogRequest = null): array
    {
        $items = [];
        $type = app(CustomerCatalogAccess::class)->priceType($catalogRequest);
        foreach ($lines as $line) {
            $v = DB::table('product_presentations')->where('id', $line['presentation_id'])->where('is_active', true)->first();
            Data::assert($v !== null, 'Una presentación ya no está disponible.');
            $p = Product::findOrFail($v->inventory_product_id);
            $root = Product::findOrFail($v->product_id);

            if ($publicRequest) {
                Data::assert($this->requestablePresentations($catalogRequest)->where('p.id', $v->id)->lockForUpdate()->exists(), 'Este artículo es informativo y no admite solicitudes de adquisición desde el sitio.');
            }
            Data::assert($p->active && $p->is_sellable && ! $p->tracks_individual_assets && $root->active && $root->is_sellable && ! $root->tracks_individual_assets, 'El artículo no está disponible.');
            $offer = app(PosPriceService::class)->offer($p, $v->id, 'unit', $type);
            $items[] = ['product_id' => $p->id, 'presentation_id' => $v->id, 'name' => $root->catalog_name ?: $root->display_name, 'presentation_label' => $v->name, 'quantity' => (string) $line['quantity'], 'unit_price' => $type && ! $offer['requires_price'] ? $offer['unit_price'] : null];
        }

        return $items;
    }

    public function updateItems(User $actor, int $id, array $input): array
    {
        app(InventoryAccess::class)->authorize($actor, 'sales.record_own');
        $data = Validator::make($input, ['reason' => ['sometimes', 'string', 'min:5', 'max:1000'], 'revision' => ['required', 'integer', 'min:0'], 'items' => ['required', 'array', 'min:1', 'max:50'], 'items.*.presentation_id' => ['required', 'integer', 'distinct'], 'items.*.quantity' => ['required', 'integer', 'min:1', 'max:999999']])->setCustomMessages(\App\Support\SpanishValidation::messages())->setAttributeNames(\App\Support\SpanishValidation::attributes())->validate();

        return DB::transaction(function () use ($actor, $id, $data) {
            $r = Data::get('public_catalog_requests', $id, true);
            Data::assert((int) $r->revision === $data['revision'], 'La solicitud cambió. Recarga antes de guardar.', 'REQUEST_REVISION_CONFLICT');
            Data::assert($r->assigned_to === null || (int) $r->assigned_to === (int) $actor->id, 'Otra persona está atendiendo esta solicitud.', 'REQUEST_ALREADY_ASSIGNED');
            app(MercadoPagoCheckout::class)->assertMutable($r->id);
            Data::assert(! $r->draft_id && in_array($r->status, ['received', 'under_review', 'pending_information', 'confirmed', 'preparing', 'ready']), 'Cambia los productos de la venta preparada desde el POS; esta solicitud ya no permite cambios.');
            $old = Data::json($r->items);
            $items = $this->resolveItems($data['items'], false, $r);
            $previous = collect($old)->keyBy('presentation_id');
            foreach ($items as &$line) {
                if (isset($previous[$line['presentation_id']])) {
                    Data::assert((int) $previous[$line['presentation_id']]['product_id'] === (int) $line['product_id'], 'La presentación cambió de referencia física; revisa el catálogo.');
                    $line = array_replace($previous[$line['presentation_id']], ['quantity' => $line['quantity']]);
                }
            }
            unset($line);
            if ($items === $old) {
                return $this->detail($actor, $id);
            }
            $status = $r->status === 'pending_information' ? 'pending_information' : 'under_review';
            Data::update('public_catalog_requests', $id, ['items' => $items, 'status' => $status, 'assigned_to' => $actor->id, 'revision' => $r->revision + 1]);
            app(RequestCollaboration::class)->recordExternal($r, $actor, 'propose', $data['reason'] ?? 'El equipo propone actualizar los productos solicitados. Revisa las cantidades y presentaciones antes de aceptar.', $items);
            app(AuditService::class)->record($actor->id, 'public_request_items_updated', 'public_catalog_request', $id, ['items' => $items, 'from' => $r->status, 'to' => $status], ['items' => $old]);

            return $this->detail($actor, $id);
        });
    }

    public function trackingUrl(object $request): string
    {
        $token = rtrim(strtr(base64_encode(Crypt::encryptString(json_encode(['purpose' => 'public-request-tracking', 'id' => $request->id, 'uuid' => $request->uuid], JSON_THROW_ON_ERROR))), '+/', '-_'), '=');

        return url('/pedido/'.$token);
    }

    public function tracking(string $token): array
    {
        try {
            $decoded = base64_decode(strtr($token, '-_', '+/'), true);
            $payload = json_decode(Crypt::decryptString($decoded ?: ''), true, flags: JSON_THROW_ON_ERROR);
        } catch (\Illuminate\Contracts\Encryption\DecryptException|\JsonException $e) {
            abort(404);
        }
        abort_unless(($payload['purpose'] ?? '') === 'public-request-tracking' && isset($payload['id'], $payload['uuid']), 404);
        $r = DB::table('public_catalog_requests')->where('id', $payload['id'])->where('uuid', $payload['uuid'])->first();
        abort_unless($r, 404);

        $customer = json_decode(Crypt::decryptString($r->customer), true, flags: JSON_THROW_ON_ERROR);
        $grant = $r->catalog_client_id ? app(CustomerCatalogAccess::class)->forUser(request()->user()) : null;
        $canSeeAmount = ! $r->catalog_client_id || ($grant && (int) $grant->client_id === (int) $r->catalog_client_id && (int) $grant->client_type_id === (int) $r->catalog_client_type_id);
        $receipt = $canSeeAmount ? app(\App\Services\Cashier\PublicReceiptService::class)->forRequest($r) : null;
        $receiptUrl = $receipt ? route('public-request.receipt', ['token' => $token]) : null;
        $payment = app(MercadoPagoCheckout::class)->summary($r, true);
        $saleAlreadyPaid = false;
        if (! $payment && $r->draft_id) {
            $recorded = DB::table('pos_drafts as d')->join('sales as s', 's.id', '=', 'd.sale_id')->join('cashier_receipts as c', 'c.sale_id', '=', 's.id')->where('d.id', $r->draft_id)->where('d.status', 'confirmed')->where('s.status', 'completed')->value('c.receipt');
            if ($recorded) {
                $receipt = Data::json($recorded);
                $receipt = app(\App\Services\Cashier\PosSaleReceivableService::class)->receipt((int) ($receipt['sale_id'] ?? 0), $receipt);
                $saleAlreadyPaid = ($receipt['payment_status'] ?? '') !== 'pending';
                $payment = $canSeeAmount ? ['label' => $saleAlreadyPaid ? 'Pago confirmado' : 'Pendiente de pago', 'status' => $saleAlreadyPaid ? 'approved' : 'pending', 'provider' => $receipt['method'] ?? 'cash', 'amount_cents' => $saleAlreadyPaid ? (int) $receipt['amount_cents'] : (int) $receipt['balance_due_cents']] : null;
            }
        }
        $transferSelected = ! $saleAlreadyPaid && ($payment['status'] ?? null) !== 'approved' && ($customer['payment_method'] ?? null) === 'transfer' && ! in_array($r->status, ['completed', 'cancelled', 'rejected']);
        $transfer = $transferSelected ? $this->bankTransferInstructions() : null;

        return ['receipt_url' => $receiptUrl, 'presentation' => app(RequestTrackingPresentation::class)->status($r->status), 'created' => app(PublicRequestWorkspace::class)->date($r->created_at), 'closed' => in_array($r->status, ['completed', 'cancelled', 'rejected']), 'payment_cancellation_notice' => in_array($r->status, ['cancelled', 'rejected']) && $payment && ! in_array($payment['status'], ['cancelled', 'refunded']) ? 'El pedido fue cancelado. Su pago o intento de pago se conserva para conciliación; esta cancelación no realiza un reembolso.' : null, 'transfer_selected' => $transferSelected, 'bank_transfer' => $transfer, 'payment' => $payment, 'reference' => $r->reference, 'status_label' => PublicRequestWorkspace::LABELS[$r->status], 'updated' => app(PublicRequestWorkspace::class)->date($r->updated_at)];
    }

    public function saleConfirmed(User $actor, int $draftId): void
    {
        $r = DB::table('public_catalog_requests')->where('draft_id', $draftId)->lockForUpdate()->first();
        if (! $r) {
            return;
        }
        Data::assert(! in_array($r->status, ['cancelled', 'rejected']), 'La solicitud fue cancelada o rechazada. Revisa la operación antes de cobrar.');
        $status = in_array($r->status, ['ready', 'authorized_delivery']) ? 'completed' : $r->status;
        Data::update('public_catalog_requests', $r->id, ['status' => $status, 'revision' => $r->revision + 1]);
        app(AuditService::class)->record($actor->id, 'public_request_sale_confirmed', 'public_catalog_request', $r->id, ['draft_id' => $draftId, 'from' => $r->status, 'to' => $status]);
    }

    public function inbox(User $actor, array $input = []): array
    {
        return app(PublicRequestWorkspace::class)->inbox($actor, $input);
    }

    public function detail(User $actor, int $id): array
    {
        app(InventoryAccess::class)->authorize($actor, 'sales.record_own');
        $r = Data::get('public_catalog_requests', $id);
        $result = (array) $r;
        unset($result['payload_hash'], $result['uuid']);
        $result['customer'] = json_decode(Crypt::decryptString($r->customer), true, flags: JSON_THROW_ON_ERROR);
        $result['items'] = Data::json($r->items);
        $result['delivery_quote'] = Data::json($r->delivery_quote);
        $payment = app(MercadoPagoCheckout::class)->payment($r->id);
        $result['payment'] = $payment ? ['label' => app(MercadoPagoCheckout::class)->label($payment->status), 'status' => $payment->status, 'amount_cents' => (int) $payment->amount_cents] : null;
        $result['payment_cancellation_notice'] = in_array($r->status, ['cancelled', 'rejected']) && $payment && ! in_array($payment->status, ['cancelled', 'refunded']) ? 'Pedido cancelado: el pago o intento de pago se conserva para conciliación. No se ha emitido un reembolso automático.' : null;
        $result['tracking_url'] = $this->trackingUrl($r);
        $result['delivery_tracking'] = app(PublicRequestShipments::class)->view($r, $actor);

        return app(PublicRequestWorkspace::class)->decorate($actor, $result);
    }

    public function review(User $actor, int $id, array $input): array
    {
        app(InventoryAccess::class)->authorize($actor, 'sales.record_own');
        $data = Validator::make($input, ['revision' => ['required', 'integer', 'min:0'], 'status' => ['required', 'in:'.implode(',', self::STATES)], 'notes' => ['nullable', 'string', 'max:1000'], 'regulatory_reviewed' => ['sometimes', 'boolean'], 'transport_authorized' => ['sometimes', 'boolean'], 'products_authorized' => ['sometimes', 'boolean'], 'destination_authorized' => ['sometimes', 'boolean']])->setCustomMessages(\App\Support\SpanishValidation::messages())->setAttributeNames(\App\Support\SpanishValidation::attributes())->validate();

        return DB::transaction(function () use ($actor, $id, $data) {
            $r = DB::table('public_catalog_requests')->where('id', $id)->lockForUpdate()->first();
            abort_unless($r, 404);
            Data::assert((int) $r->revision === $data['revision'], 'Otra persona actualizó la solicitud. Recarga antes de continuar.', 'REQUEST_REVISION_CONFLICT');
            $adminCancellation = $data['status'] === 'cancelled' && app(InventoryAccess::class)->allows($actor, 'settings.manage');
            Data::assert($adminCancellation || $r->assigned_to === null || (int) $r->assigned_to === (int) $actor->id, 'Otra persona está atendiendo esta solicitud.', 'REQUEST_ALREADY_ASSIGNED');
            if (in_array($data['status'], ['cancelled', 'rejected'], true) && $r->draft_id) {
                $draftStatus = DB::table('pos_drafts')->where('id', $r->draft_id)->value('status');
                Data::assert(! in_array($draftStatus, ['confirmed', 'consigned']), 'La solicitud tiene una venta confirmada. La cancelación de la venta se gestiona desde el POS.');
                Data::assert($draftStatus !== 'payment_pending', 'El cobro está en proceso. Revisa su resultado en el POS antes de cancelar la solicitud.');
            }

            Data::assert(in_array($data['status'], self::TRANSITIONS[$r->status] ?? [], true), 'La transición no está disponible para este estado.');
            if ($data['status'] === 'completed') {
                Data::assert($r->draft_id && DB::table('pos_drafts')->where('id', $r->draft_id)->where('status', 'confirmed')->exists(), 'Confirma la venta en el POS para completar la solicitud.');
            }
            if (in_array($data['status'], ['confirmed', 'authorized_delivery'])) {
                app(RequestCollaboration::class)->assertReady($id);
                app(InventoryAccess::class)->authorize($actor, 'settings.manage');
                Data::assert($data['regulatory_reviewed'] ?? false, 'Revisa los permisos y condiciones antes de confirmar.');
            }
            // Closing the request preserves any deposit; it never changes prices or refunds money.
            if ($data['status'] === 'authorized_delivery') {
                app(InventoryAccess::class)->authorize($actor, 'inventory.dispatch');
                $q = Data::json($r->delivery_quote);
                Data::assert(($q['status'] ?? null) === 'quoted' && $this->settings()['delivery_enabled'], 'La dirección o tarifa necesita revisión antes de autorizar entrega.');
                Data::assert(($data['transport_authorized'] ?? false) && ($data['products_authorized'] ?? false) && ($data['destination_authorized'] ?? false), 'Confirma transporte, mercancía y destino autorizados.');
                $q['authorized'] = true;
                $q['authorized_by'] = $actor->id;
                $q['authorized_at'] = now()->toIso8601String();
                Data::update('public_catalog_requests', $id, ['delivery_quote' => $q]);
            }
            Data::update('public_catalog_requests', $id, ['status' => $data['status'], 'assigned_to' => $adminCancellation ? $r->assigned_to : $actor->id, 'revision' => $r->revision + 1, 'review_notes' => $data['notes'] ?? null]);
            app(RequestCollaboration::class)->recordExternal($r, $actor, 'status', $data['notes'] ?? ('Estado actualizado: '.PublicRequestWorkspace::LABELS[$data['status']]));
            app(AuditService::class)->record($actor->id, 'public_request_reviewed', 'public_catalog_request', $id, ['from' => $r->status, 'to' => $data['status'], 'notes' => $data['notes'] ?? null]);

            return $this->detail($actor, $id);
        });
    }

    public function assign(User $actor, int $id, array $input): array
    {
        app(InventoryAccess::class)->authorize($actor, 'settings.manage');
        $data = Validator::make($input, ['revision' => ['required', 'integer', 'min:0'], 'user_id' => ['required', 'integer', 'exists:users,id'], 'reason' => ['nullable', 'string', 'min:5', 'max:500']])->setCustomMessages(\App\Support\SpanishValidation::messages())->validate();
        $target = User::whereKey($data['user_id'])->where('status', 'active')->firstOrFail();
        app(InventoryAccess::class)->authorize($target, 'sales.record_own');

        return DB::transaction(function () use ($actor, $id, $data) {
            $r = DB::table('public_catalog_requests')->where('id', $id)->lockForUpdate()->first();
            abort_unless($r, 404);
            Data::assert((int) $r->revision === $data['revision'], 'La solicitud cambió. Recarga antes de reasignar.');
            Data::assert(! in_array($r->status, ['completed', 'cancelled', 'rejected']), 'La solicitud ya está cerrada.');
            Data::assert($r->assigned_to === null || (int) $r->assigned_to === (int) $data['user_id'] || filled($data['reason'] ?? null), 'Indica el motivo de la reasignación.');
            Data::update('public_catalog_requests', $id, ['assigned_to' => $data['user_id'], 'revision' => $r->revision + 1, 'status' => $r->status === 'received' ? 'under_review' : $r->status]);
            app(AuditService::class)->record($actor->id, 'public_request_assigned', 'public_catalog_request', $id, ['assigned_to' => $data['user_id'], 'reason' => $data['reason'] ?? 'Asignación inicial'], ['assigned_to' => $r->assigned_to]);

            return $this->detail($actor, $id);
        });
    }

    public function reviewDelivery(User $actor, int $id, array $input): array
    {
        app(InventoryAccess::class)->authorize($actor, 'settings.manage');
        $data = Validator::make($input, ['revision' => ['required', 'integer', 'min:0'], 'reason' => ['required', 'string', 'min:5', 'max:500'], 'latitude' => ['nullable', 'numeric', 'between:-90,90'], 'longitude' => ['nullable', 'numeric', 'between:-180,180'], 'distance_km' => ['nullable', 'numeric', 'min:0'], 'fee_override' => ['nullable', 'string', 'regex:/^\d{1,9}(?:\.\d{1,2})?$/D']])->setCustomMessages(\App\Support\SpanishValidation::messages())->setAttributeNames(\App\Support\SpanishValidation::attributes())->validate();

        return DB::transaction(function () use ($actor, $id, $data) {
            $r = DB::table('public_catalog_requests')->where('id', $id)->lockForUpdate()->first();
            abort_unless($r, 404);
            Data::assert($r->assigned_to === $actor->id && (int) $r->revision === $data['revision'], 'La solicitud cambió o tiene otro responsable.');
            Data::assert(! in_array($r->status, ['authorized_delivery', 'completed', 'cancelled', 'rejected']), 'La entrega ya no permite revisar tarifas.');
            Data::assert($r->delivery_quote !== null, 'La solicitud no incluye entrega.');
            app(MercadoPagoCheckout::class)->assertMutable($r->id);
            $old = Data::json($r->delivery_quote);
            $config = $old['configuration']; // Preserve the originally quoted tariff schedule.
            $new = app(DeliveryFeeService::class)->reviewedQuote($config, $data + ['delivery_method' => $old['delivery_method'] ?? null]);
            Data::assert($new['status'] === 'quoted', 'Completa la ubicación o distancia verificada.');
            if (($data['fee_override'] ?? null) !== null) {
                $new['original_fee_cents'] = $new['fee_cents'];
                $new['fee_cents'] = \App\Services\Commercial\Fixed::parse($data['fee_override']);
            }
            $new['reviewed_by'] = $actor->id;
            $new['reason'] = $data['reason'];
            Data::update('public_catalog_requests', $id, ['delivery_quote' => $new, 'revision' => $r->revision + 1]);
            app(RequestCollaboration::class)->recordExternal($r, $actor, 'delivery', $data['reason'], null, $new);
            app(AuditService::class)->record($actor->id, 'public_delivery_quote_reviewed', 'public_catalog_request', $id, $new, $old);

            return $this->detail($actor, $id);
        });
    }

    private function suspendCurrentForRequest(User $actor, ?string $target = null): void
    {
        $service = app(PosDraftService::class);
        $current = $service->current($actor);
        if (! $current || $current['uuid'] === $target || $current['status'] === 'confirmed') {
            return;
        }
        Data::assert($current['status'] !== 'payment_pending', 'Recupera el cobro pendiente en el POS antes de abrir otra venta.');
        if ($current['status'] === 'open') {
            $service->suspend($actor, $current['uuid']);
        }
    }

    public function convert(User $actor, int $id, array $input): array
    {
        app(InventoryAccess::class)->authorize($actor, 'sales.record_own');
        $data = Validator::make($input, ['location_id' => ['required', 'integer']])->setCustomMessages(\App\Support\SpanishValidation::messages())->setAttributeNames(\App\Support\SpanishValidation::attributes())->validate();

        return DB::transaction(function () use ($actor, $id, $data) {
            $r = DB::table('public_catalog_requests')->where('id', $id)->lockForUpdate()->first();
            abort_unless($r, 404);
            Data::assert($r->assigned_to === $actor->id, 'Solo el responsable asignado puede preparar la operación.');
            if ($r->draft_id) {
                $draft = Data::get('pos_drafts', $r->draft_id, true);
                if ($draft->status === 'cancelled') {
                    app(PosDraftService::class)->recoverCancelledPublicRequest($actor, $draft->uuid, $id);
                    $draft = Data::get('pos_drafts', $r->draft_id);
                }
                if ($draft->device_id === null && request()->header('X-POS-Device') && in_array($draft->status, ['open', 'suspended', 'payment_pending'])) {
                    $this->suspendCurrentForRequest($actor, $draft->uuid);
                    app(PosDraftService::class)->claim($actor, $draft->uuid);
                }
                app(PosDraftService::class)->show($actor, $draft->uuid);
                $this->suspendCurrentForRequest($actor, $draft->uuid);

                return ['draft_uuid' => $draft->uuid, 'already_prepared' => true];
            }
            app(RequestCollaboration::class)->assertReady($id);
            Data::assert(in_array($r->status, ['confirmed', 'preparing', 'ready', 'authorized_delivery', 'completed']), 'Confirma la revisión antes de preparar la operación.');
            Data::assert($r->delivery_quote === null || isset(Data::json($r->delivery_quote)['fee_cents']), 'Confirma el costo de envío antes de preparar la cuenta.');
            $customer = json_decode(Crypt::decryptString($r->customer), true, flags: JSON_THROW_ON_ERROR);
            $service = app(PosDraftService::class);
            $this->suspendCurrentForRequest($actor);
            $d = $service->open($actor, ['uuid' => (string) \Illuminate\Support\Str::uuid(), 'location_id' => $data['location_id']]);
            if ($r->catalog_client_id ?? null) {
                // Select the approved customer before loading quoted lines. Otherwise the POS
                // treats this as a public-to-wholesale type change and replaces agreed prices.
                $d = $service->save($actor, $d['uuid'], [
                    'request_id' => (string) \Illuminate\Support\Str::uuid(), 'revision' => $d['revision'],
                    'date' => now(config('mobile.event_timezone'))->toDateString(),
                    'location_id' => $data['location_id'], 'customer_id' => $r->catalog_client_id,
                    'client_type_id' => $r->catalog_client_type_id, 'items' => [],
                ]);
            }
            $items = array_map(fn ($l) => ['line_uuid' => (string) \Illuminate\Support\Str::uuid(), 'product_id' => $l['product_id'], 'presentation_id' => $l['presentation_id'], 'captured_name' => $l['name'], 'presentation_label' => $l['presentation_label'], 'quantity' => $l['quantity'], 'unit_price' => $l['unit_price'], 'price_state' => $l['unit_price'] === null ? 'pending' : 'registered'], Data::json($r->items));
            $service->save($actor, $d['uuid'], ['request_id' => (string) \Illuminate\Support\Str::uuid(), 'revision' => $d['revision'], 'date' => now(config('mobile.event_timezone'))->toDateString(), 'location_id' => $data['location_id'], 'customer_id' => $r->catalog_client_id ?? null, 'client_type_id' => app(CustomerCatalogAccess::class)->priceType($r), 'client_name' => $customer['name'], 'client_phone' => $customer['phone'], 'client_address' => $customer['address'] ?? '', 'shipping_cost' => \App\Services\Commercial\Fixed::money((int) (Data::json($r->delivery_quote)['fee_cents'] ?? 0)), 'sale_mode' => collect($items)->contains(fn ($l) => $l['unit_price'] === null) ? 'consignment' : 'cash', 'items' => $items]);
            $service->suspend($actor, $d['uuid']);
            $draftId = DB::table('pos_drafts')->where('uuid', $d['uuid'])->value('id');
            Data::update('public_catalog_requests', $id, ['draft_id' => $draftId, 'status' => in_array($r->status, ['confirmed', 'preparing']) ? 'preparing' : $r->status, 'revision' => $r->revision + 1]);
            app(AuditService::class)->record($actor->id, 'public_request_prepared', 'public_catalog_request', $id, ['draft_uuid' => $d['uuid']]);

            return ['draft_uuid' => $d['uuid'], 'already_prepared' => false];
        });
    }
}
