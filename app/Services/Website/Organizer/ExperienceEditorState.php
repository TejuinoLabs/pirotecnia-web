<?php

namespace App\Services\Website\Organizer;

use App\Models\WebsiteCommercialProfile;
use App\Models\WebsiteMediaAsset;
use App\Services\Commercial\Fixed;
use Illuminate\Support\Facades\Storage;

/** Request-scoped editor/preview adapter. All pending data remains outside the public model. */
final class ExperienceEditorState
{
    public function read(WebsiteCommercialProfile $profile, ?array $input = null): array
    {
        $profile->loadMissing(['media.asset', 'eventTypes', 'package']);
        $details = $profile->experience_details ?? [];
        $values = $profile->only(['name', 'slug', 'summary', 'description', 'visual_category', 'price_mode', 'commercial_terms', 'featured', 'sort_order']);
        $values += ['name' => $profile->package?->name, 'price' => $profile->price_cents === null ? '' : Fixed::money($profile->price_cents), 'price_mode' => $profile->show_price ? 'from' : 'quote', 'sort_order' => 0, 'featured' => false, 'event_type_ids' => $profile->eventTypes->pluck('id')->all(), 'feature_lines' => implode("\n", $profile->features ?? []), 'included_lines' => implode("\n", $details['included'] ?? []), 'video_url' => $profile->media->first(fn ($m) => ! $m->title && $m->video_url)?->video_url];
        $values = array_replace($values, collect($details)->only(['duration', 'personalization', 'observations', 'seo_title', 'seo_description'])->all(), $input ?? $profile->experience_draft ?? []);
        $values['name'] = $values['name'] ?: $profile->package?->name;
        $values['price_mode'] = $values['price_mode'] ?: 'quote';
        $values['featured'] = (bool) ($values['featured'] ?? false);
        $values['sort_order'] = $values['sort_order'] ?? 0;
        $edits = collect($values['media'] ?? [])->keyBy('id');
        $paths = \Illuminate\Support\Facades\DB::table('admin_media')->whereIn('id', $profile->media->pluck('admin_media_id')->filter())->pluck('path', 'id');
        $assetIds = WebsiteMediaAsset::whereIn('path', $paths->values())->pluck('id', 'path');
        $resources = $profile->media->map(function ($m) use ($edits, $values, $paths, $assetIds) {
            $m = clone $m;
            if ($edit = $edits->get($m->id)) {
                $m->fill(collect($edit)->only(['alt', 'description', 'sort_order', 'is_cover', 'is_public', 'video_url'])->all());
            }
            $legacy = ! $m->title && $m->video_url;
            $url = $legacy ? ($values['video_url'] ?? '') : $m->video_url;
            try {
                $video = $url ? app(VideoUrl::class)->normalize($url) : null;
            } catch (\Illuminate\Validation\ValidationException) {
                $video = null;
            }
            if ($m->media_asset_id && $m->asset && ! $m->asset->archived_at && $m->asset->rights_confirmed_at && $m->asset->path && Storage::disk('local')->exists($m->asset->path)) {
                $file = route('settings.website.library.file', ['asset' => $m->media_asset_id]);
                $video = ['provider' => 'file', 'url' => $file, 'embed' => $file];
            }

            return ['key' => $legacy ? 'legacy' : 'media:'.$m->id, 'id' => $m->id, 'kind' => $m->admin_media_id ? 'image' : 'video', 'title' => $m->title ?: $m->alt, 'alt' => $m->alt, 'description' => $m->description ?? '', 'image' => $m->admin_media_id ? route('organizer.admin.media', ['media' => $m->id]) : ($video['thumbnail'] ?? null), 'video' => $video, 'video_url' => $url, 'is_public' => (bool) $m->is_public, 'is_cover' => (bool) $m->is_cover, 'sort_order' => (int) $m->sort_order, 'removed' => (bool) ($edits[$m->id]['remove'] ?? false) || ($legacy && ! $url), 'asset_id' => $m->media_asset_id ?: ($assetIds[$paths[$m->admin_media_id] ?? ''] ?? null)];
        });
        $pending = collect($values['pending_media'] ?? [])->keyBy('key');
        foreach (['media_asset_ids' => 'image', 'video_asset_ids' => 'video'] as $field => $kind) {
            $assets = WebsiteMediaAsset::whereIn('id', $values[$field] ?? [])->whereNull('archived_at')->get()->keyBy('id');
            foreach ($values[$field] ?? [] as $id) {
                if (! ($asset = $assets->get($id))) {
                    continue;
                }$key = $kind.':'.$id;
                $url = route('settings.website.library.file', ['asset' => $id]);
                $resources->push(array_replace(['key' => $key, 'id' => null, 'kind' => $kind, 'title' => $asset->title, 'alt' => $asset->alt ?: $asset->title, 'description' => '', 'image' => $kind === 'image' ? $url : null, 'video' => $kind === 'video' ? ['provider' => 'file', 'url' => $url, 'embed' => $url] : null, 'video_url' => null, 'is_public' => true, 'is_cover' => false, 'sort_order' => 1000 + $resources->count(), 'removed' => false, 'asset_id' => $id], collect($pending[$key] ?? [])->except('key')->all()));
            }
        }
        foreach (array_values(array_filter(array_map('trim', preg_split('/\R/u', $values['additional_videos'] ?? '')))) as $i => $url) {
            $key = 'link:'.$i;
            $video = $this->video($url);
            $resources->push(array_replace(['key' => $key, 'id' => null, 'kind' => 'video', 'title' => 'Video adicional', 'alt' => $values['name'], 'description' => '', 'image' => $video['thumbnail'] ?? null, 'video' => $video, 'video_url' => $url, 'is_public' => true, 'is_cover' => false, 'sort_order' => 1000 + $resources->count(), 'removed' => false, 'asset_id' => null], collect($pending[$key] ?? [])->except('key')->all()));
        }
        $order = array_flip($values['media_order'] ?? []);
        $resources = $resources->sortBy(fn ($m) => $order[$m['key']] ?? (count($order) + $m['sort_order']))->values();
        $values['cover_key'] = $values['cover_key'] ?? $resources->first(fn ($m) => $m['kind'] === 'image' && $m['is_cover'] && ! $m['removed'] && $m['is_public'])['key'] ?? '';
        $values['primary_video'] = $values['primary_video'] ?? $resources->first(fn ($m) => $m['kind'] === 'video' && ! $m['removed'] && $m['is_public'])['key'] ?? '';

        return ['values' => $values, 'resources' => $resources->all()];
    }

