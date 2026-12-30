<?php

namespace App\Http\Controllers\Website;

use App\Http\Controllers\Controller;
use App\Services\Website\PublicWebsiteService;
use Illuminate\Http\Response;

class WebsitePageController extends Controller
{
    public function index(PublicWebsiteService $website): Response
    {
        $site = $website->published();
        app(\App\Services\Website\WebsitePlatformService::class)->pageView(request(), 'home');

        $commercial = app(\App\Services\Website\Organizer\CommercialContent::class);
        $commercialPackages = $commercial->available() ? \App\Models\WebsiteCommercialProfile::whereNotNull('package_id')->where('status', 'published')->with(['media', 'eventTypes'])->orderByDesc('featured')->orderBy('sort_order')->orderBy('id')->limit(3)->get()->map(fn ($p) => $commercial->publicProfile($p)) : collect();
        $commercialPortfolio = $commercial->available() ? \App\Models\WebsitePortfolioEvent::where('status', 'published')->with(['media', 'eventType'])->orderByDesc('featured')->latest('performed_on')->limit(3)->get()->map(fn ($p) => $commercial->publicPortfolio($p)) : collect();

        return response()->view('landing-page', ['commercialPackages' => $commercialPackages, 'commercialPortfolio' => $commercialPortfolio, 'site' => $site, 'availabilityPreview' => \Illuminate\Support\Facades\Schema::hasTable('events') ? app(\App\Services\Website\PublicAvailability::class)->between(now(config('public-website.timezone'))->startOfDay(), now(config('public-website.timezone'))->addDays(6)->endOfDay()) : [], 'seo' => $this->seo($site), 'publicCatalogEnabled' => \Illuminate\Support\Facades\Schema::hasTable('public_catalog_settings') && app(\App\Services\PublicCatalog\PublicCatalogService::class)->settings()['enabled']])
            ->header('Referrer-Policy', 'strict-origin-when-cross-origin')
            ->header('X-Content-Type-Options', 'nosniff');
    }

    public function legal(string $slug, PublicWebsiteService $website): Response
    {
        $site = $website->published();
        $document = collect($site['entries']['legal'])->firstWhere('slug', $slug);
        $title = $document['title'] ?? match ($slug) {
            'privacy_policy' => 'Aviso de privacidad',
            'terms_of_service' => 'Términos del servicio',
            default => 'Documento no disponible',
        };
        if (! $document && ! in_array($slug, ['privacy_policy', 'terms_of_service'], true)) {
            abort(404);
        }
        $seo = $this->seo($site, '/legal/'.$slug, $title.' | Pirotecnia San Rafael');
        $seo['description'] = $document ? $title.'. Documento institucional de Pirotecnia San Rafael.' : 'Documento pendiente de revisión y publicación.';
        $seo['noindex'] = ! $document;

        return response()->view('public-site.legal', compact('site', 'seo', 'document', 'title'), $document ? 200 : 503)
            ->header('X-Robots-Tag', $document ? 'index, follow' : 'noindex, nofollow')
            ->header('X-Content-Type-Options', 'nosniff');
    }

