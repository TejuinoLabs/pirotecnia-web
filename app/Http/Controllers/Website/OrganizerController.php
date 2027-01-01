<?php

namespace App\Http\Controllers\Website;

use App\Http\Controllers\Controller;
use App\Models\WebsiteCommercialMedia;
use App\Models\WebsiteCommercialProfile;
use App\Models\WebsitePortfolioEvent;
use App\Models\WebsiteQuotationVersion;
use App\Services\Website\Organizer\CommercialContent;
use App\Services\Website\Organizer\CommercialEstimate;
use App\Services\Website\Organizer\CommercialQuotation;
use App\Services\Website\Organizer\OrganizerConfiguration;
use App\Services\Website\Organizer\OrganizerInput;
use App\Services\Website\Organizer\PackageShowcase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;

class OrganizerController extends Controller
{
    public function catalogPdf()
    {
        $query = app(PackageShowcase::class)->query();
        abort_if((clone $query)->count() > 100, 422, 'El catálogo PDF admite hasta 100 experiencias publicadas.');
        $profiles = $query->orderBy('sort_order')->orderBy('id')->get();
        $assets = DB::table('admin_media')->whereIn('id', $profiles->flatMap(fn ($p) => $p->media->pluck('admin_media_id'))->filter())->get()->keyBy('id');
        $packages = $profiles->map(function ($p) use ($assets) {
            $dto = app(PackageShowcase::class)->project($p);
            $images = [];
            foreach ($p->media->where('is_public', true)->take(3) as $m) {
                $asset = $assets[$m->admin_media_id] ?? null;
                if (! $asset || ! str_starts_with($asset->path, 'admin-media/') || ! in_array($asset->mime_type, ['image/jpeg', 'image/png']) || $asset->size > 2000000) {
                    continue;
                }if (Storage::disk('local')->exists($asset->path)) {
                    $images[] = ['src' => 'data:'.$asset->mime_type.';base64,'.base64_encode(Storage::disk('local')->get($asset->path)), 'alt' => $m->alt];
                }
            }

            return $dto + ['pdf_images' => $images];
        });

        return \Barryvdh\DomPDF\Facade\Pdf::loadView('pdf.package-catalog', ['packages' => $packages])->setPaper('a4')->setOptions(['isRemoteEnabled' => false, 'isPhpEnabled' => false])->download('Experiencias-San-Rafael.pdf')->header('Cache-Control', 'public, max-age=60');
    }

    public function form(Request $request)
    {
        abort_unless(app(CommercialContent::class)->available(), 503, 'El organizador está en actualización.');
        $issued = array_filter($request->session()->get('organizer_recovery', []), fn ($item) => $item['expires'] > now()->timestamp);
        $requestId = (string) \Illuminate\Support\Str::uuid();
        $oldId = old('request_id');
        if ($oldId && isset($issued[$oldId]) && $issued[$oldId]['owner'] === $request->user()?->id) {
            $requestId = $oldId;
        }
        $issued[$requestId] = ['expires' => now()->timestamp + 7200, 'owner' => $request->user()?->id];
        $request->session()->put('organizer_recovery', array_slice($issued, -50, null, true));
        $recoveryUrl = \Illuminate\Support\Facades\URL::temporarySignedRoute('organizer.result', now()->addHours(2), ['uuid' => $requestId]);
        $prefill = $request->validate(['package' => 'nullable|integer', 'similar' => 'nullable|integer', 'event_type_id' => 'nullable|integer|exists:event_types,id', 'experience' => 'nullable|in:packages,custom,budget', 'date' => 'nullable|date_format:Y-m-d|after_or_equal:today']);
        $presentation = app(\App\Services\Website\Organizer\OrganizerPresentation::class);
        $types = $presentation->eventTypes();
        $selected = ! empty($prefill['package']) ? WebsiteCommercialProfile::where('package_id', $prefill['package'])->where('status', 'published')->with(['media', 'eventTypes'])->firstOrFail() : null;
        $similar = ! empty($prefill['similar']) ? WebsitePortfolioEvent::whereKey($prefill['similar'])->where('status', 'published')->with(['media', 'eventType'])->firstOrFail() : null;
        // Only preselect an experience when the recorded event has one unambiguous,
        // currently public package. Never infer a price or a package from a title.
        if (! $selected && $similar?->event_id && empty($prefill['experience'])) {
            $packageIds = DB::table('event_package')->where('event_id', $similar->event_id)->pluck('package_id')
                ->push($similar->event()->value('package_id'))->filter()->unique();
            if ($packageIds->count() === 1) {
                $selected = app(PackageShowcase::class)->query()->where('package_id', $packageIds->first())->first();
            }
        }
        if (empty($prefill['event_type_id'])) {
            $candidate = $similar?->event_type_id ?? ($selected && $selected->eventTypes->count() === 1 ? $selected->eventTypes->first()->id : null);
            if ($candidate && $types->contains('id', $candidate)) {
                $prefill['event_type_id'] = $candidate;
            }
        }
        $prefill['experience'] = $prefill['experience'] ?? ($selected ? 'packages' : ($similar ? 'custom' : null));
        $selected = $selected ? app(PackageShowcase::class)->project($selected) : null;
        $similar = $similar ? app(CommercialContent::class)->publicPortfolio($similar) : null;
        $configuration = app(OrganizerConfiguration::class)->read();
        $services = DB::table('website_commercial_services')->where('published', true)->orderBy('sort_order')->get(['id', 'name', 'description', 'price_cents']);
        $modeMedia = app(PackageShowcase::class)->header();

        return response()->view('public-site.organizer.form', ['requestId' => $requestId, 'recoveryUrl' => $recoveryUrl, 'selectedPackage' => $selected, 'eventTypes' => $types, 'services' => $services, 'configuration' => $configuration, 'prefill' => $prefill, 'similar' => $similar, 'modeMedia' => $modeMedia, 'states' => app(\App\Services\Website\Organizer\OrganizerGeography::class)->states()])->header('Cache-Control', 'private, no-store');
    }

