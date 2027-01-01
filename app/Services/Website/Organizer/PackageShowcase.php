<?php

namespace App\Services\Website\Organizer;

use App\Models\WebsiteCommercialProfile;

final class PackageShowcase
{
    public function __construct(private readonly ExperienceEditorial $editorial) {}

    public function query()
    {
        return WebsiteCommercialProfile::whereNotNull('package_id')->where('status', 'published')->with(array_merge(['media.asset', 'eventTypes'], app(\App\Services\Packages\PackageEditions::class)->available() ? ['package.currentVersion'] : []));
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
        $editorial = $this->editorial;
        $types = $editorial->categories()->keyBy('id');
        $p['event_types'] = collect($p['event_types'])->filter(fn ($t) => $types->has($t['id']))->map(fn ($t) => ['id' => $t['id'], 'name' => $types[$t['id']]['name']])->values()->all();
        $p = array_replace($p, $this->mediaPresentation($p['media'], array_column($p['event_types'], 'id')));
        $p['duration'] = $p['experience_details']['duration'] ?? $p['duration'] ?? null;
        $p['request_url'] = route('organizer.form', ['package' => $p['package_id']]);

        return $p;
    }

    public function mediaPresentation(array $media, array $types = []): array
    {
        $photos = collect($media)->filter(fn ($m) => $m['image'] && ! str_contains(mb_strtolower($m['alt'] ?? ''), 'identidad gráfica') && ! str_contains(mb_strtolower($m['description'] ?? ''), 'portada compartida'));

        return ['cover' => $photos->firstWhere('cover', true) ?? $photos->first() ?? $this->editorial->fallback($types), 'video' => collect($media)->first(fn ($m) => (bool) $m['video'])];
    }

    public function related(WebsiteCommercialProfile $profile)
    {
        $types = $profile->eventTypes->pluck('id');

        return $this->query()->whereKeyNot($profile->id)->when($types->isNotEmpty(), fn ($q) => $q->whereHas('eventTypes', fn ($t) => $t->whereIn('event_types.id', $types)))->orderByDesc('featured')->orderBy('sort_order')->limit(3)->get()->map(fn ($p) => $this->project($p));
    }

    public function header(): array
    {
        $editorial = $this->editorial;
        $settings = $editorial->read();
        $image = $editorial->asset($settings['hero_asset_id']);
        $video = app(VideoUrl::class)->normalize($settings['hero_video_url']);
        if ($image || $video) {
            return ['image' => $image['image'] ?? null, 'srcset' => $image['srcset'] ?? null, 'alt' => $image['alt'] ?? '', 'video' => $video];
        }
        $id = app(OrganizerConfiguration::class)->read()['packages_header_profile_id'] ?? null;
        $profile = $id ? $this->query()->find($id) : null;
        if ($profile) {
            $p = $this->project($profile);

            return ['image' => $p['cover']['image'] ?? null, 'alt' => $p['cover']['alt'] ?? '', 'video' => $p['video']['video'] ?? null];
        }

        return ['image' => null, 'alt' => '', 'video' => null];
    }
}
