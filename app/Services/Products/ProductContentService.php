<?php

namespace App\Services\Products;

use App\Models\Product;
use App\Models\ProductPresentation;
use App\Models\User;
use App\Models\WebsiteCommercialMedia;
use App\Models\WebsiteCommercialProfile;
use App\Models\WebsiteMediaAsset;
use App\Services\Authorization\AuthorizationService;
use App\Services\Inventory\AuditService;
use App\Services\Inventory\InventoryData as Data;
use App\Services\Website\Organizer\VideoUrl;
use App\Services\Website\WebsiteMediaLibrary;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

/** Product content extends the existing commercial profile; it never copies products or inventory. */
final class ProductContentService
{
    private ?bool $schemaAvailable = null;

    public function available(): bool
    {
        return $this->schemaAvailable ??= Schema::hasColumn('website_commercial_media', 'presentation_id');
    }

    public function authorizeRead(User $actor): void
    {
        $auth = app(AuthorizationService::class);
        abort_unless($auth->allows($actor, 'products.manage') || $auth->allows($actor, 'products.view') || $auth->allows($actor, 'inventory.view'), 403);
    }

    private function profile(Product $product): WebsiteCommercialProfile
    {
        return WebsiteCommercialProfile::firstOrNew(['product_id' => $product->id], ['status' => 'draft', 'revision' => 0]);
    }

    public function sections(Product $product): array
    {
        if (! $this->available()) {
            return [];
        }
        $profile = $this->profile($product);
        $profile->load(['media', 'eventTypes']);

        return [
            'commercial' => ['summary' => $profile->summary ?? '',
                'description' => $profile->description ?? '', 'features' => $profile->features ?? [],
                'visual_features' => $profile->visual_features ?? '', 'visual_category' => $profile->visual_category ?? '',
                'event_type_ids' => $profile->eventTypes->pluck('id')->all(), 'status' => $profile->status,
                'rights_confirmed' => false],
            'multimedia' => ['legacy_image_url' => $product->image_url,
                'items' => $profile->media->map(fn ($m) => $this->media($m))->all(),
                'presentations' => ProductPresentation::where('product_id', $product->id)->orderBy('id')->get()
                    ->map(fn ($p) => ['id' => $p->id, 'name' => $p->name, 'summary' => $p->commercial_content['summary'] ?? '', 'description' => $p->commercial_content['description'] ?? ''])->all()],
        ];
    }

    private function privateMediaUrl(string $path): string
    {
        return url((request()->is('api/*') ? '/api/' : '/inventory/operations/').'products/authoring/'.$path);
    }

    public function media(WebsiteCommercialMedia $media): array
    {
        $video = null;
        if ($media->video_url) {
            try {
                $video = app(VideoUrl::class)->normalize($media->video_url);
            } catch (\Illuminate\Validation\ValidationException) { /* Keep unavailable metadata editable; never emit an unsafe player. */
            }
        }

        return ['id' => $media->id, 'admin_media_id' => $media->admin_media_id, 'presentation_id' => $media->presentation_id,
            'video_url' => $media->video_url, 'video' => $video, 'title' => $media->title ?? '', 'alt' => $media->alt,
            'description' => $media->description ?? '', 'sort_order' => (int) $media->sort_order,
            'is_cover' => (bool) $media->is_cover, 'is_public' => (bool) $media->is_public,
            'rights_confirmed' => (bool) $media->rights_confirmed_at,
            'image' => $media->admin_media_id ? $this->privateMediaUrl('content-media/'.$media->id) : null];
    }

