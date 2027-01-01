<?php

namespace App\Services\Website\Organizer;

use App\Models\Package;
use App\Models\User;
use App\Models\WebsiteCommercialProfile;
use App\Services\Authorization\AuthorizationService;
use App\Services\Inventory\AuditService;
use Illuminate\Support\Facades\DB;

final class ExperienceManager
{
    public function listing(User $actor, array $input)
    {
        app(AuthorizationService::class)->authorize($actor, 'website.packages.manage');
        $v = validator($input, ['q' => 'nullable|string|max:100', 'status' => 'nullable|in:draft,published,hidden,archived', 'category' => 'nullable|integer|exists:event_types,id', 'media' => 'nullable|in:photos,video,missing', 'sort' => 'nullable|in:name,updated,order', 'page' => 'nullable|integer|min:1'])->validate();
        $query = Package::with(['commercialProfile.media', 'commercialProfile.eventTypes'])
            ->when(filled($v['q'] ?? null), fn ($q) => $q->where(fn ($q) => $q->where('name', 'like', '%'.$v['q'].'%')->orWhereHas('commercialProfile', fn ($p) => $p->where('name', 'like', '%'.$v['q'].'%'))))
            ->when(filled($v['status'] ?? null), fn ($q) => $q->whereHas('commercialProfile', fn ($p) => $p->where('status', $v['status'])))
            ->when(filled($v['category'] ?? null), fn ($q) => $q->whereHas('commercialProfile.eventTypes', fn ($p) => $p->where('event_types.id', $v['category'])))
            ->when(($v['media'] ?? '') === 'photos', fn ($q) => $q->whereHas('commercialProfile.media', fn ($m) => $m->whereNotNull('admin_media_id')))
            ->when(($v['media'] ?? '') === 'video', fn ($q) => $q->whereHas('commercialProfile.media', fn ($m) => $m->where(fn ($m) => $m->whereNotNull('video_url')->orWhereNotNull('media_asset_id'))))
            ->when(($v['media'] ?? '') === 'missing', fn ($q) => $q->whereDoesntHave('commercialProfile.media'));
        if (($v['sort'] ?? '') === 'updated') {
            $query->orderByDesc(WebsiteCommercialProfile::select('updated_at')->whereColumn('package_id', 'packages.id')->limit(1));
        } elseif (($v['sort'] ?? '') === 'order') {
            $query->orderBy(WebsiteCommercialProfile::select('sort_order')->whereColumn('package_id', 'packages.id')->limit(1));
        } else {
            $query->orderBy('name');
        }

        return $query->orderBy('id')->paginate(12)->withQueryString();
    }

    public function validateInput(array $input): array
    {
        $rules = \App\Http\Requests\Website\ExperienceEditorRequest::class;

        return validator($input, $rules::editorRules(), $rules::editorMessages(), $rules::editorAttributes())->validate() + ['event_type_ids' => []];
    }

