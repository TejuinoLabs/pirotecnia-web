<?php

namespace App\Http\Controllers\Website;

use App\Http\Controllers\Controller;
use App\Models\EventType;
use App\Models\Package;
use App\Models\Product;
use App\Models\User;
use App\Models\WebsiteCommercialProfile;
use App\Models\WebsiteEventRequest;
use App\Models\WebsitePortfolioEvent;
use App\Models\WebsiteQuotationVersion;
use App\Services\Authorization\AuthorizationService;
use App\Services\Website\Organizer\CommercialContent;
use App\Services\Website\Organizer\CommercialQuotation;
use App\Services\Website\Organizer\CommercialRequests;
use App\Services\Website\Organizer\ConvertCommercialRequest;
use App\Services\Website\Organizer\OrganizerConfiguration;
use App\Services\Website\Organizer\PackageShowcase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;

class OrganizerAdminController extends Controller
{
    private function permit(Request $r, string $p): void
    {
        app(AuthorizationService::class)->authorize($r->user(), $p);
    }

    public function index(Request $r)
    {
        $tabs = ['requests' => 'website.requests.view', 'portfolio' => 'website.portfolio.manage', 'packages' => 'website.packages.manage', 'configuration' => 'website.organizer.configure'];
        $default = collect($tabs)->keys()->first(fn ($key) => app(AuthorizationService::class)->allows($r->user(), $tabs[$key])) ?? 'requests';
        $tab = $r->query('tab', $default);
        $permission = match ($tab) {
            'requests' => 'website.requests.view','portfolio' => 'website.portfolio.manage','packages' => 'website.packages.manage','configuration' => 'website.organizer.configure',default => abort(404)
        };
        $this->permit($r, $permission);
        $data = ['tab' => $tab, 'eventTypes' => EventType::orderBy('name')->get(), 'configuration' => app(OrganizerConfiguration::class)->read(), 'settingsRevision' => app(\App\Services\Website\WebsiteSettings::class)->read()['revision']];
        if ($tab === 'requests') {
            $data['requests'] = app(CommercialRequests::class)->inbox($r->user(), $r->query());
            $data['newCount'] = WebsiteEventRequest::where('status', 'received')->count();
            $data['record'] = $r->filled('request') ? WebsiteEventRequest::with(['eventType', 'package', 'quotationPublication.versions'])->findOrFail($r->integer('request')) : null;
            $data['history'] = $data['record'] ? DB::table('website_request_history')->where('request_id', $data['record']->id)->orderBy('id')->get() : collect();
            $data['staff'] = User::where('status', 'active')->orderBy('name')->get(['id', 'name', 'status', 'role_id'])->filter(fn ($u) => app(AuthorizationService::class)->allows($u, 'website.requests.view'));
            $data['packages'] = Package::orderBy('name')->get(['id', 'name']);
        } elseif ($tab === 'portfolio') {
            $data['portfolio'] = WebsitePortfolioEvent::with(['media', 'eventType'])->withCount(['media as photos_count' => fn ($q) => $q->whereNotNull('admin_media_id'), 'media as videos_count' => fn ($q) => $q->whereNotNull('video_url')])->latest('id')->paginate(20)->withQueryString();
        } elseif ($tab === 'packages') {
            $data['packages'] = Package::with('commercialProfile.media')->orderBy('name')->paginate(20)->withQueryString();
        } else {
            $data['publishedProfiles'] = WebsiteCommercialProfile::whereNotNull('package_id')->where('status', 'published')->orderBy('name')->get(['id', 'name']);
            $data['services'] = DB::table('website_commercial_services')->orderBy('sort_order')->paginate(20);
            $data['notificationStaff'] = User::where('status', 'active')->get()->filter(fn ($u) => app(AuthorizationService::class)->allows($u, 'website.requests.view'));
        }

        return response()->view('panel.organizer.index', $data)->header('Cache-Control', 'private, no-store');
    }

