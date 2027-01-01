<?php

namespace App\Services\Website\Organizer;

use App\Models\Package;
use App\Models\Product;
use App\Models\User;
use App\Models\WebsiteCommercialProfile;
use App\Models\WebsitePortfolioEvent;
use App\Services\Admin\AdminMediaService;
use App\Services\Authorization\AuthorizationService;
use App\Services\Commercial\Fixed;
use App\Services\Inventory\AuditService;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;
use Illuminate\Validation\Rule;

final class CommercialContent
{
    public function available(): bool
    {
        return Schema::hasTable('website_commercial_profiles');
    }

    public function profile(User $actor, string $kind, int $id): WebsiteCommercialProfile
    {
        abort_unless(in_array($kind, ['product', 'package'], true), 404);
        app(AuthorizationService::class)->authorize($actor, 'website.'.$kind.'s.manage');
        $subject = $kind === 'product' ? Product::findOrFail($id) : Package::findOrFail($id);

        return WebsiteCommercialProfile::firstOrNew([$kind.'_id' => $subject->id], ['revision' => 0, 'status' => 'draft']);
    }

    public function saveProfile(User $actor, string $kind, int $id, array $input, array $images = [], bool $recordPackagePublication = true): WebsiteCommercialProfile
    {
        $this->profile($actor, $kind, $id);
        if (isset($input['price_mode'])) {
            $input['show_price'] = in_array($input['price_mode'], ['fixed', 'from'], true);
        }
        $v = Validator::make($input, ['revision' => 'required|integer|min:0', 'name' => 'nullable|string|max:255', 'summary' => 'nullable|string|max:1000', 'description' => 'nullable|string|max:10000', 'visual_category' => ['nullable', 'string', Rule::in(app(OrganizerConfiguration::class)->read()['visual_categories'])], 'slug' => 'sometimes|nullable|alpha_dash|max:180', 'experience_details' => 'sometimes|array:duration,included,personalization,observations,seo_title,seo_description', 'experience_details.duration' => 'nullable|string|max:180', 'experience_details.included' => 'sometimes|array|max:30', 'experience_details.included.*' => 'string|max:255', 'experience_details.personalization' => 'nullable|string|max:2000', 'experience_details.observations' => 'nullable|string|max:2000', 'experience_details.seo_title' => 'nullable|string|max:100', 'experience_details.seo_description' => 'nullable|string|max:180', 'features' => 'nullable|array|max:30', 'features.*' => 'string|max:255', 'price_mode' => 'nullable|in:fixed,from,quote,hidden', 'commercial_terms' => 'nullable|string|max:5000', 'price' => ['nullable', 'string', 'regex:/^\d{1,9}(?:\.\d{1,2})?$/D'], 'show_price' => 'required|boolean', 'featured' => 'required|boolean', 'sort_order' => 'required|integer|between:0,100000', 'status' => 'required|in:draft,published,hidden,archived', 'event_type_ids' => 'nullable|array|max:30', 'event_type_ids.*' => 'integer|distinct|exists:event_types,id', 'video_url' => 'nullable|string|max:2048', 'rights_confirmed' => 'accepted_if:status,published', 'media_asset_ids' => 'nullable|array|max:20', 'media_asset_ids.*' => 'required|uuid|distinct', 'media' => 'nullable|array|max:55', 'media.*.id' => 'required|integer', 'media.*.video_url' => 'sometimes|nullable|string|max:2048', 'media.*.alt' => 'required|string|max:255', 'media.*.description' => 'nullable|string|max:1000', 'media.*.sort_order' => 'required|integer|between:0,100000', 'media.*.is_cover' => 'required|boolean', 'media.*.is_public' => 'sometimes|boolean', 'media.*.remove' => 'sometimes|boolean'], ['rights_confirmed.accepted_if' => 'Confirma que revisaste los derechos de imagen y autorizaste el contenido antes de publicar.'])->validate();
        if (in_array($v['price_mode'] ?? null, ['fixed', 'from'], true) && (! isset($v['price']) || Fixed::parse($v['price']) <= 0)) {
            throw \Illuminate\Validation\ValidationException::withMessages(['price' => 'Configura un precio comercial mayor que cero o elige cotización personalizada.']);
        }
        $video = app(VideoUrl::class)->normalize($v['video_url'] ?? null);
        if ($kind === 'package' && $v['status'] === 'published') {
            abort_if(in_array(Package::findOrFail($id)->status, ['inactive', 'archived']), 422, 'Activa una versión del paquete antes de publicarlo.');
        }
        if ($kind === 'package' && $v['status'] === 'archived') {
            app(AuthorizationService::class)->authorize($actor, 'website.publish');
        }
        if ($v['status'] === 'published') {
            app(AuthorizationService::class)->authorize($actor, 'website.publish');
            abort_unless(trim($v['name'] ?? '') !== '' && trim($v['summary'] ?? '') !== '', 422, 'Completa nombre y descripción comercial antes de publicar.');
        }

        return $this->transactionWithUploads(function (array &$uploads) use ($actor, $kind, $id, $v, $video, $images, $recordPackagePublication) {
            // A subject row also serializes creation of its unique optional commercial extension.
            ($kind === 'product' ? Product::query() : Package::query())->whereKey($id)->lockForUpdate()->firstOrFail();
            $p = WebsiteCommercialProfile::where($kind.'_id', $id)->lockForUpdate()->first() ?? new WebsiteCommercialProfile([$kind.'_id' => $id]);
            abort_unless((int) ($p->revision ?? 0) === (int) $v['revision'], 409, 'La ficha cambió. Recarga antes de guardar.');
            if ($p->status === 'published') {
                app(AuthorizationService::class)->authorize($actor, 'website.publish');
            }
            if ($kind === 'package') {
                $price = isset($v['price']) ? Fixed::parse($v['price']) : null;
                if ($price !== $p->price_cents || ($v['price_mode'] ?? null) !== $p->price_mode || (bool) $v['show_price'] !== (bool) $p->show_price) {
                    app(AuthorizationService::class)->authorize($actor, 'commercial.prices');
                }
                $mediaChanged = (bool) ($images || ($v['media_asset_ids'] ?? []));
                foreach ($v['media'] ?? [] as $row) {
                    $current = $p->media()->whereKey($row['id'])->firstOrFail();
                    $mediaChanged = $mediaChanged || ! empty($row['remove']);
                    foreach (['alt', 'description', 'sort_order', 'is_cover', 'is_public', 'video_url'] as $field) {
                        if (array_key_exists($field, $row) && (in_array($field, ['is_cover', 'is_public'], true) ? (bool) $row[$field] !== (bool) $current->$field : (string) $row[$field] !== (string) $current->$field)) {
                            $mediaChanged = true;
                        }
                    }
                }
                $currentVideo = $p->media()->whereNotNull('video_url')->whereNull('title')->first()?->video_url;
                if (($video['url'] ?? null) !== $currentVideo || $mediaChanged) {
                    app(AuthorizationService::class)->authorize($actor, 'website.media.manage');
                }
            }
            $previousCommercial = $p->only(['price_cents', 'price_mode', 'status']);
            $p->fill(collect($v)->only(['name', 'summary', 'description', 'visual_category', 'features', 'show_price', 'featured', 'sort_order', 'status', 'price_mode', 'commercial_terms', 'experience_details'])->all());
            $p->price_cents = isset($v['price']) ? Fixed::parse($v['price']) : null;
            $p->slug = $v['slug'] ?? substr(Str::slug($v['name'] ?? '') ?: $kind.'-'.$id, 0, 180);
            $p->updated_by = $actor->id;
            $p->revision = (int) $v['revision'] + 1;
            $p->save();
            $p->eventTypes()->sync($v['event_type_ids'] ?? []);
            $this->saveMedia($actor, $p, 'profile_id', $v['media'] ?? [], $images, $video, $uploads, true, $v['media_asset_ids'] ?? []);
            if ($p->status === 'published' && $kind !== 'package') {
                abort_unless($p->media()->whereNotNull('admin_media_id')->exists(), 422, 'Agrega al menos una fotografía autorizada antes de publicar.');
            }
            app(AuditService::class)->record($actor->id, 'website.commercial.profile', 'website_commercial_profile', $p->id, ['status' => $p->status, 'revision' => $p->revision, 'previous_commercial' => $previousCommercial, 'price_cents' => $p->price_cents, 'price_mode' => $p->price_mode]);

            if ($kind === 'package' && $recordPackagePublication) {
                app(\App\Services\Packages\PackagePublicContent::class)->recordCommercialPublication($actor, $p);
            }

            return $p;
        });
    }