    public function submissionResult(Request $request, string $uuid, \App\Services\Website\WebsitePlatformService $platform)
    {
        abort_unless($request->hasValidSignature(), 403);
        $issued = $request->session()->get('organizer_recovery', [])[$uuid] ?? null;
        abort_unless($issued && $issued['expires'] > now()->timestamp && $issued['owner'] === $request->user()?->id, 404);
        $record = \App\Models\WebsiteEventRequest::where('uuid', $uuid)->first();
        $body = $record ? ['state' => 'registered'] + app(WebsitePlatformController::class)->confirmation($record, $platform) : ['state' => 'not_registered', 'message' => 'El envío todavía no aparece registrado. Puedes consultar de nuevo o continuar con la misma clave.'];

        return response()->json($body, $record ? 200 : 202)->withHeaders(['Cache-Control' => 'private, no-store', 'Referrer-Policy' => 'no-referrer']);
    }

    public function geography(Request $request)
    {
        $v = $request->validate(['state' => 'nullable|regex:/^[0-9]{2}$/D']);
        $catalog = app(\App\Services\Website\Organizer\OrganizerGeography::class);

        return response()->json(['items' => isset($v['state']) ? $catalog->municipalities($v['state']) : $catalog->states()])->header('Cache-Control', 'public, max-age=86400');
    }

    public function options(Request $request)
    {
        $v = $request->validate(['kind' => 'required|in:packages,references,products', 'page' => 'nullable|integer|min:1', 'event_type_id' => 'nullable|integer|exists:event_types,id', 'package_id' => 'nullable|integer|min:1', 'q' => 'nullable|string|max:100', 'ids' => 'nullable|array|max:12', 'ids.*' => 'integer|distinct|min:1']);

        return response()->json(app(\App\Services\Website\Organizer\OrganizerPresentation::class)->options($v))->header('Cache-Control', 'no-store');
    }

    public function estimate(Request $request)
    {
        $v = $request->validate(['budget' => 'nullable|regex:/^\d{1,9}(?:\.\d{1,2})?$/D', 'organizer' => 'required|array', 'state' => 'nullable|string|max:120', 'municipality' => 'nullable|string|max:120']);
        $input = app(OrganizerInput::class)->validate($v['organizer']);
        if (empty($input['flow_version'])) {
            $request->validate(['state' => 'required|string|max:120', 'municipality' => 'required|string|max:120']);
        }
        $location = ! empty($input['state_id']) ? app(\App\Services\Website\Organizer\OrganizerGeography::class)->resolve($input['state_id'], $input['municipality_id']) : ['state' => $v['state'] ?? '', 'municipality' => $v['municipality'] ?? ''];
        $budget = app(OrganizerInput::class)->budget($input, isset($v['budget']) ? (string) $v['budget'] : null);

        return response()->json(['data' => app(CommercialEstimate::class)->calculate($input + $location + ['budget' => $budget])])->header('Cache-Control', 'no-store');
    }