    public function profile(Request $r, string $kind, int $subject)
    {
        $profile = app(CommercialContent::class)->profile($r->user(), $kind, $subject);
        if ($kind === 'package') {
            return app(ExperienceAdminController::class)->edit($r, $subject, app(\App\Services\Website\Organizer\ExperienceEditorial::class));
        }
        if ($kind === 'product' && app(\App\Services\Products\ProductContentService::class)->available() && app(\App\Services\Authorization\AuthorizationService::class)->allows($r->user(), 'products.manage')) {
            return redirect()->route('products.edit', ['id' => $subject]);
        }
        $profile->load(['media', 'eventTypes']);
        $name = $kind === 'product' ? Product::findOrFail($subject)->display_name : Package::findOrFail($subject)->name;

        return view('panel.organizer.profile', ['profile' => $profile, 'kind' => $kind, 'subject' => $subject, 'subjectName' => $name, 'eventTypes' => EventType::orderBy('name')->get(), 'configuration' => app(OrganizerConfiguration::class)->read()]);
    }

    public function saveProfile(Request $r, string $kind, int $subject)
    {
        app(CommercialContent::class)->profile($r->user(), $kind, $subject);
        $r->validate(['images' => 'nullable|array|max:20']);
        app(CommercialContent::class)->saveProfile($r->user(), $kind, $subject, $this->profileInput($r), $r->file('images', []));

        return back()->with('status', 'Contenido comercial guardado.');
    }

    private function profileInput(Request $r): array
    {
        $v = $r->all();
        $r->validate(['feature_lines' => 'nullable|string|max:8000']);
        $v['features'] = array_values(array_filter(array_map('trim', preg_split('/\R/u', (string) $r->input('feature_lines', '')))));
        $v['event_type_ids'] = $r->input('event_type_ids', []);

        return $v;
    }

    public function previewProfile(Request $r, WebsiteCommercialProfile $profile)
    {
        app(CommercialContent::class)->profile($r->user(), $profile->product_id ? 'product' : 'package', $profile->product_id ?? $profile->package_id);

        if ($profile->product_id) {
            return response()->view('public-site.products.show', ['profile' => app(CommercialContent::class)->publicProfile($profile, true), 'related' => [], 'preview' => true])->withHeaders(['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex, nofollow']);
        }

        return response()->view('public-site.organizer.package', ['profile' => app(PackageShowcase::class)->project($profile, true), 'related' => collect(), 'preview' => true])->withHeaders(['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex, nofollow']);
    }

    public function portfolio(Request $r, ?int $id = null)
    {
        $this->permit($r, 'website.portfolio.manage');
        $p = $id ? WebsitePortfolioEvent::with('media')->findOrFail($id) : new WebsitePortfolioEvent(['revision' => 0, 'status' => 'draft']);

        return view('panel.organizer.portfolio', ['portfolio' => $p, 'eventTypes' => EventType::orderBy('name')->get(), 'configuration' => app(OrganizerConfiguration::class)->read()]);
    }

    public function savePortfolio(Request $r, ?int $id = null)
    {
        $this->permit($r, 'website.portfolio.manage');
        $r->validate(['video_lines' => 'nullable|string|max:32000', 'images' => 'nullable|array|max:20']);
        $v = $r->all();
        $v['videos'] = array_values(array_filter(array_map('trim', preg_split('/\R/u', (string) $r->input('video_lines', '')))));
        $p = app(CommercialContent::class)->savePortfolio($r->user(), $id, $v, $r->file('images', []));

        return redirect()->route('organizer.admin.portfolio.edit', ['id' => $p->id])->with('status', 'Portafolio guardado.');
    }

    public function previewPortfolio(Request $r, WebsitePortfolioEvent $portfolio)
    {
        $this->permit($r, 'website.portfolio.manage');

        return response()->view('public-site.organizer.portfolio', ['event' => app(CommercialContent::class)->publicPortfolio($portfolio, true), 'related' => collect(), 'preview' => true])->withHeaders(['Cache-Control' => 'private, no-store', 'X-Robots-Tag' => 'noindex, nofollow']);
    }

