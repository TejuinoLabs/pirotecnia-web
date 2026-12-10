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
        $section = (string) $request->query('section', 'general');
        abort_unless(array_key_exists($section, PublicWebsiteService::SECTIONS), 404);
        $records = WebsiteContent::where('section', $section)->orderByDesc('id')->paginate(12)->withQueryString();
        $editing = $request->filled('edit') ? WebsiteContent::where('section', $section)->findOrFail($request->integer('edit')) : null;
        if (! $editing && in_array($section, PublicWebsiteService::SINGLETONS, true)) {
            $editing = WebsiteContent::where('section', $section)->first();
        }
        $editing?->load(['editor', 'approver', 'publishedVersion']);
        $history = $editing ? $editing->versions()->with('actor')->orderByDesc('number')->paginate(10, ['*'], 'history_page')->withQueryString() : null;
        $legacyHistory = $editing ? DB::table('inventory_audits')->where('entity_type', 'website_content')->where('entity_id', $editing->id)->orderByDesc('id')->paginate(10, ['*'], 'audit_page')->withQueryString() : collect();

        return view('panel.website.index', ['section' => $section, 'sections' => PublicWebsiteService::SECTIONS, 'records' => $records, 'editing' => $editing, 'fields' => WebsiteContentRequest::fields($section), 'history' => $history, 'legacyHistory' => $legacyHistory]);
    }

    public function media(Request $request, WebsiteContent $content, PublicWebsiteService $website)
    {
        app(AuthorizationService::class)->authorize($request->user(), 'settings.manage');
        if ($request->filled('version')) {
            $version = $content->versions()->findOrFail($request->integer('version'));
            $content->setRawAttributes($version->snapshot);
        }
        abort_unless($website->mediaUrl($content), 404);

        $response = response()->file(Storage::disk('local')->path($content->media_path), [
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

    public function preview(Request $request, WebsiteContent $content)
    {
        app(AuthorizationService::class)->authorize($request->user(), 'settings.manage');
        $version = $request->filled('version') ? $content->versions()->findOrFail($request->integer('version')) : null;
        if ($version) {
            $content->setRawAttributes($version->snapshot);
        }

        return response()->view('panel.website.preview', compact('content', 'version'))->header('Cache-Control', 'private, no-store')->header('X-Robots-Tag', 'noindex, nofollow');
    }
}
