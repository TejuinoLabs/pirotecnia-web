<?php

namespace App\Services\Website;

use App\Models\User;
use App\Models\WebsiteContent;
use App\Models\WebsiteMediaAsset;
use App\Services\Authorization\AuthorizationService;
use App\Services\Inventory\AuditService;
use App\Services\Website\Organizer\VideoUrl;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

final class WebsiteMediaLibrary
{
    public function authorize(User $actor): void
    {
        $auth = app(AuthorizationService::class);
        abort_unless($auth->allows($actor, 'settings.manage') || $auth->allows($actor, 'website.media.manage'), 403);
    }

    public function available(): bool
    {
        return Schema::hasTable('website_media_assets');
    }

    /** Existing CMS files become discoverable metadata, without copying or publishing files or confirming rights. */
    public function discover(User $actor): void
    {
        $this->authorize($actor);
        WebsiteContent::whereNotNull('media_path')->orderBy('id')->chunkById(100, function ($rows) use ($actor) {
            foreach ($rows as $r) {
                if (! app(PublicWebsiteService::class)->mediaAvailable($r)) {
                    continue;
                }WebsiteMediaAsset::firstOrCreate(['origin_hash' => hash('sha256', $r->media_path)], ['id' => (string) Str::uuid(), 'title' => $r->title ?: PublicWebsiteService::SECTIONS[$r->section], 'alt' => $r->payload['alt'] ?? '', 'path' => $r->media_path, 'mime' => $r->media_mime, 'width' => $r->media_width, 'height' => $r->media_height, 'rights_evidence' => $r->publication_evidence, 'created_by' => $actor->id]);
            }
        });
    }

    public function discoverCommercial(User $actor): void
    {
        $this->authorize($actor);
        if (! Schema::hasTable('website_commercial_media')) {
            return;
        }
        $files = DB::table('admin_media')->whereIn('id', DB::table('website_commercial_media')->whereNotNull('admin_media_id')->select('admin_media_id'))->where('kind', 'image')->orderBy('id');
        $files->chunkById(100, function ($rows) use ($actor) {
            foreach ($rows as $file) {
                if (! Storage::disk('local')->exists($file->path)) {
                    continue;
                }WebsiteMediaAsset::firstOrCreate(['origin_hash' => hash('sha256', $file->path)], ['id' => (string) Str::uuid(), 'title' => 'Imagen comercial existente', 'alt' => '', 'path' => $file->path, 'mime' => $file->mime_type, 'created_by' => $actor->id]);
            }
        });
        \App\Models\Product::whereNotNull('image_url')->orderBy('id')->chunkById(100, function ($rows) use ($actor) {
            foreach ($rows as $product) {
                if (! preg_match('~/admin/media/([a-f0-9-]{36})(?:\?|$)~i', $product->image_url, $m)) {
                    continue;
                }$file = DB::table('admin_media')->where('id', $m[1])->where('kind', 'image')->first();
                if (! $file || ! Storage::disk('local')->exists($file->path)) {
                    continue;
                }WebsiteMediaAsset::firstOrCreate(['origin_hash' => hash('sha256', $file->path)], ['id' => (string) Str::uuid(), 'title' => $product->display_name, 'alt' => '', 'path' => $file->path, 'mime' => $file->mime_type, 'created_by' => $actor->id]);
            }
        });
    }

    public function search(User $actor, array $input = [])
    {
        $this->authorize($actor);
        $v = validator($input, ['q' => 'nullable|string|max:100', 'kind' => 'nullable|in:image,video', 'page' => 'nullable|integer|min:1'])->validate();

        return WebsiteMediaAsset::whereNull('archived_at')->when(filled($v['q'] ?? null), fn ($q) => $q->where(fn ($q) => $q->where('title', 'like', '%'.$v['q'].'%')->orWhere('alt', 'like', '%'.$v['q'].'%')))->when(($v['kind'] ?? null) === 'image', fn ($q) => $q->where('mime', 'like', 'image/%'))->when(($v['kind'] ?? null) === 'video', fn ($q) => $q->where(fn ($q) => $q->whereNotNull('video_url')->orWhere('mime', 'like', 'video/%')))->latest('created_at')->orderBy('id')->paginate(24)->withQueryString()->through(fn ($a) => $this->project($a));
    }

