<?php

namespace App\Http\Controllers\API;

use App\Http\Controllers\Controller;
use App\Services\Admin\AdminMediaService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class AdminMediaController extends Controller
{
    public function store(Request $request)
    {
        $data = $request->validate(['kind' => ['required', 'in:image,video'], 'file' => ['required', 'file', 'max:51200']]);

        return response()->json(app(AdminMediaService::class)->upload($request->file('file'), $data['kind'], $request->user()->id), 201);
    }

    public function productImage(int $product)
    {
        $actor = request()->user();
        $access = app(\App\Services\Cashier\PosAccess::class);
        $access->authorize($actor, 'prices.view');
        abort_unless($access->allows($actor, 'sales.view_own') || $access->allows($actor, 'sales.record_own'), 403);
        $root = \App\Models\Product::whereKey($product)->where('active', true)->where('is_sellable', true)->where('tracks_individual_assets', false)->firstOrFail();
        $photo = $root->image_url ?: \App\Models\Product::where('catalog_parent_id', $root->id)->where('active', true)->whereNotNull('image_url')->where('image_url', '!=', '')->orderBy('id')->value('image_url');
        abort_unless(preg_match('~/admin/media/([a-f0-9-]{36})(?:\?|$)~i', $photo ?? '', $match), 404);
        $row = DB::table('admin_media')->where('id', $match[1])->where('kind', 'image')->first();
        abort_unless($row && in_array($row->mime_type, ['image/jpeg', 'image/png', 'image/webp'], true) && Storage::disk('local')->exists($row->path), 404);

        $image = app(AdminMediaService::class)->productThumbnail($row);

        return response()->file($image['path'], ['Content-Type' => $image['mime_type'], 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff'])->setPrivate();
    }

    public function download(string $media)
    {
        $viewer = \App\Models\User::find(request()->integer('viewer_id'));
        abort_unless($viewer && $viewer->status === 'active' && hash_equals(app(AdminMediaService::class)->grantFingerprint($viewer), (string) request('grants')), 403);
        $row = DB::table('admin_media')->where('id', $media)->first();
        abort_unless($row && Storage::disk('local')->exists($row->path), 404);

        return response()->file(Storage::disk('local')->path($row->path), ['Content-Type' => $row->mime_type, 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }
}