    public function savePortfolio(User $actor, ?int $id, array $input, array $images = []): WebsitePortfolioEvent
    {
        app(AuthorizationService::class)->authorize($actor, 'website.portfolio.manage');
        $v = Validator::make($input, ['revision' => 'required|integer|min:0', 'title' => 'required|string|max:255', 'description' => 'nullable|string|max:10000', 'event_id' => 'nullable|integer|exists:events,id', 'event_type_id' => 'nullable|integer|exists:event_types,id', 'category' => ['nullable', 'string', Rule::in(app(OrganizerConfiguration::class)->read()['portfolio_categories'])], 'public_location' => 'nullable|string|max:255', 'performed_on' => 'nullable|date_format:Y-m-d|before_or_equal:today', 'featured' => 'required|boolean', 'status' => 'required|in:draft,published,hidden', 'rights_confirmed' => 'accepted_if:status,published', 'videos' => 'nullable|array|max:15', 'videos.*' => 'nullable|string|max:2048', 'media_asset_ids' => 'nullable|array|max:20', 'media_asset_ids.*' => 'required|uuid|distinct', 'media' => 'nullable|array|max:55', 'media.*.id' => 'required|integer', 'media.*.alt' => 'required|string|max:255', 'media.*.description' => 'nullable|string|max:1000', 'media.*.sort_order' => 'required|integer|between:0,100000', 'media.*.is_cover' => 'required|boolean', 'media.*.remove' => 'sometimes|boolean'], ['rights_confirmed.accepted_if' => 'Confirma que revisaste los derechos de imagen y autorizaste el contenido antes de publicar.'])->validate();
        $videos = array_values(array_filter(array_map(fn ($url) => app(VideoUrl::class)->normalize($url), $v['videos'] ?? [])));

        return $this->transactionWithUploads(function (array &$uploads) use ($actor, $id, $v, $videos, $images) {
            $p = $id ? WebsitePortfolioEvent::whereKey($id)->lockForUpdate()->firstOrFail() : new WebsitePortfolioEvent;
            abort_unless((int) ($p->revision ?? 0) === (int) $v['revision'], 409, 'La publicación cambió. Recarga antes de guardar.');
            if ($v['status'] === 'published' || $p->status === 'published') {
                app(AuthorizationService::class)->authorize($actor, 'website.publish');
            }
            if (! empty($v['event_id'])) {
                app(AuthorizationService::class)->authorize($actor, 'events.view');
            }
            $p->fill(collect($v)->only(['title', 'description', 'event_id', 'event_type_id', 'category', 'public_location', 'performed_on', 'featured', 'status'])->all());
            $p->slug = substr(Str::slug($v['title']) ?: 'evento', 0, 180);
            $p->updated_by = $actor->id;
            $p->revision = (int) $v['revision'] + 1;
            $p->save();
            $this->saveMedia($actor, $p, 'portfolio_id', $v['media'] ?? [], $images, null, $uploads, false, $v['media_asset_ids'] ?? []);
            $p->media()->whereNotNull('video_url')->whereNotIn('video_url', array_column($videos, 'url'))->delete();
            foreach ($videos as $i => $video) {
                $p->media()->firstOrCreate(['video_url' => $video['url']], ['provider' => $video['provider'], 'alt' => $p->title, 'sort_order' => 100 + $i]);
            }
            if ($p->status === 'published') {
                abort_unless($p->description && $p->media()->whereNotNull('admin_media_id')->exists(), 422, 'Completa descripción y fotografía antes de publicar.');
            }
            app(AuditService::class)->record($actor->id, 'website.portfolio.saved', 'website_portfolio_event', $p->id, ['status' => $p->status, 'revision' => $p->revision]);

            return $p;
        });
    }

