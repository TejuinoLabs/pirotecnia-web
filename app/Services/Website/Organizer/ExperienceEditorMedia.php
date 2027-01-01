<?php

namespace App\Services\Website\Organizer;

use App\Models\User;
use App\Models\WebsiteCommercialProfile;
use App\Services\Authorization\AuthorizationService;
use Illuminate\Support\Facades\DB;
use Illuminate\Validation\ValidationException;

/** Resolves editor keys only against this profile and the explicitly selected library assets. */
final class ExperienceEditorMedia
{
    public function authorizeChanges(User $actor, WebsiteCommercialProfile $profile, array $input): void
    {
        $media = $profile->exists ? $profile->media()->get()->keyBy('id') : collect();
        $changed = ! empty($input['media_asset_ids']) || ! empty($input['video_asset_ids']) || ! empty($input['additional_videos']) || ! empty($input['pending_media']);
        $key = fn ($m) => ! $m->title && $m->video_url ? 'legacy' : 'media:'.$m->id;
        $expectedOrder = $media->values()->map($key)->all();
        $expectedCover = $media->first(fn ($m) => $m->admin_media_id && $m->is_cover && $m->is_public);
        $expectedVideo = $media->first(fn ($m) => ! $m->admin_media_id && ($m->video_url || $m->media_asset_id) && $m->is_public);
        $changed = $changed || (isset($input['media_order']) && $input['media_order'] !== $expectedOrder)
            || (array_key_exists('cover_key', $input) && ($input['cover_key'] ?? '') !== ($expectedCover ? $key($expectedCover) : ''))
            || (array_key_exists('primary_video', $input) && ($input['primary_video'] ?? '') !== ($expectedVideo ? $key($expectedVideo) : ''));
        foreach ($input['media'] ?? [] as $row) {
            $current = $media->get($row['id']);
            if (! $current) {
                throw ValidationException::withMessages(['media' => 'Uno de los recursos no pertenece a esta experiencia.']);
            }
            $changed = $changed || ! empty($row['remove']);
            foreach (['alt', 'description', 'sort_order', 'is_cover', 'is_public', 'video_url'] as $field) {
                if (array_key_exists($field, $row) && (in_array($field, ['is_cover', 'is_public']) ? (bool) $row[$field] !== (bool) $current->$field : (string) $row[$field] !== (string) $current->$field)) {
                    $changed = true;
                }
            }
        }
        if (array_key_exists('video_url', $input)) {
            $current = $media->first(fn ($m) => ! $m->title && $m->video_url)?->video_url;
            $changed = $changed || (app(VideoUrl::class)->normalize($input['video_url'])['url'] ?? null) !== $current;
        }
        if ($changed) {
            app(AuthorizationService::class)->authorize($actor, 'website.media.manage');
        }
    }

    public function validateSelections(array $input): void
    {
        foreach (['media_asset_ids' => 'image', 'video_asset_ids' => 'video'] as $field => $kind) {
            $ids = $input[$field] ?? [];
            if (! $ids) {
                continue;
            }
            $assets = \App\Models\WebsiteMediaAsset::whereIn('id', $ids)->whereNull('archived_at')->whereNotNull('rights_confirmed_at')->get();
            if ($assets->count() !== count($ids) || $assets->contains(fn ($a) => ! $a->path || ! \Illuminate\Support\Facades\Storage::disk('local')->exists($a->path) || ($kind === 'image' ? ! str_starts_with($a->mime ?? '', 'image/') : ! in_array($a->mime, ['video/mp4', 'video/webm'])))) {
                throw ValidationException::withMessages([$field => 'Selecciona recursos disponibles con derechos confirmados y el formato adecuado.']);
            }
        }
    }