    public function save(User $actor, int $productId, string $section, array $input): void
    {
        app(AuthorizationService::class)->authorize($actor, 'products.manage');
        abort_unless($this->available(), 503, 'La ficha multimedia requiere actualizar el esquema local.');
        DB::transaction(function () use ($actor, $productId, $section, $input) {
            $product = Product::whereKey($productId)->lockForUpdate()->firstOrFail();
            abort_if($product->catalog_parent_id, 422, 'Edita el contenido desde el producto principal.');
            $profile = $this->profile($product);
            if ($profile->exists) {
                $profile = WebsiteCommercialProfile::whereKey($profile->id)->lockForUpdate()->firstOrFail();
            }
            // Editing an already-public resource retains the existing independent publication permission.
            if ($profile->status === 'published' || ($section === 'commercial' && ($input['status'] ?? '') === 'published')) {
                app(AuthorizationService::class)->authorize($actor, 'website.publish');
            }
            $profile->updated_by = $actor->id;
            $profile->name = $product->catalog_name ?: $product->display_name;
            $profile->slug = substr(Str::slug($profile->name) ?: 'producto-'.$product->id, 0, 180);
            if ($section === 'commercial') {
                $v = Validator::make($input, [
                    'summary' => 'nullable|string|max:1000', 'description' => 'nullable|string|max:10000',
                    'visual_features' => 'nullable|string|max:5000', 'visual_category' => 'nullable|string|max:100',
                    'features' => 'nullable|array|max:30', 'features.*' => 'string|max:255',
                    'event_type_ids' => 'nullable|array|max:30', 'event_type_ids.*' => 'integer|distinct|exists:event_types,id',
                    'status' => 'required|in:draft,published,hidden', 'rights_confirmed' => 'accepted_if:status,published',
                ])->validate();
                $profile->fill(collect($v)->only(['summary', 'description', 'visual_features', 'visual_category', 'features', 'status'])->all());
                $profile->revision = (int) $profile->revision + 1;
                $profile->save();
                $profile->eventTypes()->sync($v['event_type_ids'] ?? []);
            } else {
                abort_unless($section === 'multimedia', 404);
                $profile->revision = (int) $profile->revision + 1;
                $profile->save();
                $this->saveMedia($actor, $product, $profile, $input);
            }
            if ($profile->status === 'published') {
                Data::assert(trim($profile->name ?? '') !== '' && trim($profile->summary ?? '') !== '', 'Completa el nombre y la descripción corta antes de publicar.');
                Data::assert($profile->media()->whereNull('presentation_id')->where('is_public', true)->whereNotNull('admin_media_id')->exists(), 'Publicar requiere una fotografía general marcada para uso público.');
                Data::assert(! $profile->media()->where('is_public', true)->whereNull('rights_confirmed_at')->exists(), 'Confirma los derechos de todos los recursos que deseas publicar.');
            }
            app(AuditService::class)->record($actor->id, 'product_content_saved', 'product', $productId, ['section' => $section, 'revision' => $profile->revision, 'status' => $profile->status]);
        });
    }

    private function saveMedia(User $actor, Product $product, WebsiteCommercialProfile $profile, array $input): void
    {
        $v = Validator::make($input, [
            'items' => 'present|array|max:60', 'items.*.id' => 'nullable|integer|distinct',
            'items.*.admin_media_id' => 'nullable|uuid', 'items.*.asset_id' => 'nullable|uuid',
            'items.*.presentation_id' => 'nullable|integer', 'items.*.video_url' => 'nullable|string|max:2048',
            'items.*.title' => 'nullable|string|max:255', 'items.*.alt' => 'nullable|string|max:255',
            'items.*.description' => 'nullable|string|max:3000', 'items.*.is_cover' => 'required|boolean',
            'items.*.is_public' => 'required|boolean', 'items.*.rights_confirmed' => 'required|boolean',
            'presentations' => 'present|array|max:100', 'presentations.*.id' => 'required|integer|distinct',
            'presentations.*.summary' => 'nullable|string|max:1000', 'presentations.*.description' => 'nullable|string|max:10000',
        ])->validate();
        $presentations = ProductPresentation::where('product_id', $product->id)->get()->keyBy('id');
        $existing = $profile->media()->lockForUpdate()->get()->keyBy('id');
        $kept = [];
        $covers = [];
        foreach ($v['items'] as $position => $item) {
            $presentation = $item['presentation_id'] ?? null;
            Data::assert(! $presentation || isset($presentations[$presentation]), 'La presentación no pertenece a este producto.');
            $row = ! empty($item['id']) ? ($existing[$item['id']] ?? null) : new WebsiteCommercialMedia(['profile_id' => $profile->id]);
            abort_unless($row, 404);
            $adminId = $item['admin_media_id'] ?? null;
            $video = app(VideoUrl::class)->normalize($item['video_url'] ?? null);
            if (! empty($item['asset_id'])) {
                app(WebsiteMediaLibrary::class)->authorize($actor);
                $asset = WebsiteMediaAsset::whereKey($item['asset_id'])->whereNull('archived_at')->firstOrFail();
                Data::assert($asset->path && str_starts_with($asset->mime ?? '', 'image/'), 'Selecciona una fotografía de la biblioteca.');
                $adminId = $this->adminReference($actor, $asset);
            }
            Data::assert((bool) $adminId !== (bool) $video, 'Cada recurso debe contener una fotografía o un enlace de video válido.');
            if ($adminId) {
                $file = DB::table('admin_media')->where('id', $adminId)->where('kind', 'image')->lockForUpdate()->first();
                Data::assert($file && Storage::disk('local')->exists($file->path), 'La fotografía ya no está disponible.');
                $known = $existing->contains('admin_media_id', $adminId) || str_contains($product->image_url ?? '', '/admin/media/'.$adminId);
                Data::assert($known || (int) $file->created_by === (int) $actor->id || ! empty($item['asset_id']), 'Selecciona el archivo desde la biblioteca autorizada.');
                Data::assert(trim($item['alt'] ?? '') !== '', 'Describe cada fotografía mediante su texto alternativo.');
                $this->registerAsset($actor, $file, $item);
            }
            $coverKey = (string) ($presentation ?: 0);
            if ($item['is_cover']) {
                Data::assert($adminId && empty($covers[$coverKey]), 'Elige una sola fotografía principal por producto o presentación.');
                $covers[$coverKey] = $adminId;
            }
            $row->fill(['admin_media_id' => $adminId, 'video_url' => $video['url'] ?? null, 'provider' => $video['provider'] ?? null,
                'presentation_id' => $presentation, 'title' => $item['title'] ?? '', 'alt' => $item['alt'] ?? '',
                'description' => $item['description'] ?? null, 'sort_order' => $position, 'is_cover' => $item['is_cover'],
                'is_public' => $item['is_public'], 'rights_confirmed_at' => $item['rights_confirmed'] ? ($row->rights_confirmed_at ?? now()) : null,
                'rights_confirmed_by' => $item['rights_confirmed'] ? ($row->rights_confirmed_by ?? $actor->id) : null]);
            $row->save();
            $kept[] = $row->id;
        }
        // Remove associations only. Shared files and their metadata remain intact.
        $profile->media()->whereNotIn('id', $kept)->delete();
        foreach ($v['presentations'] as $entry) {
            Data::assert(isset($presentations[$entry['id']]), 'La descripción pertenece a otra presentación.');
            $presentations[$entry['id']]->update(['commercial_content' => collect($entry)->only(['summary', 'description'])->all()]);
        }
        $this->syncPhoto($product, $covers[0] ?? null, $existing->whereNull('presentation_id'));
        foreach ($presentations as $presentation) {
            if ((int) $presentation->inventory_product_id !== (int) $product->id) {
                $physical = Product::find($presentation->inventory_product_id);
                if ($physical) {
                    $this->syncPhoto($physical, $covers[$presentation->id] ?? null, $existing->where('presentation_id', $presentation->id));
                }
            }
        }
    }