    /** A failed publication must roll back database rows and its newly uploaded private files. */
    private function transactionWithUploads(callable $callback): mixed
    {
        $uploads = [];
        try {
            return DB::transaction(function () use ($callback, &$uploads) {
                return $callback($uploads);
            });
        } catch (\Throwable $error) {
            foreach ($uploads as $path) {
                try {
                    if (! DB::table('admin_media')->where('path', $path)->exists()) {
                        Storage::disk('local')->delete($path);
                    }
                } catch (\Throwable) {/* Preserve the original failure. */
                }
            }throw $error;
        }
    }

    private function saveMedia(User $actor, $parent, string $foreign, array $rows, array $images, ?array $video, array &$uploads, bool $replaceVideo = true, array $assetIds = []): void
    {
        Validator::make(['images' => $images], ['images' => 'array|max:20', 'images.*' => 'file|image|mimes:jpg,jpeg,png,webp|max:10240'])->validate();
        $removed = collect($rows)->where('remove', true)->pluck('id');
        abort_if($parent->media()->whereNotIn('id', $removed)->whereNotNull('admin_media_id')->count() + count($images) + count($assetIds) > 40, 422, 'Puedes conservar hasta 40 fotografías por publicación.');
        foreach ($rows as $row) {
            $m = $parent->media()->whereKey($row['id'])->firstOrFail();
            if (($row['remove'] ?? false) && ($m->admin_media_id || ($parent instanceof WebsiteCommercialProfile && $parent->package_id && $m->title))) {
                $m->delete();

                continue;
            }
            if (array_key_exists('video_url', $row) && ! $m->admin_media_id && ! $m->media_asset_id && $m->title) {
                $replacement = app(VideoUrl::class)->normalize($row['video_url']);
                abort_unless($replacement, 422, 'Escribe el enlace de video o utiliza Retirar para quitarlo.');
                $m->video_url = $replacement['url'];
                $m->provider = $replacement['provider'];
            }
            $m->fill(collect($row)->only(['alt', 'description', 'sort_order', 'is_cover'])->all());
            if ($parent instanceof WebsiteCommercialProfile && $parent->package_id && array_key_exists('is_public', $row)) {
                $m->is_public = $row['is_public'];
            }
            if (! $m->admin_media_id) {
                $m->is_cover = false;
            }
            $m->save();
        }
        foreach ($images as $i => $image) {
            $upload = app(AdminMediaService::class)->upload($image, 'image', $actor->id);
            $uploads[] = DB::table('admin_media')->where('id', $upload['id'])->value('path');
            $parent->media()->create(['admin_media_id' => $upload['id'], 'alt' => $parent->name ?? $parent->title ?? 'Fotografía comercial', 'sort_order' => $parent->media()->count()]);
        }
        if ($replaceVideo) {
            $existing = $parent->media()->whereNotNull('video_url')->whereNull('title');
            // The legacy single-video form owns only its original general video slot.
            // Named/new-editor videos and presentation overrides remain independently managed.
            if ($parent instanceof WebsiteCommercialProfile && $parent->product_id && app(\App\Services\Products\ProductContentService::class)->available()) {
                $existing->whereNull('presentation_id')->whereNull('title');
            }
            if ($video) {
                $existing->where('video_url', '!=', $video['url'])->delete();
                $parent->media()->firstOrCreate(['video_url' => $video['url']], ['provider' => $video['provider'], 'alt' => $parent->name ?? 'Video demostrativo', 'sort_order' => 100]);
            } else {
                $existing->delete();
            }
        }
        app(\App\Services\Website\WebsiteMediaLibrary::class)->attachImages($actor, $parent, $assetIds);
        $generalImages = $parent->media()->whereNotNull('admin_media_id');
        if ($parent instanceof WebsiteCommercialProfile && $parent->product_id && app(\App\Services\Products\ProductContentService::class)->available()) {
            $generalImages->whereNull('presentation_id');
        }
        $covers = (clone $generalImages)->where('is_cover', true)->orderBy('sort_order')->get();
        foreach ($covers->skip(1) as $m) {
            $m->update(['is_cover' => false]);
        }
        if ($covers->isEmpty()) {
            $generalImages->orderBy('sort_order')->first()?->update(['is_cover' => true]);
        }
    }