    public function media(Request $r, \App\Models\WebsiteCommercialMedia $media)
    {
        return app(OrganizerController::class)->media($r, $media, true);
    }

    public function review(Request $r, int $id)
    {
        app(CommercialRequests::class)->review($r->user(), $id, $r->all());

        return back()->with('status', 'Seguimiento actualizado.');
    }

    public function quote(Request $r, int $id)
    {
        $this->permit($r, 'website.requests.view');
        $this->permit($r, 'website.quotes.manage');
        $r->validate(['items' => 'required|array|max:30', 'items.*' => 'array']);
        $v = app(CommercialQuotation::class)->publish($r->user(), $id, array_replace($r->all(), ['items' => array_values(array_filter($r->input('items', []), fn ($i) => filled($i['description'] ?? null) || filled($i['amount'] ?? null)))]));

        return redirect('/panel/organizador?request='.$id)->with('status', 'Cotización V'.$v->number.' publicada. Comparte el enlace autorizado.');
    }

    public function viewQuote(Request $r, string $version)
    {
        $this->permit($r, 'website.requests.view');
        $this->permit($r, 'website.quotes.manage');
        $v = WebsiteQuotationVersion::with('publication.request')->where('uuid', $version)->firstOrFail();

        return app(OrganizerController::class)->quoteResponse($r, $v);
    }

    public function convert(Request $r, int $id)
    {
        $event = app(ConvertCommercialRequest::class)->convert($r->user(), $id, $r->all());

        return back()->with('status', 'Propuesta #'.$event->id.' vinculada a Eventos. Sigue pendiente de revisión; no se reservó inventario.');
    }

    public function configuration(Request $r)
    {
        $this->permit($r, 'website.organizer.configure');
        $r->validate(['portfolio_categories_lines' => 'nullable|string|max:4200', 'visual_categories_lines' => 'nullable|string|max:4200', 'video_hosts_lines' => 'nullable|string|max:5100']);
        $v = $r->all();
        $r->validate(['palette_lines' => 'nullable|string|max:2000', 'style_lines' => 'nullable|string|max:2200', 'moment_lines' => 'nullable|string|max:2200', 'budget_bands' => 'nullable|array|max:24', 'budget_bands.*.id' => 'nullable|alpha_dash|max:60', 'budget_bands.*.label' => 'nullable|string|max:100', 'budget_bands.*.min' => 'nullable|regex:/^\d{1,9}(?:\.\d{1,2})?$/D', 'budget_bands.*.max' => 'nullable|regex:/^\d{1,9}(?:\.\d{1,2})?$/D']);
        if ($r->has('palette_lines')) {
            $v['palette'] = array_map(function ($line) {
                $parts = array_map('trim', explode('|', $line));

                return ['name' => $parts[0], 'hex' => $parts[1] ?? ''];
            }, array_values(array_filter(preg_split('/\R/u', (string) $r->input('palette_lines')))));
        }
        foreach (['styles' => 'style_lines', 'moment_options' => 'moment_lines'] as $key => $field) {
            if ($r->has($field)) {
                $v[$key] = array_values(array_filter(array_map('trim', preg_split('/\R/u', (string) $r->input($field)))));
            }
        }
        if ($r->has('budget_bands')) {
            $v['budget_bands'] = array_values(array_map(fn ($band) => ['id' => ($band['id'] ?? null) ?: (string) \Illuminate\Support\Str::uuid(), 'label' => $band['label'] ?? '', 'min_cents' => \App\Services\Commercial\Fixed::parse($band['min'] ?? '0'), 'max_cents' => \App\Services\Commercial\Fixed::parse($band['max'] ?? '0')], array_filter($r->input('budget_bands'), fn ($band) => filled($band['label'] ?? null) || filled($band['max'] ?? null))));
        }
        foreach (['portfolio_categories', 'visual_categories', 'video_hosts'] as $key) {
            $v[$key] = array_values(array_filter(array_map('trim', preg_split('/\R/u', (string) $r->input($key.'_lines', '')))));
        }
        $rates = $r->validate(['travel_rates' => 'nullable|array|max:100', 'travel_rates.*' => 'array', 'travel_rates.*.state' => 'nullable|string|max:120', 'travel_rates.*.municipality' => 'nullable|string|max:120', 'travel_rates.*.price' => ['nullable', 'string', 'regex:/^\d{1,9}(?:\.\d{1,2})?$/D']])['travel_rates'] ?? [];
        $v['travel_rates'] = array_values(array_map(fn ($rate) => ['state' => $rate['state'] ?? null, 'municipality' => $rate['municipality'] ?? null, 'price_cents' => isset($rate['price']) ? \App\Services\Commercial\Fixed::parse($rate['price']) : null], array_filter($rates, fn ($rate) => filled($rate['state'] ?? null) || filled($rate['municipality'] ?? null) || filled($rate['price'] ?? null))));
        $v['notification_user_ids'] = $r->input('notification_user_ids', []);
        app(OrganizerConfiguration::class)->save($r->user(), $v);

        return back()->with('status', 'Configuración guardada.');
    }

