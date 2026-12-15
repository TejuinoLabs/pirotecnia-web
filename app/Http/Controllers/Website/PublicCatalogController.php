<?php

namespace App\Http\Controllers\Website;

use App\Http\Controllers\Controller;
use App\Services\PublicCatalog\PublicCatalogService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class PublicCatalogController extends Controller
{
    public function index(Request $r, PublicCatalogService $service)
    {
        if (! $service->settings()['enabled']) {
            // Availability is configurable; browsers must not remember this redirect.
            return redirect('/#eventos', 302)->header('Cache-Control', 'no-store, private');
        }

        $revisionContext = null;
        if ($r->filled('solicitud')) {
            $token = $r->query('solicitud');
            abort_unless(is_string($token), 404);
            $collaboration = app(\App\Services\PublicCatalog\RequestCollaboration::class);
            $request = $collaboration->requestFromToken($token);
            $draft = app(\App\Services\PublicCatalog\CustomerRequestDraft::class)->open($request);
            $revisionContext = ['endpoint' => url('/pedido/'.$token.'/borrador'), 'submit' => url('/pedido/'.$token.'/collaboration'), 'tracking' => url('/pedido/'.$token).'#request-collaboration', 'draft' => $draft];
        }
        app(\App\Services\Website\WebsitePlatformService::class)->pageView($r, 'catalog');
        $catalog = $service->catalog($r->all());
        if ($revisionContext) {
            $catalog['requests_enabled'] = true;
            $catalog['delivery_enabled'] = $catalog['delivery_enabled'] || $revisionContext['draft']['payload']['customer']['delivery'];
        }

        return response()->view('public-site.catalog', ['catalog' => $catalog, 'revisionContext' => $revisionContext])->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer');
    }

    public function data(Request $r, PublicCatalogService $service)
    {
        return response()->json(['data' => $service->catalog($r->all())])->header('Cache-Control', 'no-store');
    }

    public function store(Request $r, PublicCatalogService $service)
    {
        $result = $service->receive($r->all());

        return response()->json(['data' => $result], 201)->header('Cache-Control', 'no-store');
    }

    public function cart(Request $r, \App\Services\PublicCatalog\PublicCartService $service)
    {
        abort_unless($r->user(), 401);
        abort_unless((string) $r->header('X-Public-Cart-Owner') === (string) $r->user()->id, 403, 'La sesión cambió. Recarga el catálogo antes de continuar.');

        return response()->json(['data' => $r->isMethod('GET') ? $service->read($r->user()) : $service->update($r->user(), $r->all())])->header('Cache-Control', 'private, no-store');
    }

    public function tracking(Request $r, string $token, PublicCatalogService $service)
    {
        $record = app(\App\Services\PublicCatalog\RequestCollaboration::class)->requestFromToken($token);
        $verified = (int) $r->session()->get('request_access.'.$record->uuid, 0) > now()->timestamp;

        return response()->view('public-site.request-tracking', ['tracking' => $service->tracking($token), 'collaborationToken' => $token, 'collaborationVerified' => $verified, 'collaborationLinkAccess' => true, 'collaborationCanVerify' => (bool) filter_var(app(\App\Services\PublicCatalog\RequestCollaboration::class)->verificationEmail($record), FILTER_VALIDATE_EMAIL), 'collaborationReadOnly' => (bool) $record->draft_id || in_array($record->status, ['completed', 'cancelled', 'rejected'])])->header('Cache-Control', 'private, no-store')->header('Referrer-Policy', 'no-referrer')->header('X-Robots-Tag', 'noindex, nofollow');
    }

    public function image(int $product, PublicCatalogService $service)
    {
        abort_unless($service->settings()['enabled'], 404);
        $entry = $service->publishedEntries()->where('product_id', $product)->where('active', true)->where('image_approved', true)->first();
        $p = \App\Models\Product::find($product);
        abort_unless($entry && $p?->active && $p->is_sellable && ! $p->tracks_individual_assets && $p->image_url === $entry->approved_image_url, 404);
        // Only vetted uploaded images, never arbitrary external URLs or sensitive filesystem paths.
        abort_unless(preg_match('~/admin/media/([a-f0-9-]{36})(?:\?|$)~i', $entry->approved_image_url ?? '', $m), 404);
        $media = DB::table('admin_media')->where('id', $m[1])->where('kind', 'image')->first();
        abort_unless($media && in_array($media->mime_type, ['image/jpeg', 'image/png', 'image/webp'], true) && Storage::disk('local')->exists($media->path), 404);

        return response(Storage::disk('local')->get($media->path))->header('Content-Type', $media->mime_type)->header('Cache-Control', 'no-store')->header('X-Content-Type-Options', 'nosniff');
    }
}