    public function publicProfile(WebsiteCommercialProfile $p, bool $preview = false, bool $includeDetails = true): array
    {
        abort_unless($preview || $p->status === 'published', 404);
        $p->loadMissing(['media', 'eventTypes']);
        $publicPackage = app(\App\Services\Packages\PackagePublicContent::class)->project($p, $preview);
        $price = CommercialPrice::project($p);

        $media = $p->product_id && app(\App\Services\Products\ProductContentService::class)->available() ? $p->media->whereNull('presentation_id') : $p->media;
        $details = $includeDetails ? app(\App\Services\Products\ProductContentService::class)->publicDetails($p, $preview) : [];

        return ['id' => $p->id, 'product_id' => $p->product_id, 'package_id' => $p->package_id, 'name' => $p->name, 'slug' => $p->slug, 'summary' => $p->summary, 'description' => $p->description, 'features' => $p->features ?? [], 'category' => $p->visual_category, 'featured' => $p->featured, 'price_cents' => $price['amount_cents'], 'price' => $price, 'commercial_terms' => $p->commercial_terms, 'experience_details' => $p->experience_details ?? [], 'event_types' => $p->eventTypes->map(fn ($t) => ['id' => $t->id, 'name' => $t->name])->all(), 'media' => $this->projectMedia($media, $preview), 'url' => $p->package_id ? route('organizer.package', ['profile' => $p->id, 'slug' => $p->slug]) : route('organizer.product', ['profile' => $p->id, 'slug' => $p->slug])] + $publicPackage + $details;
    }

