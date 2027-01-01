<?php

namespace App\Services\Website\Organizer;

use App\Models\EventType;
use App\Models\WebsiteCommercialProfile;
use App\Models\WebsitePortfolioEvent;

final class OrganizerPresentation
{
    public function eventTypes()
    {
        $options = app(OrganizerConfiguration::class)->read()['event_type_options'] ?? [];

        return EventType::orderBy('name')->get(['id', 'name'])->filter(fn ($t) => ($options[$t->id]['enabled'] ?? true))->map(fn ($t) => ['id' => $t->id, 'name' => $t->name, 'icon' => $options[$t->id]['icon'] ?? $this->defaultIcon($t->name), 'order' => (int) ($options[$t->id]['sort_order'] ?? 0)])->sortBy('order', SORT_NUMERIC)->values();
    }

    public function defaultIcon(string $name): string
    {
        $name = \Illuminate\Support\Str::ascii(\Illuminate\Support\Str::lower($name));

        return match (true) {
            str_contains($name, 'boda') => 'heart',str_contains($name, 'xv') => 'cake',str_contains($name, 'cumple') => 'gift',str_contains($name, 'patronal') => 'church',str_contains($name, 'empresar') => 'building',str_contains($name, 'gradua') => 'graduation',str_contains($name, 'festival') => 'music',default => 'sparkles'
        };
    }

    public function options(array $v): array
    {
        if (($v['kind'] ?? '') === 'products') {
            $rows = app(\App\Services\Products\ProductContentService::class)->publicProducts()->with(['media', 'eventTypes'])
                ->when(! empty($v['ids']), fn ($q) => $q->whereIn('id', $v['ids']))->orderBy('sort_order')->orderBy('id')->paginate(6);

            return ['items' => $rows->getCollection()->map(function ($p) {
                $item = app(CommercialContent::class)->publicProfile($p, false, false);

                return ['id' => $item['id'], 'name' => $item['name'], 'summary' => $item['summary'],
                    'cover' => collect($item['media'])->first(fn ($m) => $m['cover'] && $m['image']) ?? collect($item['media'])->first(fn ($m) => (bool) $m['image']),
                    'video' => collect($item['media'])->first(fn ($m) => (bool) $m['video']), 'url' => $item['url']];
            })->all(), 'page' => $rows->currentPage(), 'last_page' => $rows->lastPage(), 'total' => $rows->total()];
        }
        $showcase = app(PackageShowcase::class);
        if (($v['kind'] ?? 'packages') === 'packages') {
            $query = $showcase->query()->when(! empty($v['package_id']), fn ($q) => $q->where('package_id', $v['package_id']))->when(! empty($v['event_type_id']), fn ($q) => $q->whereHas('eventTypes', fn ($t) => $t->where('event_types.id', $v['event_type_id'])))->when(! empty($v['q']), fn ($q) => $q->where('name', 'like', '%'.$v['q'].'%'))->orderByDesc('featured')->orderBy('sort_order')->orderBy('id');
            $rows = $query->paginate(6);

            return ['items' => $rows->getCollection()->map(fn ($p) => $showcase->project($p))->all(), 'page' => $rows->currentPage(), 'last_page' => $rows->lastPage(), 'total' => $rows->total()];
        }
        $rows = WebsitePortfolioEvent::where('status', 'published')->with(['media', 'eventType'])->when(! empty($v['ids']), fn ($q) => $q->whereIn('id', $v['ids']))->when(! empty($v['event_type_id']), fn ($q) => $q->where('event_type_id', $v['event_type_id']))->orderByDesc('featured')->orderByDesc('performed_on')->paginate(! empty($v['ids']) ? 12 : 6);

        return ['items' => $rows->getCollection()->map(function ($p) {
            $dto = app(CommercialContent::class)->publicPortfolio($p);
            $dto['cover'] = collect($dto['media'])->first(fn ($m) => $m['cover'] && $m['image']) ?? collect($dto['media'])->first(fn ($m) => (bool) $m['image']);
            $dto['video'] = collect($dto['media'])->first(fn ($m) => (bool) $m['video']);

            return $dto;
        })->all(), 'page' => $rows->currentPage(), 'last_page' => $rows->lastPage(), 'total' => $rows->total()];
    }

    public function snapshot(array $input): array
    {
        $package = ! empty($input['package_id']) ? WebsiteCommercialProfile::where('package_id', $input['package_id'])->where('status', 'published')->with(['media', 'eventTypes'])->first() : null;
        $package = $package ? app(PackageShowcase::class)->project($package) : null;
        if ($package && ! empty($package['package_version_id'])) {
            $version = \App\Models\PackageVersion::findOrFail($package['package_version_id']);
            $selection = app(\App\Services\Packages\PackageContracts::class)->selection($version->content, $input['package_option_keys'] ?? []);
            $package['selected_options'] = array_map(fn ($o) => array_diff_key($o, ['price_delta_cents' => true]), $selection['selected_options']);
        }
        $ids = array_values(array_unique(array_filter(array_merge($input['visual_reference_ids'] ?? [], [$input['portfolio_id'] ?? null]))));
        $references = WebsitePortfolioEvent::whereIn('id', $ids)->where('status', 'published')->get(['id', 'title', 'category', 'public_location'])->toArray();
        $productReferences = app(\App\Services\Products\ProductContentService::class)->publicProducts()->whereIn('id', $input['product_reference_ids'] ?? [])->get(['id', 'name', 'visual_category'])->map(fn ($p) => ['id' => $p->id, 'title' => $p->name, 'category' => $p->visual_category, 'kind' => 'product'])->all();

        return ['package' => $package ? array_intersect_key($package, array_flip(['id', 'package_id', 'name', 'summary', 'price', 'cover', 'features', 'package_version_id', 'selected_options', 'description', 'duration', 'commercial_terms'])) : null, 'references' => array_merge($references, $productReferences), 'budget_band' => collect(app(OrganizerConfiguration::class)->read()['budget_bands'])->firstWhere('id', $input['budget_band_id'] ?? ''), 'source' => 'public_organizer_v2'];
    }
}
