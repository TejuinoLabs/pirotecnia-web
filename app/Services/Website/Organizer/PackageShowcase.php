<?php

namespace App\Services\Website\Organizer;

use App\Models\WebsiteCommercialProfile;
use App\Services\Website\PublicWebsiteService;

final class PackageShowcase
{
    public function query()
    {
        return WebsiteCommercialProfile::whereNotNull('package_id')->where('status', 'published')->with(array_merge(['media', 'eventTypes'], app(\App\Services\Packages\PackageEditions::class)->available() ? ['package.currentVersion'] : []));
    }

    public function listing(array $filters): array
    {
        $packages = $this->query()->when(! empty($filters['event_type_id']), fn ($q) => $q->whereHas('eventTypes', fn ($t) => $t->where('event_types.id', $filters['event_type_id'])))->orderByDesc('featured')->orderBy('sort_order')->orderBy('id')->paginate(12)->withQueryString()->through(fn ($p) => $this->project($p));
        $ids = $filters['compare'] ?? [];
        $comparison = $this->query()->whereIn('id', $ids)->get()->sortBy(fn ($p) => array_search($p->id, $ids))->values()->map(fn ($p) => $this->project($p));

        return ['packages' => $packages, 'comparison' => $comparison, 'hasPackages' => $this->query()->exists(), 'unavailableCount' => count($ids) - $comparison->count()];
    }

    public function project(WebsiteCommercialProfile $profile, bool $preview = false): array
    {
        $p = app(CommercialContent::class)->publicProfile($profile, $preview);
        $p['cover'] = collect($p['media'])->first(fn ($m) => $m['cover'] && $m['image']) ?? collect($p['media'])->first(fn ($m) => (bool) $m['image']);
        $p['video'] = collect($p['media'])->first(fn ($m) => (bool) $m['video']);
        $p['request_url'] = route('organizer.form', ['package' => $p['package_id']]);

        return $p;
    }

    public function related(WebsiteCommercialProfile $profile)
    {
        $types = $profile->eventTypes->pluck('id');

        return $this->query()->whereKeyNot($profile->id)->when($types->isNotEmpty(), fn ($q) => $q->whereHas('eventTypes', fn ($t) => $t->whereIn('event_types.id', $types)))->orderByDesc('featured')->orderBy('sort_order')->limit(3)->get()->map(fn ($p) => $this->project($p));
    }

    public function header(): array
    {
        $id = app(OrganizerConfiguration::class)->read()['packages_header_profile_id'] ?? null;
        $profile = $id ? $this->query()->find($id) : $this->query()->orderByDesc('featured')->orderBy('sort_order')->orderBy('id')->first();
        if ($profile) {
            $p = $this->project($profile);

            return ['image' => $p['cover']['image'] ?? null, 'alt' => $p['cover']['alt'] ?? '', 'video' => $p['video']['video'] ?? null];
        }
        $settings = app(PublicWebsiteService::class)->published()['settings'];

        return ['image' => ($settings['hero_media_type'] ?? null) === 'image' ? ($settings['hero_media_url'] ?? null) : null, 'alt' => $settings['hero_alt'] ?? '', 'video' => null];
    }
}