    public function sitemap(PublicWebsiteService $website): Response
    {
        $base = rtrim(config('public-website.canonical_url'), '/');
        $urls = [$base.'/', $base.'/disponibilidad', $base.'/eventos/solicitar'];
        if (app(\App\Services\PublicCatalog\PublicCatalogService::class)->settings()['enabled']) {
            $urls[] = $base.'/catalogo';
        }
        if (app(\App\Services\Website\Organizer\CommercialContent::class)->available()) {
            $urls = array_merge($urls, [$base.'/organiza-tu-evento', $base.'/paquetes', $base.'/galeria']);
            foreach (\App\Models\WebsiteCommercialProfile::whereNotNull('package_id')->where('status', 'published')->get(['id', 'slug']) as $profile) {
                $urls[] = $base.'/paquetes/'.$profile->id.'/'.$profile->slug;
            }
            if (app(\App\Services\PublicCatalog\PublicCatalogService::class)->settings()['enabled']) {
                $authorized = app(\App\Services\PublicCatalog\PublicCatalogService::class)->publishedEntries()->select('product_id');
                foreach (\App\Models\WebsiteCommercialProfile::whereIn('product_id', $authorized)->where('status', 'published')->get(['id', 'slug']) as $profile) {
                    $urls[] = $base.'/catalogo/comercial/'.$profile->id.'/'.$profile->slug;
                }
            }
            foreach (\App\Models\WebsitePortfolioEvent::where('status', 'published')->get(['id', 'slug']) as $portfolio) {
                $urls[] = $base.'/galeria/'.$portfolio->id.'/'.$portfolio->slug;
            }
        }
        foreach ($website->published()['entries']['legal'] as $document) {
            $urls[] = rtrim(config('public-website.canonical_url'), '/').'/legal/'.$document['slug'];
        }

        return response()->view('public-site.sitemap', compact('urls'))->header('Content-Type', 'application/xml; charset=UTF-8');
    }

    public function robots(): Response
    {
        return response("User-agent: *\nAllow: /\nDisallow: /panel/\nDisallow: /settings\nDisallow: /api/\nDisallow: /inventory\nDisallow: /commercial\nDisallow: /cashier\nDisallow: /authorization\nDisallow: /workspace\nDisallow: /mi-cuenta\nDisallow: /eventos/seguimiento/\nDisallow: /consultar-evento\nDisallow: /login\nDisallow: /register\nDisallow: /contratos/\nDisallow: /eventDetails\nDisallow: /documentos/\nDisallow: /propuesta-comercial/\nSitemap: ".rtrim(config('public-website.canonical_url'), '/')."/sitemap.xml\n")
            ->header('Content-Type', 'text/plain; charset=UTF-8');
    }

    public function seo(array $site, string $path = '/', ?string $title = null): array
    {
        $settings = $site['settings'];
        $canonical = rtrim(config('public-website.canonical_url'), '/');
        $description = $settings['seo_description'] ?? 'Pirotecnia San Rafael. Conoce nuestra propuesta para tu celebración y consulta las condiciones de tu evento con atención personal.';
        $structured = ['@context' => 'https://schema.org', '@type' => 'Organization', 'name' => 'Pirotecnia San Rafael', 'url' => $canonical.'/'];
        if (! empty($settings['contact_phone'])) {
            $digits = preg_replace('/\D/', '', $settings['contact_phone']);
            $structured['telephone'] = '+'.(strlen($digits) === 10 ? '52' : '').$digits;
        }
        if (! empty($settings['contact_email'])) {
            $structured['email'] = $settings['contact_email'];
        }
        $socials = array_values(array_filter(array_column($site['entries']['social'], 'url')));
        if ($socials) {
            $structured['sameAs'] = $socials;
        }

        $image = ! empty($settings['seo_image_url']) ? $canonical.parse_url($settings['seo_image_url'], PHP_URL_PATH) : $canonical.'/images/site-share.png';
        if (! empty($settings['seo_image_url']) && ($query = parse_url($settings['seo_image_url'], PHP_URL_QUERY))) {
            $image .= '?'.$query;
        }

        return ['title' => $title ?? ($settings['seo_title'] ?? 'Pirotecnia San Rafael | Luz para tus grandes momentos'), 'description' => $description, 'canonical' => $canonical.$path, 'image' => $image, 'image_width' => (int) ($settings['seo_image_width'] ?? 1200), 'image_height' => (int) ($settings['seo_image_height'] ?? 630), 'image_alt' => $settings['seo_image_alt'] ?? 'Pirotecnia San Rafael. Luz para tus grandes momentos.', 'structured' => $structured, 'noindex' => false];
    }
}