    public function validateKeys(WebsiteCommercialProfile $profile, array $input): void
    {
        $removed = collect($input['media'] ?? [])->filter(fn ($m) => ! empty($m['remove']))->pluck('id')->all();
        $rows = $profile->exists ? $profile->media()->whereNotIn('id', $removed)->get() : collect();
        $keys = $rows->map(fn ($m) => 'media:'.$m->id)->all();
        if (($input['video_url'] ?? $rows->first(fn ($m) => ! $m->title && $m->video_url)?->video_url)) {
            $keys[] = 'legacy';
        }
        foreach (['media_asset_ids' => 'image', 'video_asset_ids' => 'video'] as $field => $kind) {
            foreach ($input[$field] ?? [] as $id) {
                $keys[] = $kind.':'.$id;
            }
        }
        foreach (array_values(array_filter(array_map('trim', preg_split('/\R/u', $input['additional_videos'] ?? '')))) as $index => $url) {
            $keys[] = 'link:'.$index;
        }
        $checks = ['media_order' => $input['media_order'] ?? [], 'pending_media' => array_column($input['pending_media'] ?? [], 'key'), 'cover_key' => array_filter([$input['cover_key'] ?? null]), 'primary_video' => array_filter([$input['primary_video'] ?? null])];
        foreach ($checks as $field => $selected) {
            if (array_diff($selected, $keys)) {
                throw ValidationException::withMessages([$field => 'Un recurso seleccionado no pertenece a esta experiencia o ya fue retirado.']);
            }
        }
    }

    public function apply(WebsiteCommercialProfile $profile, array $input, array $videos): void
    {
        $rows = $profile->media()->get();
        $lookup = $rows->mapWithKeys(fn ($m) => ['media:'.$m->id => $m]);
        if ($legacy = $rows->first(fn ($m) => ! $m->title && $m->video_url)) {
            $lookup->put('legacy', $legacy);
        }
        $assets = \App\Models\WebsiteMediaAsset::whereIn('id', $input['media_asset_ids'] ?? [])->get()->keyBy('id');
        $admin = DB::table('admin_media')->whereIn('path', $assets->pluck('path'))->get()->keyBy('path');
        foreach ($assets as $id => $asset) {
            if ($row = $rows->firstWhere('admin_media_id', $admin[$asset->path]->id ?? null)) {
                $lookup->put('image:'.$id, $row);
            }
        }
        foreach ($input['video_asset_ids'] ?? [] as $id) {
            if ($row = $rows->firstWhere('media_asset_id', $id)) {
                $lookup->put('video:'.$id, $row);
            }
        }
        foreach ($videos as $index => $video) {
            if ($row = $rows->firstWhere('video_url', $video['url'])) {
                $lookup->put('link:'.$index, $row);
            }
        }
        $resolve = function ($key, $field) use ($lookup) {
            if (! $key || ! $lookup->has($key)) {
                throw ValidationException::withMessages([$field => 'El recurso seleccionado ya no está disponible en esta experiencia.']);
            }

            return $lookup->get($key);
        };
        foreach ($input['pending_media'] ?? [] as $edit) {
            $row = $resolve($edit['key'], 'pending_media');
            abort_unless(preg_match('/^(image:|video:|link:)/', $edit['key']), 422);
            $row->fill(collect($edit)->only(['alt', 'description', 'is_public'])->all())->save();
        }
        $order = [];
        foreach ($input['media_order'] ?? [] as $key) {
            $row = $resolve($key, 'media_order');
            $order[$row->id] = $row;
        }
        if ($key = $input['primary_video'] ?? null) {
            $row = $resolve($key, 'primary_video');
            if ($row->admin_media_id || (! $row->video_url && ! $row->media_asset_id) || ! $row->is_public) {
                throw ValidationException::withMessages(['primary_video' => 'El video principal debe ser un video visible de esta experiencia.']);
            }
            $order += $rows->keyBy('id')->all();
            $first = collect($order)->first(fn ($m) => ! $m->admin_media_id && ($m->video_url || $m->media_asset_id) && $m->is_public);
            if ($first && $first->id !== $row->id) {
                unset($order[$row->id]);
                $next = [];
                foreach ($order as $id => $other) {
                    if ($id === $first->id) {
                        $next[$row->id] = $row;
                    }$next[$id] = $other;
                }
                $order = $next;
            }
        }
        if ($order) {
            $order += $rows->keyBy('id')->all();
            if (array_keys($order) !== $rows->pluck('id')->all()) {
                foreach (array_values($order) as $i => $row) {
                    $row->update(['sort_order' => $i]);
                }
            }
        }
        if ($key = $input['cover_key'] ?? null) {
            $row = $resolve($key, 'cover_key');
            if (! $row->admin_media_id || ! $row->is_public) {
                throw ValidationException::withMessages(['cover_key' => 'Elige una fotografía visible como portada.']);
            }
            if (! $row->is_cover || $rows->where('is_cover', true)->count() !== 1) {
                $profile->media()->where('is_cover', true)->update(['is_cover' => false]);
                $row->update(['is_cover' => true]);
            }
        }
    }
}
