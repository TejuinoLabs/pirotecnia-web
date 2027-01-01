<?php

namespace App\Services\Website;

use App\Services\Promotions\PromotionEligibilityService;
use App\Services\Website\Organizer\CommercialContent;
use App\Services\Website\Organizer\ExperienceEditorial;
use App\Services\Website\Organizer\PackageShowcase;
use App\Services\Website\Organizer\PortfolioGallery;

/** Composes existing public projections; never creates or publishes business records. */
final class HomePresentation
{
    public function read(array $site, bool $preview = false): array
    {
        $portfolio = collect();
        $experiences = collect();
        if (app(CommercialContent::class)->available()) {
            $gallery = app(PortfolioGallery::class);
            $portfolio = $gallery->query()->with(['media.asset', 'eventType'])->orderByDesc('featured')->orderByDesc('performed_on')->orderByDesc('id')->limit(3)->get()->map(fn ($p) => $gallery->project($p));
            $showcase = app(PackageShowcase::class);
            $experiences = $showcase->query()->orderByDesc('featured')->orderBy('sort_order')->orderBy('id')->limit(3)->get()->map(fn ($p) => $showcase->project($p));
        }
        $legacy = collect($site['entries']['gallery'] ?? [])->filter(fn ($e) => ! empty($e['media_url']) || ! empty($e['external_video']))->map(fn ($e) => $this->galleryContent($e));
        $galleryItems = ($preview ? $legacy->concat($portfolio) : $portfolio->concat($legacy))->take(3)->values();
        $services = collect($site['entries']['services'] ?? [])->map(fn ($e) => ['title' => $e['title'], 'description' => $e['body'], 'image' => ($e['media_type'] ?? '') === 'image' ? $e['media_url'] : null, 'alt' => $e['alt'] ?? $e['title'], 'url' => route('organizer.packages'), 'video' => $e['external_video'] ?? null]);
        if ($services->isEmpty() && $experiences->isNotEmpty()) {
            $categories = app(ExperienceEditorial::class)->categories();
            $services = $categories->filter(fn ($c) => $experiences->contains(fn ($p) => collect($p['event_types'])->contains('id', $c['id'])))->take(4)->map(function ($c) use ($experiences) {
                $p = $experiences->first(fn ($p) => collect($p['event_types'])->contains('id', $c['id']));

                return ['title' => $c['name'], 'experience_name' => $p['name'], 'description' => $p['summary'], 'image' => empty($p['cover']['illustrative']) ? ($p['cover']['image'] ?? null) : null, 'alt' => $p['cover']['alt'] ?? $c['name'], 'url' => route('organizer.packages', ['category' => $c['slug']]), 'video' => null];
            })->values();
            if ($services->isEmpty()) {
                $services = $experiences->map(fn ($p) => ['title' => $p['name'], 'description' => $p['summary'], 'image' => empty($p['cover']['illustrative']) ? ($p['cover']['image'] ?? null) : null, 'alt' => $p['cover']['alt'] ?? $p['name'], 'url' => $p['url'], 'video' => null]);
            }
        }
        $settings = $site['settings'] ?? [];
        $hero = ($settings['hero_media_type'] ?? '') === 'image' && ! empty($settings['hero_media_url']) ? ['image' => $settings['hero_media_url'], 'alt' => $settings['hero_alt'] ?? '', 'srcset' => $settings['hero_media_srcset'] ?? null] : ($galleryItems->first(fn ($p) => $p['cover'])['cover'] ?? null);
        $offers = app(PromotionEligibilityService::class);
        $benefits = collect($offers->publicOffers('banner'))->concat($offers->publicOffers('section'))->unique('id')->values();

        return ['gallery' => $galleryItems, 'services' => $services, 'hero' => $hero, 'benefits' => $benefits];
    }

    /** Adapter for the already approved CMS gallery; no fictional event association is inferred. */
    public function galleryContent(array $entry): array
    {
        $image = ($entry['media_type'] ?? '') === 'image' ? $entry['media_url'] : null;
        $video = $entry['external_video'] ?? (($entry['media_type'] ?? '') === 'video' ? ['provider' => 'file', 'url' => $entry['media_url'], 'embed' => $entry['media_url']] : null);
        $medium = ['id' => 'contenido-'.$entry['id'], 'image' => $image, 'video' => $video, 'alt' => $entry['alt'] ?? $entry['title'], 'description' => $entry['body'], 'cover' => (bool) $image];

        return ['id' => 'contenido-'.$entry['id'], 'title' => $entry['title'], 'description' => $entry['body'], 'category' => $entry['category'] ?? null, 'event_type' => null, 'public_location' => null, 'featured' => false, 'media' => [$medium], 'cover' => $image ? $medium : null, 'has_video' => $video !== null, 'url' => $video['url'] ?? $image, 'read_url' => route('website.gallery-content', ['content' => $entry['id']]), 'organizer_url' => route('organizer.form')];
    }
}
