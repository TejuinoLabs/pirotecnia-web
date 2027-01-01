<?php

namespace App\Services\Website\Organizer;

use App\Models\EventType;
use App\Models\WebsitePortfolioEvent;
use Illuminate\Database\Eloquent\Builder;

/** Public, read-only projection shared by the HTML listing and its progressive enhancement. */
final class PortfolioGallery
{
    public function query(): Builder
    {
        return WebsitePortfolioEvent::where('status', 'published')->whereHas('media', function (Builder $media) {
            $media->where('is_public', true)->where(fn (Builder $q) => $q->whereNotNull('admin_media_id')->orWhereNotNull('video_url')->orWhereHas('asset', fn (Builder $asset) => $asset->whereNull('archived_at')->whereNotNull('rights_confirmed_at')->whereIn('mime', ['video/mp4', 'video/webm'])));
        });
    }

    public function listing(array $filters, bool $includeNavigation = true): array
    {
        $base = $this->query();
        $query = (clone $base)->with(['media.asset', 'eventType']);
        foreach (['event_type_id', 'category'] as $key) {
            if (! empty($filters[$key])) {
                $query->where($key, $filters[$key]);
            }
        }
        if (! empty($filters['year'])) {
            $query->whereYear('performed_on', $filters['year']);
        }
        if (! empty($filters['featured'])) {
            $query->where('featured', true);
        }
        if (! empty($filters['kind'])) {
            $query->whereHas('media', function (Builder $media) use ($filters) {
                $media->where('is_public', true);
                if ($filters['kind'] === 'photo') {
                    $media->whereNotNull('admin_media_id');
                } else {
                    $media->where(fn (Builder $q) => $q->whereNotNull('video_url')->orWhereHas('asset', fn (Builder $asset) => $asset->whereNull('archived_at')->whereNotNull('rights_confirmed_at')->whereIn('mime', ['video/mp4', 'video/webm'])));
                }
            });
        }
        $events = $query->orderByDesc('featured')->orderByDesc('performed_on')->orderByDesc('id')->paginate(12)->withQueryString()->through(fn ($p) => $this->project($p));
        $data = ['events' => $events, 'hasEvents' => $events->total() > 0 || (clone $base)->exists(), 'filters' => $filters];
        if (! $includeNavigation) {
            return $data;
        }
        $yearExpression = $base->getConnection()->getDriverName() === 'sqlite' ? "strftime('%Y', performed_on)" : 'YEAR(performed_on)';
        $years = (clone $base)->whereNotNull('performed_on')->selectRaw($yearExpression.' as year')->distinct()->orderByDesc('year')->pluck('year');
        $cover = (clone $base)->whereHas('media', fn (Builder $m) => $m->where('is_public', true)->whereNotNull('admin_media_id'))->with(['media.asset', 'eventType'])->orderByDesc('featured')->orderByDesc('performed_on')->orderByDesc('id')->first();
        $hero = $cover ? $this->project($cover)['cover'] : null;

        return $data + ['eventTypes' => EventType::whereIn('id', (clone $base)->select('event_type_id'))->orderBy('name')->get(['id', 'name']), 'categories' => (clone $base)->whereNotNull('category')->where('category', '!=', '')->distinct()->orderBy('category')->pluck('category'), 'years' => $years, 'hasFeatured' => (clone $base)->where('featured', true)->exists(), 'hero' => $hero];
    }

    public function project(WebsitePortfolioEvent $portfolio): array
    {
        $entry = app(CommercialContent::class)->publicPortfolio($portfolio);
        $media = collect($entry['media']);
        $cover = $media->first(fn ($m) => $m['cover'] && $m['image']) ?? $media->first(fn ($m) => $m['image']);

        return $entry + ['cover' => $cover, 'has_video' => $media->contains(fn ($m) => $m['video'] !== null), 'organizer_url' => route('organizer.form', ['similar' => $portfolio->id])];
    }
}