    public function publicPortfolio(WebsitePortfolioEvent $p, bool $preview = false): array
    {
        abort_unless($preview || $p->status === 'published', 404);
        $p->loadMissing(['media', 'eventType']);

        return ['id' => $p->id, 'title' => $p->title, 'slug' => $p->slug, 'description' => $p->description, 'category' => $p->category, 'event_type' => $p->eventType?->name, 'public_location' => $p->public_location, 'date' => $p->performed_on?->toDateString(), 'featured' => $p->featured, 'media' => $this->projectMedia($p->media, $preview), 'url' => route('organizer.portfolio', ['portfolio' => $p->id, 'slug' => $p->slug])];
    }

    private function projectMedia($rows, bool $preview): array
    {
        if (! $preview && app(\App\Services\Products\ProductContentService::class)->available()) {
            $rows = $rows->filter(fn ($m) => $m->is_public);
        }

        $rows->loadMissing('asset');

        return $rows->map(function ($m) use ($preview) {
            $video = null;
            if ($m->media_asset_id && $m->asset && ! $m->asset->archived_at && $m->asset->rights_confirmed_at && str_starts_with($m->asset->mime ?? '', 'video/') && Storage::disk('local')->exists($m->asset->path)) {
                $url = ! $preview && $m->portfolio_id ? route('organizer.portfolio.video', ['media' => $m->id]) : route($preview ? 'settings.website.library.file' : 'organizer.experiences.video', ['asset' => $m->media_asset_id]);
                $video = ['provider' => 'file', 'url' => $url, 'embed' => $url];
            }
            try {
                $video = $m->video_url ? app(VideoUrl::class)->normalize($m->video_url) : $video;
            } catch (\Illuminate\Validation\ValidationException) {/* A revoked provider must never prevent rendering the public page. */
            }

            return ['id' => $m->id, 'title' => $m->title, 'alt' => $m->alt, 'description' => $m->description, 'cover' => $m->is_cover, 'image' => $m->admin_media_id ? route($preview ? 'organizer.admin.media' : 'organizer.media', ['media' => $m->id]) : null, 'video' => $video];
        })->all();
    }
}
