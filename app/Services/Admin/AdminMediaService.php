<?php

namespace App\Services\Admin;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\URL;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

class AdminMediaService
{
    public function upload(UploadedFile $file, string $kind, int $actor): array
    {
        $mime = $file->getMimeType();
        $extensions = $kind === 'image' ? ['image/jpeg' => 'jpg', 'image/png' => 'png', 'image/webp' => 'webp'] : ['video/mp4' => 'mp4', 'video/quicktime' => 'mov', 'video/webm' => 'webm'];
        if (! isset($extensions[$mime]) || $file->getSize() > ($kind === 'image' ? 10 : 50) * 1024 * 1024) {
            throw ValidationException::withMessages(['file' => 'Tipo o tamaño de archivo no permitido. Imágenes: JPG, PNG o WebP hasta 10 MB; videos: MP4, MOV o WebM hasta 50 MB.']);
        }
        if ($kind === 'image') {
            $dimensions = @getimagesize($file->getRealPath());
            if (! $dimensions || $dimensions[0] > 12000 || $dimensions[1] > 12000 || $dimensions[0] * $dimensions[1] > 40000000) {
                throw ValidationException::withMessages(['file' => 'La imagen no es válida o excede las dimensiones admitidas.']);
            }
        }
        $id = (string) Str::uuid();
        $path = 'admin-media/'.$id.'.'.$extensions[$mime];
        if (! Storage::disk('local')->put($path, file_get_contents($file->getRealPath()))) {
            throw ValidationException::withMessages(['file' => 'No se pudo guardar el archivo.']);
        }
        try {
            DB::table('admin_media')->insert(['id' => $id, 'path' => $path, 'kind' => $kind, 'mime_type' => $mime, 'size' => $file->getSize(), 'created_by' => $actor, 'created_at' => now(), 'updated_at' => now()]);
        } catch (\Throwable $e) {
            Storage::disk('local')->delete($path);
            throw $e;
        }

        return ['id' => $id, 'url' => $this->url($id)];
    }

    public function url(string $id): string
    {
        abort_unless(auth()->user(), 403);

        return $this->signedUrl($id, $this->grantFingerprint(auth()->user()));
    }

    private function signedUrl(string $id, string $grants): string
    {
        return URL::temporarySignedRoute('admin.media.download', now()->addMinutes(30), ['media' => $id, 'viewer_id' => auth()->id(), 'grants' => $grants]);
    }

    public function grantFingerprint(\App\Models\User $user): string
    {
        return hash('sha256', json_encode([app(\App\Services\Authorization\AuthorizationService::class)->effective($user), DB::table('authorization_scopes')->where('user_id', $user->id)->orderBy('id')->get(['kind', 'resource_id'])->all()], JSON_THROW_ON_ERROR));
    }

    /** Session-authorized product photos must not expire while the POS stays open. */
    public function presentForPos(?string $url, int $product): ?string
    {
        return $url && preg_match('~/admin/media/([a-f0-9-]{36})(?:\?|$)~i', $url)
            ? url('/cashier/products/'.$product.'/image')
            : $url;
    }

    public function present(?string $url): ?string
    {
        if ($url && preg_match('~/admin/media/([a-f0-9-]{36})(?:\?|$)~i', $url, $match)) {
            return DB::table('admin_media')->where('id', $match[1])->exists() ? $this->url($match[1]) : null;
        }

        return $url;
    }

    /** Resolve private photo URLs in one query for list projections. */
    public function presentMany(iterable $urls): array
    {
        $values = collect($urls)->filter()->unique()->values();
        $ids = [];
        foreach ($values as $url) {
            if (preg_match('~/admin/media/([a-f0-9-]{36})(?:\?|$)~i', $url, $m)) {
                $ids[$url] = $m[1];
            }
        }
        $existing = $ids ? DB::table('admin_media')->whereIn('id', array_values($ids))->pluck('id')->flip() : collect();

        $grants = null;
        if ($existing->isNotEmpty()) {
            abort_unless(auth()->user(), 403);
            $grants = $this->grantFingerprint(auth()->user());
        }

        return $values->mapWithKeys(fn ($url) => [$url => isset($ids[$url]) ? (isset($existing[$ids[$url]]) ? $this->signedUrl($ids[$url], $grants) : null) : $url])->all();
    }

    public function assertReference(?string $url, string $kind): void
    {
        if (! $url || ! preg_match('~/admin/media/([a-f0-9-]{36})(?:\?|$)~i', $url, $match)) {
            return;
        }
        $row = DB::table('admin_media')->where('id', $match[1])->lockForUpdate()->first();
        if (! $row || $row->kind !== $kind || ! Storage::disk('local')->exists($row->path)) {
            throw ValidationException::withMessages([$kind === 'video' ? 'video_url' : 'image_url' => 'El archivo no está disponible o su tipo no corresponde. Vuelve a subirlo antes de guardar.']);
        }
    }

    public function prune(): int
    {
        $count = 0;
        foreach (DB::table('admin_media')->where('created_at', '<', now()->subDay())->cursor() as $media) {
            $count += DB::transaction(function () use ($media) {
                $row = DB::table('admin_media')->where('id', $media->id)->lockForUpdate()->first();
                if (! $row) {
                    return 0;
                }
                if (\Illuminate\Support\Facades\Schema::hasTable('product_authoring_media') && DB::table('product_authoring_media as m')->join('product_authoring_drafts as d', 'd.id', '=', 'm.draft_id')->where('m.media_id', $media->id)->where('d.status', 'open')->exists()) {
                    return 0;
                }
                if (\Illuminate\Support\Facades\Schema::hasColumn('inventory_assets', 'photo_media_id') && (DB::table('inventory_assets')->where('photo_media_id', $media->id)->exists() || DB::table('inventory_audits')->where('entity_type', 'inventory_asset')->where('new_values->photo_media_id', $media->id)->exists())) {
                    return 0;
                }
                foreach (['employees' => 'image_url', 'products' => 'image_url', 'equipments' => 'image_url', 'event_types' => 'image_url', 'packages' => 'video_url'] as $table => $column) {
                    if (DB::table($table)->where($column, 'like', '%/admin/media/'.$media->id.'%')->exists()) {
                        return 0;
                    }
                }
                if (! Storage::disk('local')->delete($row->path)) {
                    return 0;
                }
                DB::table('admin_media')->where('id', $media->id)->delete();

                return 1;
            });
        }

        return $count;
    }
}