    private function syncPhoto(Product $product, ?string $cover, $previous): void
    {
        if ($cover) {
            $product->forceFill(['image_url' => url('/admin/media/'.$cover)])->save();
        } elseif ($previous->contains(fn ($m) => $m->admin_media_id && str_contains($product->image_url ?? '', '/admin/media/'.$m->admin_media_id))) {
            $product->forceFill(['image_url' => null])->save();
        }
    }

    private function registerAsset(User $actor, object $file, array $item): void
    {
        WebsiteMediaAsset::firstOrCreate(['origin_hash' => hash('sha256', $file->path)], ['id' => (string) Str::uuid(),
            'title' => ($item['title'] ?? '') ?: ($item['alt'] ?? 'Fotografía de producto'), 'alt' => $item['alt'] ?? '', 'path' => $file->path,
            'mime' => $file->mime_type, 'created_by' => $actor->id,
            'rights_confirmed_at' => $item['rights_confirmed'] ? now() : null]);
    }

    private function adminReference(User $actor, WebsiteMediaAsset $asset): string
    {
        Data::assert(Storage::disk('local')->exists($asset->path), 'El archivo de la biblioteca ya no existe.');
        $id = DB::table('admin_media')->where('path', $asset->path)->value('id');
        if ($id) {
            return $id;
        }
        $id = (string) Str::uuid();
        DB::table('admin_media')->insert(['id' => $id, 'path' => $asset->path, 'kind' => 'image', 'mime_type' => $asset->mime, 'size' => Storage::disk('local')->size($asset->path), 'created_by' => $actor->id, 'created_at' => now(), 'updated_at' => now()]);

        return $id;
    }