    private function video(?string $url): ?array
    {
        try {
            return app(VideoUrl::class)->normalize($url);
        } catch (\Illuminate\Validation\ValidationException) {
            return null;
        }
    }

    public function preview(WebsiteCommercialProfile $profile, ?array $input = null): array
    {
        $state = $this->read($profile, $input);
        $v = $state['values'];
        $copy = clone $profile;
        if (! $copy->id) {
            $copy->id = 0;
        }
        $copy->fill(collect($v)->only(['name', 'slug', 'summary', 'description', 'visual_category', 'commercial_terms', 'price_mode', 'featured', 'sort_order'])->all());
        $copy->slug = $copy->slug ?: 'vista-previa';
        $copy->price_cents = isset($v['price']) && $v['price'] !== '' ? Fixed::parse($v['price']) : null;
        $copy->show_price = in_array($v['price_mode'], ['fixed', 'from']);
        $lines = fn ($s) => array_values(array_filter(array_map('trim', preg_split('/\R/u', $s ?? ''))));
        $copy->features = $lines($v['feature_lines']);
        $copy->experience_details = collect($v)->only(['duration', 'personalization', 'observations', 'seo_title', 'seo_description'])->all() + ['included' => $lines($v['included_lines'])];
        $types = \App\Models\EventType::whereIn('id', $v['event_type_ids'] ?? [])->get();
        $copy->setRelation('eventTypes', $types);
        // Reuse the public projection for all commercial rules, including hidden prices/options.
        $dto = app(PackageShowcase::class)->project($copy, true);
        $resources = collect($state['resources'])->filter(fn ($m) => ! $m['removed'] && $m['is_public']);
        $dto['media'] = $resources->map(fn ($m) => ['id' => $m['id'] ?? $m['key'], 'title' => $m['title'], 'alt' => $m['alt'], 'description' => $m['description'], 'cover' => $m['key'] === $v['cover_key'], 'image' => $m['kind'] === 'image' ? $m['image'] : null, 'video' => $m['video']])->values()->all();
        $primary = $resources->firstWhere('key', $v['primary_video']);
        if ($primary) {
            $id = $primary['id'] ?? $primary['key'];
            $dto['media'] = collect($dto['media'])->sortBy(fn ($m) => $m['id'] === $id ? 0 : 1)->values()->all();
        }
        $dto = array_replace($dto, app(PackageShowcase::class)->mediaPresentation($dto['media'], array_column($dto['event_types'], 'id')));

        return $dto;
    }
}