    public function service(Request $r)
    {
        $this->permit($r, 'website.organizer.configure');
        $v = $r->validate(['id' => 'nullable|integer|exists:website_commercial_services,id', 'revision' => 'required|integer|min:0', 'name' => 'required|string|max:255', 'description' => 'nullable|string|max:1000', 'price' => ['nullable', 'string', 'regex:/^\d{1,9}(?:\.\d{1,2})?$/D'], 'published' => 'required|boolean', 'sort_order' => 'required|integer|min:0|max:100000']);
        if ($v['published']) {
            $this->permit($r, 'website.publish');
        }
        DB::transaction(function () use ($r, $v) {
            $row = isset($v['id']) ? DB::table('website_commercial_services')->where('id', $v['id'])->lockForUpdate()->first() : null;
            abort_unless((int) ($row->revision ?? 0) === (int) $v['revision'], 409);
            if ($row?->published) {
                $this->permit($r, 'website.publish');
            }$values = collect($v)->only(['name', 'description', 'published', 'sort_order'])->all() + ['revision' => $v['revision'] + 1, 'price_cents' => isset($v['price']) ? \App\Services\Commercial\Fixed::parse($v['price']) : null, 'updated_at' => now()];
            if ($row) {
                DB::table('website_commercial_services')->where('id', $row->id)->update($values);
            } else {
                DB::table('website_commercial_services')->insert($values + ['created_at' => now()]);
            }
        });

        return back()->with('status', 'Servicio comercial guardado.');
    }

    public function eventType(Request $r)
    {
        $this->permit($r, 'website.organizer.configure');
        $v = $r->validate(['name' => 'required|string|max:180']);
        $name = trim($v['name']);
        abort_if(EventType::whereRaw('LOWER(name) = ?', [mb_strtolower($name)])->exists(), 422, 'El tipo de evento ya existe.');
        $type = new EventType;
        $type->forceFill(['name' => $name, 'description' => $name])->save();

        return back()->with('status', 'Tipo de evento agregado al catálogo existente.');
    }

    public function videoPreview(Request $r)
    {
        abort_unless(collect(['website.products.manage', 'website.packages.manage', 'website.portfolio.manage'])->contains(fn ($p) => app(AuthorizationService::class)->allows($r->user(), $p)), 403);
        $v = $r->validate(['video_url' => 'required|string|max:2048']);

        return response()->json(['data' => app(\App\Services\Website\Organizer\VideoUrl::class)->normalize($v['video_url'])])->header('Cache-Control', 'no-store');
    }
}