    public function packages(Request $request)
    {
        $filters = $request->validate(['category' => 'nullable|alpha_dash|max:180', 'event_type_id' => 'nullable|integer|exists:event_types,id', 'page' => 'nullable|integer|min:1', 'compare' => 'nullable|array|max:3', 'compare.*' => 'integer|distinct|min:1']);
        $showcase = app(PackageShowcase::class);
        $editorial = app(\App\Services\Website\Organizer\ExperienceEditorial::class);
        if (! empty($filters['category'])) {
            $category = $editorial->categories()->firstWhere('slug', $filters['category']);
            abort_unless($category && (empty($filters['event_type_id']) || (int) $filters['event_type_id'] === $category['id']), 422, 'Selecciona una categoría activa.');
            $filters['event_type_id'] = $category['id'];
        }
        if (! empty($filters['event_type_id'])) {
            abort_unless($editorial->categories()->contains('id', (int) $filters['event_type_id']), 422, 'Esta categoría no está activa.');
        }
        $data = $showcase->listing($filters) + ['editorial' => $editorial->read(), 'catalogPdfAvailable' => $editorial->pdfAvailable(), 'eventTypes' => $editorial->categories()->map(fn ($c) => (object) $c), 'headerMedia' => $showcase->header(), 'activeType' => $filters['event_type_id'] ?? null];
        if ($request->expectsJson()) {
            return response()->json(['active_type_id' => $data['activeType'], 'html' => view('public-site.organizer.experiences.results', $data)->render(), 'comparison_html' => view('public-site.organizer.experiences.comparison', $data)->render(), 'items' => $data['packages']->items(), 'comparison' => $data['comparison'], 'total' => $data['packages']->total(), 'has_packages' => $data['hasPackages'], 'unavailable_count' => $data['unavailableCount']])->header('Cache-Control', 'no-store');
        }

        return response()->view('public-site.organizer.packages', $data)->header('Cache-Control', 'no-store');
    }

    public function package(WebsiteCommercialProfile $profile, string $slug)
    {
        if (! $profile->package_id || $profile->status !== 'published') {
            return response()->view('public-site.organizer.experiences.retired', [], 404)->withHeaders(['X-Robots-Tag' => 'noindex, nofollow', 'Cache-Control' => 'no-store']);
        }
        if ($slug !== $profile->slug) {
            return redirect()->route('organizer.package', ['profile' => $profile, 'slug' => $profile->slug], 301);
        }
        $showcase = app(PackageShowcase::class);

        return response()->view('public-site.organizer.package', ['profile' => $showcase->project($profile), 'related' => $showcase->related($profile)])->header('Cache-Control', 'no-store');
    }

    public function product(WebsiteCommercialProfile $profile, string $slug)
    {
        abort_unless($profile->product_id && $profile->status === 'published', 404);
        $this->assertProductPublic($profile);
        if ($slug !== $profile->slug) {
            return redirect()->route('organizer.product', ['profile' => $profile, 'slug' => $profile->slug], 301);
        }

        $data = app(CommercialContent::class)->publicProfile($profile);
        $selection = request()->validate(['presentation_id' => 'nullable|integer|min:1']);
        if (! empty($selection['presentation_id'])) {
            $specific = collect($data['presentations'] ?? [])->firstWhere('id', (int) $selection['presentation_id']);
            abort_unless($specific, 404);
            $data['media'] = app(\App\Services\Products\ProductContentService::class)->inheritMedia($data['media'], $specific['media']);
            $data['summary'] = $specific['summary'] ?: $data['summary'];
            $data['description'] = $specific['description'] ?: $data['description'];
        }

        return response()->view('public-site.products.show', ['profile' => $data, 'related' => app(\App\Services\Products\ProductContentService::class)->relatedProducts($profile)])->header('Cache-Control', 'private, no-store');
    }

    private function assertProductPublic(WebsiteCommercialProfile $profile): void
    {
        abort_unless(app(\App\Services\PublicCatalog\PublicCatalogService::class)->settings()['enabled'] && app(\App\Services\PublicCatalog\PublicCatalogService::class)->publishedEntries()->where('product_id', $profile->product_id)->exists() && $profile->product?->active, 404);
    }

    public function gallery(Request $request)
    {
        $filters = $request->validate(['event_type_id' => 'nullable|integer|min:1', 'category' => 'nullable|string|max:100', 'year' => 'nullable|integer|between:1900,2200', 'featured' => 'nullable|boolean', 'kind' => 'nullable|in:photo,video', 'page' => 'nullable|integer|min:1']);
        $data = app(\App\Services\Website\Organizer\PortfolioGallery::class)->listing($filters, ! $request->expectsJson());
        if ($request->expectsJson()) {
            return response()->json(['html' => view('public-site.organizer.gallery.results', $data)->render(), 'total' => $data['events']->total()])->header('Cache-Control', 'no-store');
        }

        return response()->view('public-site.organizer.gallery', $data)->header('Cache-Control', 'no-store');
    }