    public function save(User $actor, array $input, ?UploadedFile $file = null): WebsiteMediaAsset
    {
        $this->authorize($actor);
        $v = validator($input + ['file' => $file], ['upload_id' => 'nullable|uuid', 'id' => 'nullable|uuid|exists:website_media_assets,id', 'revision' => 'required|integer|min:0', 'title' => 'required|string|max:255', 'alt' => 'nullable|string|max:255', 'rights_evidence' => 'required|string|max:2000', 'rights_confirmed' => 'required|accepted', 'video_url' => 'nullable|string|max:2048', 'file' => 'nullable|file|mimetypes:'.implode(',', PublicWebsiteService::MIMES).'|max:20480'])->validate();
        if (! empty($v['upload_id'])) {
            $v['upload_id'] = strtolower($v['upload_id']);
        }
        $video = app(VideoUrl::class)->normalize($v['video_url'] ?? null);
        abort_if($file && $video, 422, 'Selecciona un archivo o un enlace de video.');
        $uploadHash = hash('sha256', json_encode([$actor->id, collect($v)->only(['title', 'alt', 'rights_evidence'])->all(), $video['url'] ?? null, $file ? hash_file('sha256', $file->getRealPath()) : null], JSON_THROW_ON_ERROR));
        $stored = null;
        try {
            return DB::transaction(function () use ($actor, $v, $file, $video, $uploadHash, &$stored) {
                if (! isset($v['id']) && ! empty($v['upload_id']) && ($known = WebsiteMediaAsset::whereKey($v['upload_id'])->lockForUpdate()->first())) {
                    abort_unless((int) $known->created_by === $actor->id && hash_equals($known->upload_hash ?? '', $uploadHash) && ! $known->archived_at, 409, 'La clave de carga corresponde a otro recurso. Revisa la biblioteca antes de repetir.');

                    return $known;
                }
                $asset = isset($v['id']) ? WebsiteMediaAsset::whereKey($v['id'])->lockForUpdate()->firstOrFail() : new WebsiteMediaAsset;
                abort_unless((int) ($asset->revision ?? 0) === (int) $v['revision'], 409, 'El archivo cambió. Recarga su información.');
                // Replacing is a new resource; old references and historical revisions retain their original file.
                abort_if($asset->exists && ($file || ($video && $video['url'] !== $asset->video_url)), 422, 'Agrega el reemplazo como un archivo nuevo y selecciónalo en el contenido.');
                if (! $asset->exists && $video) {
                    abort_if(WebsiteMediaAsset::where('origin_hash', hash('sha256', $video['url']))->exists(), 422, 'Este video ya está en la biblioteca. Selecciónalo desde Archivos existentes.');
                }
                if (! $asset->exists) {
                    abort_unless($file || $video, 422, 'Selecciona un archivo o un video.');
                    $asset->id = $v['upload_id'] ?? (string) Str::uuid();
                    $asset->upload_hash = $uploadHash;
                    $asset->created_by = $actor->id;
                }
                if ($file) {
                    $stored = app(WebsiteContentService::class)->storeMedia($file);
                    [$asset->path,$asset->mime,$asset->width,$asset->height] = $stored;
                }
                if ($video) {
                    $asset->video_url = $video['url'];
                    $asset->provider = $video['provider'];
                }
                abort_unless($asset->video_url || filled($v['alt'] ?? null), 422, 'Describe la imagen o el video para quienes usan lectores de pantalla.');
                $asset->fill(collect($v)->only(['title', 'alt', 'rights_evidence'])->all());
                $asset->rights_confirmed_at = now();
                $asset->origin_hash = hash('sha256', $asset->path ?? $asset->video_url);
                $asset->revision = (int) $v['revision'] + 1;
                $asset->save();
                app(AuditService::class)->record($actor->id, 'website.media.saved', 'website_media_asset', 0, ['asset_id' => $asset->id, 'revision' => $asset->revision]);

                return $asset;
            });
        } catch (\Throwable $e) {
            if ($stored) {
                app(WebsiteContentService::class)->deleteMediaFiles($stored[0]);
            }if ($e instanceof \Illuminate\Database\UniqueConstraintViolationException && ! empty($v['upload_id']) && ($known = WebsiteMediaAsset::find($v['upload_id'])) && (int) $known->created_by === $actor->id && hash_equals($known->upload_hash ?? '', $uploadHash)) {
                return $known;
            }throw $e;
        }
    }

    public function project(WebsiteMediaAsset $a): array
    {
        $video = null;
        try {
            $video = $a->video_url ? app(VideoUrl::class)->normalize($a->video_url) : null;
        } catch (\Illuminate\Validation\ValidationException) {
        }

        return ['width' => $a->width, 'height' => $a->height, 'aspect_ratio' => $a->width && $a->height ? $a->width / $a->height : null, 'id' => $a->id, 'title' => $a->title, 'alt' => $a->alt, 'mime' => $a->mime, 'video' => $video, 'image' => $a->path ? route('settings.website.library.file', ['asset' => $a->id]) : null, 'revision' => $a->revision, 'rights_evidence' => $a->rights_evidence, 'rights_confirmed' => (bool) $a->rights_confirmed_at];
    }