    public function detail(User $actor, int $id, ?int $presentationId = null): array
    {
        $this->authorizeRead($actor);
        $product = Product::findOrFail($id);
        $root = $product->catalog_parent_id ? Product::findOrFail($product->catalog_parent_id) : $product;
        if (! $this->available()) {
            return [];
        }
        if (! $presentationId && $product->catalog_parent_id) {
            $presentationId = ProductPresentation::where('product_id', $root->id)->where('inventory_product_id', $product->id)->value('id');
        }
        $sections = $this->sections($root);
        $general = collect($sections['multimedia']['items'])->whereNull('presentation_id')->values()->all();
        $own = $presentationId ? collect($sections['multimedia']['items'])->where('presentation_id', $presentationId)->values()->all() : [];
        $presentation = $presentationId ? ProductPresentation::where('product_id', $root->id)->findOrFail($presentationId) : null;
        if (! $general && $root->image_url) {
            $general[] = ['id' => null, 'image' => $this->privateMediaUrl('primary-image/'.$root->id), 'alt' => $root->catalog_name ?: $root->display_name, 'is_cover' => true, 'video' => null];
        }
        $data = $sections['commercial'];
        $data['summary'] = ($presentation?->commercial_content['summary'] ?? '') ?: $data['summary'];
        $data['description'] = ($presentation?->commercial_content['description'] ?? '') ?: $data['description'];

        $families = DB::table('product_family_product as fp')->join('product_families as f', 'f.id', '=', 'fp.family_id')->where('fp.product_id', $root->id)->where('f.active', true)->pluck('f.name')->all();
        $aliases = DB::table('inventory_product_aliases')->where('product_id', $root->id)->where('active', true)->where('kind', 'alias')->pluck('alias')->all();

        return ['product_id' => $root->id, 'name' => $root->catalog_name ?: $root->display_name,
            'inherited_media' => $presentationId !== null && ! $own, 'commercial' => $data, 'media' => $this->inheritMedia($general, $own),
            'families' => $families, 'aliases' => $aliases, 'colors' => DB::table('product_colors as pc')->join('colors as c', 'c.id', '=', 'pc.color_id')->where('pc.product_id', $root->id)->pluck('c.name')->all(), 'presentations' => $sections['multimedia']['presentations']];
    }

    public function inheritMedia(array $general, array $specific): array
    {
        $images = fn ($rows) => array_values(array_filter($rows, fn ($m) => ! empty($m['image'])));
        $videos = fn ($rows) => array_values(array_filter($rows, fn ($m) => ! empty($m['video'])));

        return array_merge($images($specific) ?: $images($general), $videos($specific) ?: $videos($general));
    }

    /** Extra fields for the single public detail; listings continue using compact projections. */
    public function publicDetails(WebsiteCommercialProfile $profile, bool $preview = false): array
    {
        if (! $profile->product_id || ! $this->available()) {
            return [];
        }
        $presentations = ProductPresentation::where('product_id', $profile->product_id)->where('is_active', true)->orderBy('id')->get();
        $colors = DB::table('product_colors as pc')->join('colors as c', 'c.id', '=', 'pc.color_id')->where('pc.product_id', $profile->product_id)->pluck('c.name')->all();
        $families = DB::table('product_family_product as fp')->join('product_families as f', 'f.id', '=', 'fp.family_id')->where('fp.product_id', $profile->product_id)->where('f.active', true)->pluck('f.name')->all();

        return ['visual_features' => $profile->visual_features, 'colors' => $colors, 'families' => $families,
            'presentations' => $presentations->map(fn ($p) => ['id' => $p->id, 'name' => $p->name,
                'summary' => $p->commercial_content['summary'] ?? '', 'description' => $p->commercial_content['description'] ?? '',
                'media' => $profile->media->where('presentation_id', $p->id)->filter(fn ($m) => $preview || $m->is_public)
                    ->map(fn ($m) => ['id' => $m->id, 'title' => $m->title, 'alt' => $m->alt, 'description' => $m->description,
                        'cover' => $m->is_cover, 'image' => $m->admin_media_id ? route($preview ? 'organizer.admin.media' : 'organizer.media', ['media' => $m->id]) : null,
                        'video' => $m->video_url ? $this->media($m)['video'] : null])->values()->all()])->all()];
    }

    public function relatedProducts(WebsiteCommercialProfile $profile): array
    {
        $families = DB::table('product_family_product')->where('product_id', $profile->product_id)->pluck('family_id');
        if ($families->isEmpty()) {
            return [];
        }

        return WebsiteCommercialProfile::whereNotNull('product_id')->where('status', 'published')->whereKeyNot($profile->id)
            ->whereIn('product_id', app(\App\Services\PublicCatalog\PublicCatalogService::class)->publishedEntries()->select('product_id'))
            ->whereIn('product_id', DB::table('product_family_product')->whereIn('family_id', $families)->select('product_id'))
            ->with(['media', 'eventTypes'])->orderBy('sort_order')->limit(3)->get()
            ->map(fn ($p) => app(\App\Services\Website\Organizer\CommercialContent::class)->publicProfile($p, false, false))->all();
    }

    public function publicProducts()
    {
        $catalog = app(\App\Services\PublicCatalog\PublicCatalogService::class);

        return WebsiteCommercialProfile::whereNotNull('product_id')->where('status', 'published')
            ->whereIn('product_id', $catalog->publishedEntries()->select('product_id'))
            ->when(! $catalog->settings()['enabled'], fn ($q) => $q->whereRaw('1 = 0'));
    }
}
