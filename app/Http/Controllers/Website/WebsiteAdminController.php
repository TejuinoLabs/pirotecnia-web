<?php

namespace App\Http\Controllers\Website;

use App\Http\Controllers\Controller;
use App\Http\Requests\Website\WebsiteContentRequest;
use App\Models\WebsiteContent;
use App\Services\Authorization\AuthorizationService;
use App\Services\Website\PublicWebsiteService;
use App\Services\Website\WebsiteContentService;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class WebsiteAdminController extends Controller
{
    public function index(Request $request)
    {
        app(AuthorizationService::class)->authorize($request->user(), 'settings.manage');
        if (! $request->has('section')) {
            return view('panel.website.manager.overview', app(\App\Services\Website\WebsiteManager::class)->overview($request->user()) + ['section' => 'overview']);
        }
        $section = $request->validate(['section' => 'required|string', 'q' => 'nullable|string|max:100', 'state' => 'nullable|in:draft,review,approved,published,scheduled', 'kind' => 'nullable|in:image,video', 'new' => 'nullable|boolean', 'ordering' => 'nullable|boolean'])['section'];
        abort_unless(array_key_exists($section, PublicWebsiteService::SECTIONS), 404);
        $records = WebsiteContent::where('section', $section)->with(['publishedVersion', 'editor'])->when($request->filled('q'), fn ($q) => $q->where(fn ($q) => $q->where('title', 'like', '%'.$request->input('q').'%')->orWhere('payload', 'like', '%'.$request->input('q').'%')))->when($request->filled('state'), fn ($q) => $q->where('status', $request->input('state')))->when($request->input('kind') === 'image', fn ($q) => $q->where('media_mime', 'like', 'image/%'))->when($request->input('kind') === 'video', fn ($q) => $q->where(fn ($q) => $q->where('media_mime', 'like', 'video/%')->orWhereNotNull('payload->video_url')))->orderByRaw(DB::connection()->getDriverName() === 'sqlite' ? "COALESCE(CAST(json_extract(payload, '$.sort_order') AS INTEGER),0)" : "COALESCE(CAST(JSON_UNQUOTE(JSON_EXTRACT(payload, '$.sort_order')) AS SIGNED),0)")->orderBy('id')->paginate($request->boolean('ordering') ? 50 : 12)->withQueryString();
        $editing = $request->filled('edit') ? WebsiteContent::where('section', $section)->findOrFail($request->integer('edit')) : null;
        if (! $editing && in_array($section, PublicWebsiteService::SINGLETONS, true)) {
            $editing = WebsiteContent::where('section', $section)->first();
        }
        $editing?->load(['editor', 'approver', 'publishedVersion']);
        $history = $editing ? $editing->versions()->with('actor')->orderByDesc('number')->paginate(10, ['*'], 'history_page')->withQueryString() : null;
        $legacyHistory = $editing ? DB::table('inventory_audits')->where('entity_type', 'website_content')->where('entity_id', $editing->id)->orderByDesc('id')->paginate(10, ['*'], 'audit_page')->withQueryString() : collect();

        return view('panel.website.index', ['section' => $section, 'sections' => PublicWebsiteService::SECTIONS, 'records' => $records, 'editing' => $editing, 'fields' => WebsiteContentRequest::fields($section), 'history' => $history, 'legacyHistory' => $legacyHistory, 'showEditor' => (bool) $editing || $request->boolean('new') || in_array($section, PublicWebsiteService::SINGLETONS, true) || (old('section') === $section && session()->hasOldInput()), 'suggestions' => collect(app(\App\Services\Website\CorporateWebsiteSeed::class)->records())->firstWhere('section', $section), 'weekly' => $section === 'hours' ? app(PublicWebsiteService::class)->published()['entries']['hours'] : []]);
    }

    public function media(Request $request, WebsiteContent $content, PublicWebsiteService $website)
    {
        app(AuthorizationService::class)->authorize($request->user(), 'settings.manage');
        if ($request->filled('version')) {
            $version = $content->versions()->findOrFail($request->integer('version'));
            $content->setRawAttributes($version->snapshot);
        }
        abort_unless($website->mediaUrl($content), 404);

        $path = Storage::disk('local')->path($content->media_path);
        $mime = $content->media_mime;
        if ($request->has('w')) {
            $v = $request->validate(['w' => 'required|in:640,1280']);
            $variant = str_replace('.webp', '-'.$v['w'].'.webp', $content->media_path);
            if (str_ends_with($content->media_path, '.webp') && Storage::disk('local')->exists($variant)) {
                $path = Storage::disk('local')->path($variant);
            }
        }
        $response = response()->file($path, [
            'Content-Type' => $content->media_mime,
            'Cache-Control' => 'private, no-store',
            'X-Content-Type-Options' => 'nosniff',
            'X-Robots-Tag' => 'noindex, nofollow',
        ]);
        $response->setPrivate();

        return $response;
    }

    public function store(WebsiteContentRequest $request, WebsiteContentService $service)
    {
        $content = $service->save($request->user(), $request->validated(), $request->file('media'));

        if ($request->expectsJson() && $request->filled('request_id')) {
            return response()->json(['data' => $this->editorState($content)])->header('Cache-Control', 'private, no-store');
        }
        if ($request->input('action') === 'preview') {
            return redirect()->route('settings.website.preview', $content);
        }
        if ($request->input('action') === 'draft' && $request->filled('return_section')) {
            $target = ['section' => $request->input('return_section')];
            if ($request->filled('return_edit')) {
                $target['edit'] = WebsiteContent::where('section', $target['section'])->findOrFail($request->integer('return_edit'))->id;
            }

            return redirect()->route('settings.website.index', $target)->with('status', 'Borrador guardado antes de cambiar de sección.');
        }
        $message = match ($request->input('action')) {
            'approve' => 'Revisión aprobada. Puedes publicar estos cambios.',
            'publish' => 'Cambios publicados correctamente.',
            'unpublish' => 'Contenido retirado del sitio. El borrador y su historial se conservan.',
            'restore' => 'Versión recuperada como borrador. Requiere una nueva aprobación.',
            'review' => 'Contenido enviado a revisión. La versión pública no cambió.',
            default => 'Borrador guardado. La versión pública no cambió.',
        };

        return redirect()->route('settings.website.index', ['section' => $content->section, 'edit' => $content->id])->with('status', $message);
    }

    public function editorState(WebsiteContent $content): array
    {
        $content->load('publishedVersion');

        return ['id' => $content->id, 'revision' => $content->revision, 'status' => $content->status, 'approved' => app(WebsiteContentService::class)->isApproved($content), 'has_media' => (bool) $content->media_path, 'requires_evidence' => WebsiteContentService::requiresEvidence($content), 'published_revision' => $content->publishedVersion?->number, 'live' => app(PublicWebsiteService::class)->publishedRecord($content) !== null, 'edit_url' => route('settings.website.index', ['section' => $content->section, 'edit' => $content->id]), 'preview_url' => route('settings.website.preview', $content)];
    }

    public function reorder(Request $r, \App\Services\Website\WebsiteManager $manager)
    {
        $manager->reorder($r->user(), $r->all());

        return response()->json(['message' => 'Orden guardado como borrador. Revisa y publica los cambios para actualizar el sitio.']);
    }

    public function products(Request $r)
    {
        app(AuthorizationService::class)->authorize($r->user(), 'website.products.manage');
        $v = $r->validate(['q' => 'nullable|string|max:100']);

        return view('panel.website.manager.products', ['section' => 'products', 'products' => \App\Models\Product::with('commercialProfile.media')->whereNull('catalog_parent_id')->when(filled($v['q'] ?? null), fn ($q) => $q->where('name', 'like', '%'.$v['q'].'%'))->orderBy('name')->paginate(24)->withQueryString()]);
    }

    public function visualPreview(Request $r, PublicWebsiteService $website)
    {
        app(AuthorizationService::class)->authorize($r->user(), 'settings.manage');
        $v = $r->validate(['section' => 'required|in:hero,general', 'id' => 'nullable|integer']);
        $content = ! empty($v['id']) ? WebsiteContent::where('section', $v['section'])->findOrFail($v['id']) : new WebsiteContent(['id' => 0, 'section' => $v['section'], 'payload' => []]);
        $site = $website->preview($content);
        $seo = app(WebsitePageController::class)->seo($site);
        $seo['noindex'] = true;

        return response()->view('landing-page', ['site' => $site, 'seo' => $seo, 'previewContent' => $content, 'managerPreview' => true, 'availabilityPreview' => [], 'publicCatalogEnabled' => app(\App\Services\PublicCatalog\PublicCatalogService::class)->settings()['enabled']])->withHeaders(['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex, nofollow', 'Referrer-Policy' => 'no-referrer']);
    }

    public function preview(Request $request, WebsiteContent $content, PublicWebsiteService $website)
    {
        app(AuthorizationService::class)->authorize($request->user(), 'settings.manage');
        $version = $request->filled('version') ? $content->versions()->findOrFail($request->integer('version')) : null;
        if ($version) {
            $content->setRawAttributes($version->snapshot);
        }

        $site = $website->preview($content, $version?->id);
        $seo = app(WebsitePageController::class)->seo($site);
        $seo['noindex'] = true;
        $data = [
            'site' => $site, 'seo' => $seo, 'previewContent' => $content,
            'availabilityPreview' => app(\App\Services\Website\PublicAvailability::class)->between(now(config('public-website.timezone'))->startOfDay(), now(config('public-website.timezone'))->addDays(6)->endOfDay()),
            'publicCatalogEnabled' => app(\App\Services\PublicCatalog\PublicCatalogService::class)->settings()['enabled'],
        ];
        $view = 'landing-page';
        if ($content->section === 'legal') {
            $view = 'public-site.legal';
            $data['document'] = collect($site['entries']['legal'])->firstWhere('id', $content->id);
            $data['title'] = $content->title ?: 'Documento en borrador';
        }

        return response()->view($view, $data)->header('Cache-Control', 'private, no-store')->header('X-Robots-Tag', 'noindex, nofollow')->header('Referrer-Policy', 'no-referrer');
    }
}