    public function uses(WebsiteMediaAsset $a): array
    {
        $needle = $a->path ?? $a->video_url;
        $uses = WebsiteContent::when($a->path, fn ($q) => $q->where('media_path', $a->path), fn ($q) => $q->where('payload->video_url', $a->video_url))->get(['id', 'title', 'section'])->map(fn ($r) => ['title' => $r->title ?: PublicWebsiteService::SECTIONS[$r->section], 'url' => route('settings.website.index', ['section' => $r->section, 'edit' => $r->id])])->all();
        $history = DB::table('website_revisions')->where(fn ($q) => $q->where('snapshot', 'like', '%'.$needle.'%')->orWhere('snapshot', 'like', '%'.str_replace('/', '\\/', $needle).'%'))->count();
        if ($history) {
            $uses[] = ['title' => $history.' revisiones históricas conservan este recurso', 'url' => null];
        }
        if (Schema::hasTable('website_commercial_media')) {
            $count = $a->path ? DB::table('website_commercial_media')->whereIn('admin_media_id', DB::table('admin_media')->where('path', $a->path)->select('id'))->count() : DB::table('website_commercial_media')->where('video_url', $a->video_url)->count();
            if ($count) {
                $uses[] = ['title' => $count.' usos en contenido comercial', 'url' => null];
            }
        }
        if (Schema::hasColumn('website_commercial_media', 'media_asset_id') && DB::table('website_commercial_media')->where('media_asset_id', $a->id)->exists()) {
            $uses[] = ['title' => 'Video vinculado a una experiencia comercial', 'url' => null];
        }
        $editorial = app(\App\Services\Website\Organizer\ExperienceEditorial::class)->read();
        $editorialIds = array_filter(array_merge([$editorial['hero_asset_id'], $editorial['fallback_asset_id']], array_column($editorial['categories'], 'fallback_asset_id')));
        if (in_array($a->id, $editorialIds, true)) {
            $uses[] = ['title' => 'Hero o respaldo editorial de Experiencias', 'url' => route('organizer.experiences.configuration')];
        }
        if ($a->path) {
            $ids = DB::table('admin_media')->where('path', $a->path)->pluck('id');
            $products = \App\Models\Product::where(function ($q) use ($ids) {
                foreach ($ids as $id) {
                    $q->orWhere('image_url', 'like', '%/admin/media/'.$id.'%');
                }
            })->when($ids->isEmpty(), fn ($q) => $q->whereRaw('1=0'))->count();
            if ($products) {
                $uses[] = ['title' => $products.' imágenes principales de productos', 'url' => null];
            }
        }

        return $uses;
    }

    /** Reuse the original private file; only the parent-to-media association is new. */
    public function attachImages(User $actor, $parent, array $ids): void
    {
        if (! $ids) {
            return;
        }$this->authorize($actor);
        $valid = validator(['ids' => $ids], ['ids' => 'array|max:20', 'ids.*' => 'required|uuid|distinct'])->validate();
        $assets = WebsiteMediaAsset::whereIn('id', $ids)->whereNull('archived_at')->where('mime', 'like', 'image/%')->get();
        abort_unless($assets->count() === count($ids), 422, 'Uno de los recursos dejó de estar disponible como imagen.');
        foreach ($assets as $asset) {
            abort_unless($asset->path && Storage::disk('local')->exists($asset->path), 422, 'El archivo ya no está disponible.');
            $admin = DB::table('admin_media')->where('path', $asset->path)->first();
            if (! $admin) {
                $id = (string) Str::uuid();
                DB::table('admin_media')->insert(['id' => $id, 'path' => $asset->path, 'kind' => 'image', 'mime_type' => $asset->mime, 'size' => Storage::disk('local')->size($asset->path), 'created_by' => $actor->id, 'created_at' => now(), 'updated_at' => now()]);
            } else {
                $id = $admin->id;
            }
            $parent->media()->firstOrCreate(['admin_media_id' => $id], ['alt' => $asset->alt ?: $asset->title, 'sort_order' => $parent->media()->count()]);
        }
    }

    public function archive(User $actor, WebsiteMediaAsset $a, int $revision): void
    {
        $this->authorize($actor);
        DB::transaction(function () use ($actor, $a, $revision) {
            $a = WebsiteMediaAsset::whereKey($a->id)->lockForUpdate()->firstOrFail();
            abort_unless($a->revision === $revision, 409);
            abort_if($this->uses($a), 409, 'El archivo sigue utilizado por contenido o revisiones. Se conserva para proteger esas referencias.');
            $a->archived_at = now();
            $a->revision++;
            $a->save();
            app(AuditService::class)->record($actor->id, 'website.media.archived', 'website_media_asset', 0, ['asset_id' => $a->id]);
        });
    }
}
