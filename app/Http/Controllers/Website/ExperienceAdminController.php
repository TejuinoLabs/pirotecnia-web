<?php

namespace App\Http\Controllers\Website;

use App\Http\Controllers\Controller;
use App\Models\Package;
use App\Models\WebsiteCommercialProfile;
use App\Models\WebsiteMediaAsset;
use App\Services\Authorization\AuthorizationService;
use App\Services\Website\Organizer\CommercialContent;
use App\Services\Website\Organizer\ExperienceEditorial;
use App\Services\Website\Organizer\ExperienceManager;
use App\Services\Website\WebsiteSettings;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class ExperienceAdminController extends Controller
{
    public function index(Request $r, ExperienceManager $manager, ExperienceEditorial $editorial)
    {
        return response()->view('panel.organizer.experiences.index', ['packages' => $manager->listing($r->user(), $r->query()), 'categories' => $editorial->categories(false), 'availablePackages' => Package::whereDoesntHave('commercialProfile')->orderBy('name')->limit(100)->get(['id', 'name']), 'tab' => 'experiences'])->header('Cache-Control', 'private, no-store');
    }

    public function create(Request $r)
    {
        app(AuthorizationService::class)->authorize($r->user(), 'website.packages.manage');
        app(AuthorizationService::class)->authorize($r->user(), 'packages.manage');
        $v = $r->validate(['name' => 'required|string|max:255', 'package_id' => 'nullable|integer|exists:packages,id']);
        $id = DB::transaction(function () use ($v, $r) {
            $p = ! empty($v['package_id']) ? Package::whereKey($v['package_id'])->lockForUpdate()->firstOrFail() : Package::forceCreate(['name' => $v['name'], 'price' => '0.00', 'status' => 'active']);
            abort_if($p->commercialProfile()->exists(), 409, 'Este paquete ya tiene una ficha comercial. Ábrela desde el listado.');
            $profile = WebsiteCommercialProfile::create(['package_id' => $p->id, 'name' => $v['name'], 'slug' => \Illuminate\Support\Str::slug($v['name']), 'status' => 'draft', 'price_mode' => 'quote', 'show_price' => false, 'revision' => 0, 'updated_by' => $r->user()->id]);
            app(\App\Services\Inventory\AuditService::class)->record($r->user()->id, 'website.experience.created', 'website_commercial_profile', $profile->id, ['package_id' => $p->id]);

            return $p->id;
        });

        return redirect()->route('organizer.experiences.edit', ['package' => $id]);
    }

    public function edit(Request $r, int $package, ExperienceEditorial $editorial)
    {
        $profile = app(CommercialContent::class)->profile($r->user(), 'package', $package);
        $profile->load(['media.asset', 'eventTypes', 'package.currentVersion']);
        $state = app(\App\Services\Website\Organizer\ExperienceEditorState::class);
        $old = $r->session()->getOldInput();

        return response()->view('panel.organizer.experiences.edit', ['experienceWorkspace' => true, 'editorState' => $state->read($profile, isset($old['revision']) ? $old : null), 'publishedState' => $state->read($profile, []), 'profile' => $profile, 'subject' => $profile->package, 'availablePackages' => Package::whereDoesntHave('commercialProfile')->where('id', '!=', $package)->orderBy('name')->limit(100)->get(['id', 'name']), 'categories' => $editorial->categories(false), 'visualCategories' => app(\App\Services\Website\Organizer\OrganizerConfiguration::class)->read()['visual_categories'], 'tab' => 'experiences'])->header('Cache-Control', 'private, no-store');
    }

    public function relink(Request $r, int $package)
    {
        $auth = app(AuthorizationService::class);
        $auth->authorize($r->user(), 'website.packages.manage');
        $auth->authorize($r->user(), 'packages.manage');
        $v = $r->validate(['revision' => 'required|integer|min:0', 'package_id' => 'required|integer|exists:packages,id']);
        DB::transaction(function () use ($r, $package, $v) {
            // Lock subject identities in a stable order before their commercial extension.
            $subjects = Package::whereIn('id', [$package, $v['package_id']])->orderBy('id')->lockForUpdate()->get()->keyBy('id');
            $p = WebsiteCommercialProfile::where('package_id', $package)->lockForUpdate()->firstOrFail();
            abort_unless((int) $p->revision === (int) $v['revision'], 409, 'La experiencia cambió. Recarga antes de vincularla.');
            abort_unless($p->status === 'draft' && ! $subjects[$package]->current_version_id && ! DB::table('event_package')->where('package_id', $package)->exists() && ! \App\Models\WebsiteEventRequest::where('package_id', $package)->exists(), 422, 'Solo se puede cambiar el vínculo de un borrador sin versiones, solicitudes ni contratos. Las experiencias con historial conservan su identidad.');
            abort_if(WebsiteCommercialProfile::where('package_id', $v['package_id'])->exists(), 422, 'El paquete elegido ya tiene una experiencia.');
            $p->update(['package_id' => (int) $v['package_id'], 'revision' => (int) $p->revision + 1, 'updated_by' => $r->user()->id]);
            app(\App\Services\Inventory\AuditService::class)->record($r->user()->id, 'website.experience.relinked', 'website_commercial_profile', $p->id, ['previous_package_id' => $package, 'package_id' => (int) $v['package_id']]);
        });

        return redirect()->route('organizer.experiences.edit', ['package' => $v['package_id']])->with('status', 'Vínculo operativo actualizado.');
    }

    public function save(\App\Http\Requests\Website\ExperienceEditorRequest $r, int $package, ExperienceManager $manager)
    {
        $profile = $manager->save($r->user(), $package, $r->all());

        if ($r->expectsJson()) {
            return response()->json(['editor' => app(\App\Services\Website\Organizer\ExperienceEditorState::class)->read($profile), 'revision' => (int) $profile->revision, 'status' => $profile->status, 'draft' => (bool) $profile->experience_draft, 'message' => $r->input('mode') === 'draft' ? 'Cambios guardados. La versión pública sigue igual.' : 'Experiencia publicada.', 'version' => Package::findOrFail($package)->currentVersion?->number, 'preview_url' => route('organizer.experiences.preview', ['package' => $package])])->header('Cache-Control', 'private, no-store');
        }

        return back()->with('status', $r->input('mode') === 'draft' ? 'Borrador guardado. La versión pública sigue igual.' : 'Experiencia publicada.')->with('experience_saved', $profile->id);
    }

    public function state(Request $r, int $profile, ExperienceManager $manager)
    {
        $v = $r->validate(['revision' => 'required|integer|min:0', 'status' => 'required|in:hidden,archived']);
        $manager->state($r->user(), $profile, (int) $v['revision'], $v['status']);

        return back()->with('status', 'Estado de la experiencia actualizado.');
    }

    public function configuration(Request $r, ExperienceEditorial $editorial)
    {
        app(AuthorizationService::class)->authorize($r->user(), 'website.organizer.configure');

        return response()->view('panel.organizer.experiences.configuration', ['editorial' => $editorial->read(), 'categories' => $editorial->categories(false), 'revision' => app(WebsiteSettings::class)->read()['revision'], 'tab' => 'experiences'])->header('Cache-Control', 'private, no-store');
    }

    public function saveConfiguration(Request $r, ExperienceEditorial $editorial)
    {
        $editorial->save($r->user(), $r->all(), $r->file('pdf'));

        return back()->with('status', 'Escaparate, categorías y catálogo guardados.');
    }

    public function preview(Request $r, int $package)
    {
        $profile = app(CommercialContent::class)->profile($r->user(), 'package', $package);
        $dto = app(\App\Services\Website\Organizer\ExperienceEditorState::class)->preview($profile);
        $data = ['profile' => $dto, 'related' => collect(), 'preview' => true, 'tab' => 'experiences'];

        return response()->view($r->boolean('embedded') ? 'panel.organizer.experiences.preview-frame' : 'panel.organizer.experiences.preview', $data)->withHeaders(['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex, nofollow', 'Referrer-Policy' => 'no-referrer']);
    }

    public function livePreview(\App\Http\Requests\Website\ExperienceEditorRequest $r, int $package, ExperienceManager $manager)
    {
        $profile = app(CommercialContent::class)->profile($r->user(), 'package', $package);
        $input = $manager->validateInput($r->all());
        app(\App\Services\Website\Organizer\ExperienceEditorMedia::class)->authorizeChanges($r->user(), $profile, $input);
        app(\App\Services\Website\Organizer\ExperienceEditorMedia::class)->validateSelections($input);
        app(\App\Services\Website\Organizer\ExperienceEditorMedia::class)->validateKeys($profile, $input);
        $dto = app(\App\Services\Website\Organizer\ExperienceEditorState::class)->preview($profile, $input);

        return response()->json(['html' => view('panel.organizer.experiences.preview-frame', ['profile' => $dto, 'preview' => true])->render()])->withHeaders(['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex, nofollow']);
    }

    public function publicMedia(Request $r, WebsiteMediaAsset $asset, ExperienceEditorial $editorial)
    {
        abort_unless($editorial->asset($asset->id), 404);

        $path = $asset->path;
        $width = $r->validate(['width' => 'nullable|integer|in:640,1280'])['width'] ?? 1280;
        if (! $r->boolean('full') && str_ends_with($path, '.webp')) {
            $candidate = str_replace('.webp', '-'.$width.'.webp', $path);
            if (Storage::disk('local')->exists($candidate)) {
                $path = $candidate;
            }
        }

        return response()->file(Storage::disk('local')->path($path), ['Content-Type' => $asset->mime, 'Cache-Control' => 'public, no-cache', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function video(WebsiteMediaAsset $asset)
    {
        abort_unless(! $asset->archived_at && $asset->rights_confirmed_at && in_array($asset->mime, ['video/mp4', 'video/webm'], true) && $asset->path && Storage::disk('local')->exists($asset->path), 404);
        abort_unless(\App\Models\WebsiteCommercialMedia::where('media_asset_id', $asset->id)->where('is_public', true)->whereHas('profile', fn ($p) => $p->whereNotNull('package_id')->where('status', 'published'))->exists(), 404);

        return response()->file(Storage::disk('local')->path($asset->path), ['Content-Type' => $asset->mime, 'Cache-Control' => 'public, no-cache', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function pdf(Request $r, ExperienceEditorial $editorial)
    {
        if ($r->boolean('preview')) {
            abort_unless($r->user(), 403);
            app(AuthorizationService::class)->authorize($r->user(), 'website.organizer.configure');
        } else {
            abort_unless($editorial->pdfAvailable(), 404);
        }
        $path = $editorial->read()['pdf_path'];
        abort_unless($path && Storage::disk('local')->exists($path), 404);
        $headers = ['Content-Type' => 'application/pdf', 'Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff', 'Content-Security-Policy' => "sandbox; default-src 'none'"];

        return $r->boolean('preview') ? response()->file(Storage::disk('local')->path($path), $headers) : response()->download(Storage::disk('local')->path($path), 'Catalogo-Experiencias-San-Rafael.pdf', $headers);
    }
}
