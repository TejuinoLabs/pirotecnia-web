<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Models\Product;
use App\Services\Inventory\InventoryAccess;
use App\Services\Inventory\InventoryTransaction;
use App\Services\Products\ProductAuthoringService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class ProductAuthoringController extends Controller
{
    public function __construct(private ProductAuthoringService $service) {}

    public function page(Request $r, ?int $id = null)
    {
        $this->service->permit($r->user());
        if ($id) {
            $p = Product::findOrFail($id);
            if ($p->catalog_parent_id) {
                return redirect()->route('products.edit', ['id' => $p->catalog_parent_id]);
            }
        }

        return view('panel.products.authoring', ['productId' => $id]);
    }

    public function context(Request $r)
    {
        return ['data' => $this->service->context($r->user())];
    }

    public function show(Request $r, int $id)
    {
        return ['data' => $this->service->project($r->user(), $id)];
    }

    public function save(Request $r, int $id, string $section)
    {
        return ['data' => $this->service->saveSection($r->user(), $id, $section, $r->all())];
    }

    public function validateSection(Request $r, string $section)
    {
        return ['data' => $this->service->validateSection($r->user(), $section, $r->all())];
    }

    public function drafts(Request $r)
    {
        $r->validate(['product_id' => ['nullable', 'integer', 'exists:products,id']]);

        return ['data' => $this->service->drafts($r->user(), $r->filled('product_id') ? $r->integer('product_id') : null)];
    }

    public function draft(Request $r, string $uuid)
    {
        return ['data' => $this->service->draft($r->user(), $uuid)];
    }

    public function saveDraft(Request $r, string $uuid)
    {
        return ['data' => $this->service->saveDraft($r->user(), $uuid, $r->all())];
    }

    public function publish(Request $r, string $uuid)
    {
        return ['data' => $this->service->publish($r->user(), $uuid, $r->all())];
    }

    public function history(Request $r, int $id)
    {
        return ['data' => $this->service->history($r->user(), $id, $r->integer('page', 1))];
    }

    public function media(Request $r)
    {
        $this->service->permit($r->user());
        $v = $r->validate(['file' => ['required', 'file', 'max:10240'], 'upload_id' => 'nullable|uuid']);
        $upload = fn () => app(\App\Services\Admin\AdminMediaService::class)->upload($r->file('file'), 'image', $r->user()->id);
        $result = ! empty($v['upload_id']) ? app(\App\Services\Inventory\IdempotencyService::class)->run($r->user()->id, $v['upload_id'], 'product:media-upload', ['sha256' => hash_file('sha256', $r->file('file')->getRealPath())], $upload) : $upload();
        $result['url'] = app(\App\Services\Admin\AdminMediaService::class)->url($result['id']);

        return response()->json($result, 201);
    }

    public function contentMedia(Request $r, int $media)
    {
        app(\App\Services\Products\ProductContentService::class)->authorizeRead($r->user());
        $association = \App\Models\WebsiteCommercialMedia::whereKey($media)->whereHas('profile', fn ($q) => $q->whereNotNull('product_id'))->firstOrFail();
        $file = DB::table('admin_media')->where('id', $association->admin_media_id)->where('kind', 'image')->first();
        abort_unless($file && \Illuminate\Support\Facades\Storage::disk('local')->exists($file->path), 404);
        $image = $r->boolean('full') ? ['path' => \Illuminate\Support\Facades\Storage::disk('local')->path($file->path), 'mime_type' => $file->mime_type] : app(\App\Services\Admin\AdminMediaService::class)->productThumbnail($file);

        return response()->file($image['path'], ['Content-Type' => $image['mime_type'], 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'])->setPrivate();
    }

    public function contentLibrary(Request $r)
    {
        $this->service->permit($r->user());

        return ['data' => app(\App\Services\Website\WebsiteMediaLibrary::class)->search($r->user(), $r->query())];
    }

    public function contentPrimary(Request $r, int $product)
    {
        app(\App\Services\Products\ProductContentService::class)->authorizeRead($r->user());
        $row = Product::findOrFail($product);
        $source = app(\App\Services\Admin\AdminMediaService::class)->productPhotoSources([$row])[$row->id] ?? null;
        abort_unless(preg_match('~/admin/media/([a-f0-9-]{36})(?:\?|$)~i', $source ?? '', $match), 404);
        $file = DB::table('admin_media')->where('id', $match[1])->where('kind', 'image')->first();
        abort_unless($file && \Illuminate\Support\Facades\Storage::disk('local')->exists($file->path), 404);
        $image = $r->boolean('full') ? ['path' => \Illuminate\Support\Facades\Storage::disk('local')->path($file->path), 'mime_type' => $file->mime_type] : app(\App\Services\Admin\AdminMediaService::class)->productThumbnail($file);

        return response()->file($image['path'], ['Content-Type' => $image['mime_type'], 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'])->setPrivate();
    }

    public function videoPreview(Request $r)
    {
        $this->service->permit($r->user());
        $v = $r->validate(['url' => 'required|string|max:2048']);

        return ['data' => app(\App\Services\Website\Organizer\VideoUrl::class)->normalize($v['url'])];
    }

    public function attributeRoles(Request $r, int $definition)
    {
        app(InventoryAccess::class)->authorize($r->user(), 'rules.manage');
        abort_unless(DB::table('attribute_definitions')->where('id', $definition)->exists(), 404);
        $v = $r->validate(['role_ids' => ['present', 'array', 'max:100'], 'role_ids.*' => ['required', 'integer', 'distinct', 'exists:product_roles,id']]);
        app(InventoryTransaction::class)->run(function () use ($definition, $v, $r) {
            DB::table('product_attribute_roles')->where('attribute_definition_id', $definition)->delete();
            foreach ($v['role_ids'] as $role) {
                DB::table('product_attribute_roles')->insert(['attribute_definition_id' => $definition, 'product_role_id' => $role]);
            }
            app(\App\Services\Inventory\AuditService::class)->record($r->user()->id, 'attribute_roles_updated', 'attribute_definition', $definition, $v);
        });

        return ['data' => ['role_ids' => $v['role_ids']]];
    }
}