    public function portfolio(Request $request, WebsitePortfolioEvent $portfolio, string $slug)
    {
        abort_unless($portfolio->status === 'published', 404);
        if ($slug !== $portfolio->slug) {
            return redirect()->route('organizer.portfolio', ['portfolio' => $portfolio, 'slug' => $portfolio->slug], 301);
        }
        $gallery = app(\App\Services\Website\Organizer\PortfolioGallery::class);
        if ($request->expectsJson()) {
            return response()->json(['event' => $gallery->project($portfolio)])->header('Cache-Control', 'no-store');
        }
        $related = $gallery->query()->whereKeyNot($portfolio->id)->where('event_type_id', $portfolio->event_type_id)->with(['media.asset', 'eventType'])->latest('performed_on')->limit(3)->get();

        return response()->view('public-site.organizer.portfolio', ['event' => $gallery->project($portfolio), 'related' => $related->map(fn ($p) => $gallery->project($p))])->header('Cache-Control', 'no-store');
    }

    public function portfolioVideo(WebsiteCommercialMedia $media)
    {
        abort_unless($media->is_public && $media->portfolio?->status === 'published', 404);
        $asset = $media->asset;
        abort_unless($asset && ! $asset->archived_at && $asset->rights_confirmed_at && in_array($asset->mime, ['video/mp4', 'video/webm'], true) && $asset->path && Storage::disk('local')->exists($asset->path), 404);

        return response()->file(Storage::disk('local')->path($asset->path), ['Content-Type' => $asset->mime, 'Cache-Control' => 'public, no-cache', 'X-Content-Type-Options' => 'nosniff']);
    }

    public function media(Request $request, WebsiteCommercialMedia $media, bool $preview = false)
    {
        $media->load(['profile.product', 'portfolio']);
        $parent = $media->profile ?? $media->portfolio;
        abort_unless($parent && $media->admin_media_id, 404);
        if ($preview) {
            $permission = $media->profile ? ($media->profile->product_id ? 'website.products.manage' : 'website.packages.manage') : 'website.portfolio.manage';
            app(\App\Services\Authorization\AuthorizationService::class)->authorize($request->user(), $permission);
        } else {
            abort_unless($parent->status === 'published', 404);
            if (app(\App\Services\Products\ProductContentService::class)->available()) {
                abort_unless($media->is_public, 404);
            }
            if ($media->profile?->product_id) {
                $this->assertProductPublic($media->profile);
                if ($media->presentation_id) {
                    abort_unless(\App\Models\ProductPresentation::whereKey($media->presentation_id)->where('product_id', $media->profile->product_id)->where('is_active', true)->exists(), 404);
                }
            }
        }
        $file = DB::table('admin_media')->where('id', $media->admin_media_id)->where('kind', 'image')->first();
        abort_unless($file && Storage::disk('local')->exists($file->path), 404);
        $image = $request->boolean('full') ? ['path' => Storage::disk('local')->path($file->path), 'mime_type' => $file->mime_type] : app(\App\Services\Admin\AdminMediaService::class)->productThumbnail($file);

        $response = response()->file($image['path'], ['Content-Type' => $image['mime_type'], 'X-Content-Type-Options' => 'nosniff', 'Cache-Control' => $preview ? 'private, no-store' : 'public, no-cache']);

        return $preview ? $response->setPrivate() : $response;
    }

    public function quote(Request $request, string $version)
    {
        abort_unless($request->hasValidSignature(), 403, 'El enlace no es válido o venció.');
        $v = WebsiteQuotationVersion::with('publication.request')->where('uuid', $version)->firstOrFail();

        return $this->quoteResponse($request, $v);
    }

    public function quoteResponse(Request $request, WebsiteQuotationVersion $v)
    {
        $snapshot = $v->snapshot;
        unset($snapshot['_input_hash']);
        $p = $v->publication;
        $eligible = $p->current_version === $v->number && $p->commercial_status === 'sent' && $v->valid_until->isFuture() && in_array($p->request->status, ['quotation_sent', 'negotiating'], true);
        if ($request->boolean('pdf')) {
            return \Barryvdh\DomPDF\Facade\Pdf::loadView('pdf.commercial-quotation', ['quote' => $snapshot, 'version' => $v, 'eligible' => $eligible])->setPaper('a4')->setOptions(['isRemoteEnabled' => false, 'isPhpEnabled' => false])->download($snapshot['folio'].'.pdf')->withHeaders(['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex, nofollow']);
        }

        return response()->view('public-site.organizer.quote', ['quote' => $snapshot, 'version' => $v, 'eligible' => $eligible, 'status' => $p->commercial_status])->withHeaders(['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex, nofollow, noarchive', 'Referrer-Policy' => 'no-referrer']);
    }

    public function answer(Request $request, string $version)
    {
        abort_unless($request->hasValidSignature(), 403);
        $v = WebsiteQuotationVersion::where('uuid', $version)->firstOrFail();
        app(CommercialQuotation::class)->respond($v, $request->all(), null, true);

        return redirect()->to($request->fullUrl())->with('status', 'Registramos tu respuesta. El equipo continuará la revisión profesional.');
    }
}