    public function save(User $actor, int $packageId, array $input): WebsiteCommercialProfile
    {
        $auth = app(AuthorizationService::class);
        $auth->authorize($actor, 'website.packages.manage');
        $v = $this->validateInput($input);
        $lines = fn ($value) => array_values(array_filter(array_map('trim', preg_split('/\R/u', $value ?? ''))));
        $videos = array_map(fn ($url) => app(VideoUrl::class)->normalize($url), $lines($v['additional_videos'] ?? ''));
        abort_if(count($videos) > 12, 422, 'Máximo 12 videos adicionales.');
        app(VideoUrl::class)->normalize($v['video_url'] ?? null);
        foreach ($v['media'] ?? [] as $media) {
            if (! empty($media['video_url'])) {
                app(VideoUrl::class)->normalize($media['video_url']);
            }
        }
        $features = $lines($v['feature_lines'] ?? '');
        $included = $lines($v['included_lines'] ?? '');
        abort_if(count($features) > 30 || count($included) > 30, 422, 'Máximo 30 características o servicios.');

        return DB::transaction(function () use ($actor, $packageId, $v, $features, $included, $videos, $auth) {
            Package::whereKey($packageId)->lockForUpdate()->firstOrFail();
            $p = WebsiteCommercialProfile::where('package_id', $packageId)->lockForUpdate()->first() ?? new WebsiteCommercialProfile(['package_id' => $packageId, 'status' => 'draft', 'revision' => 0]);
            abort_unless((int) $p->revision === (int) $v['revision'], 409, 'La experiencia cambió. Recarga para conservar ambas ediciones.');
            app(ExperienceEditorMedia::class)->authorizeChanges($actor, $p, $v);
            app(ExperienceEditorMedia::class)->validateSelections($v);
            app(ExperienceEditorMedia::class)->validateKeys($p, $v);
            $protectedMedia = collect($p->experience_draft ?? [])->only(['media', 'media_asset_ids', 'video_asset_ids', 'video_url', 'additional_videos', 'media_order', 'cover_key', 'primary_video', 'pending_media'])->all();
            $canManageMedia = $auth->allows($actor, 'website.media.manage');
            if (! $canManageMedia && $v['mode'] === 'publish') {
                app(ExperienceEditorMedia::class)->authorizeChanges($actor, $p, $protectedMedia);
                $v = array_replace($protectedMedia, $v);
            }
            if ($v['mode'] === 'draft') {
                $p->experience_draft = array_replace($canManageMedia ? [] : $protectedMedia, collect($v)->except(['revision', 'mode', 'rights_confirmed'])->all());
                $p->revision++;
                $p->updated_by = $actor->id;
                $p->save();
                app(AuditService::class)->record($actor->id, 'website.experience.draft', 'website_commercial_profile', $p->id, ['revision' => $p->revision]);

                return $p;
            }
            $auth->authorize($actor, 'website.publish');
            $price = isset($v['price']) ? \App\Services\Commercial\Fixed::parse($v['price']) : null;
            if ($price !== $p->price_cents || $v['price_mode'] !== ($p->price_mode ?? 'quote')) {
                $auth->authorize($actor, 'commercial.prices');
            }
            if ($videos || ! empty($v['video_asset_ids'])) {
                $auth->authorize($actor, 'website.media.manage');
            }
            $payload = collect($v)->except(['editor_tab', 'media_order', 'cover_key', 'primary_video', 'pending_media', 'mode', 'feature_lines', 'included_lines', 'additional_videos', 'duration', 'personalization', 'observations', 'seo_title', 'seo_description'])->all();
            $payload['video_url'] = array_key_exists('video_url', $v) ? $v['video_url'] : $p->media()->whereNull('title')->whereNotNull('video_url')->value('video_url');
            $payload['features'] = $features;
            $payload['experience_details'] = collect($v)->only(['duration', 'personalization', 'observations', 'seo_title', 'seo_description'])->all() + ['included' => $included];
            $payload['show_price'] = in_array($v['price_mode'], ['fixed', 'from']);
            $payload['status'] = 'published';
            $p = app(CommercialContent::class)->saveProfile($actor, 'package', $packageId, $payload, recordPackagePublication: false);
            foreach ($videos as $i => $video) {
                $p->media()->firstOrCreate(['video_url' => $video['url']], ['title' => 'Video adicional', 'provider' => $video['provider'], 'alt' => $p->name, 'sort_order' => 110 + $i, 'is_public' => true]);
            }
            foreach ($v['video_asset_ids'] ?? [] as $assetId) {
                $asset = \App\Models\WebsiteMediaAsset::whereKey($assetId)->whereNull('archived_at')->whereNotNull('rights_confirmed_at')->firstOrFail();
                abort_unless(in_array($asset->mime, ['video/mp4', 'video/webm'], true) && $asset->path && \Illuminate\Support\Facades\Storage::disk('local')->exists($asset->path), 422, 'Selecciona un video MP4 o WebM disponible y autorizado.');
                $p->media()->firstOrCreate(['media_asset_id' => $assetId], ['title' => $asset->title, 'alt' => $asset->alt, 'provider' => 'library', 'sort_order' => 150, 'is_public' => true]);
            }
            app(ExperienceEditorMedia::class)->apply($p, $v, $videos);
            $p->experience_draft = null;
            $p->save();
            app(\App\Services\Packages\PackagePublicContent::class)->recordCommercialPublication($actor, $p);

            return $p;
        });
    }

    public function state(User $actor, int $id, int $revision, string $state): void
    {
        $auth = app(AuthorizationService::class);
        $auth->authorize($actor, 'website.packages.manage');
        $auth->authorize($actor, 'website.publish');
        abort_unless(in_array($state, ['hidden', 'archived'], true), 422);
        DB::transaction(function () use ($actor, $id, $revision, $state) {
            $p = WebsiteCommercialProfile::whereNotNull('package_id')->whereKey($id)->lockForUpdate()->firstOrFail();
            abort_unless((int) $p->revision === $revision, 409, 'La experiencia cambió. Recarga antes de continuar.');
            $p->update(['status' => $state, 'revision' => $revision + 1, 'updated_by' => $actor->id]);
            app(AuditService::class)->record($actor->id, 'website.experience.state', 'website_commercial_profile', $id, ['status' => $state]);
        });
    }
}
