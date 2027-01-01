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

    /** Shared source selection for catalog, editor and POS; resolve fallbacks in one query. */
    public function productPhotoSources(iterable $products): array
    {
        $products = collect($products);
        $sources = $products->pluck('image_url', 'id')->all();
        $parents = DB::table('products')->whereIn('id', $products->pluck('catalog_parent_id')->filter()->unique())->pluck('image_url', 'id');
        foreach ($products as $product) {
            if (empty($sources[$product->id]) && ! empty($product->catalog_parent_id)) {
                $sources[$product->id] = $parents[$product->catalog_parent_id] ?? null;
            }
        }
        $missing = $products->filter(fn ($product) => empty($sources[$product->id]))->pluck('id');
        if ($missing->isEmpty()) {
            return $sources;
        }
        $fallbacks = DB::table('products')->whereIn('catalog_parent_id', $missing)
            ->where('active', true)->whereNotNull('image_url')->where('image_url', '!=', '')
            ->orderBy('id')->get(['catalog_parent_id', 'image_url']);
        foreach ($fallbacks as $fallback) {
            if (empty($sources[$fallback->catalog_parent_id])) {
                $sources[$fallback->catalog_parent_id] = $fallback->image_url;
            }
        }

        return $sources;
    }

    /** Session-authorized product photos must not expire while the POS stays open. */
    public function presentForPos(?string $url, int $product): ?string
    {
        return $url && preg_match('~/admin/media/([a-f0-9-]{36})(?:\?|$)~i', $url)
            ? url('/cashier/products/'.$product.'/image')
            : $url;
    }

    /** Card-size derivative; the original and its signed download remain unchanged. */
    public function productThumbnail(object $media): array
    {
        $disk = Storage::disk('local');
        $source = $disk->path($media->path);
        $original = ['path' => $source, 'mime_type' => $media->mime_type];
        if (! function_exists('imagewebp') || ! function_exists('imagecreatefromstring')) {
            return $original;
        }
        $size = filesize($source);
        $dimensions = @getimagesize($source);
        if (! $dimensions || ($dimensions[0] <= 640 && $dimensions[1] <= 480 && $size <= 131072)) {
            return $original;
        }
        $version = hash('sha256', $media->path.'|'.$size.'|'.filemtime($source).'|640x480-webp76-v1');
        $cache = 'admin-media/thumbnails/'.$media->id.'/'.$version.'.webp';
        if ($disk->exists($cache) && $disk->size($cache) > 0) {
            return ['path' => $disk->path($cache), 'mime_type' => 'image/webp'];
        }
        $orientation = $media->mime_type === 'image/jpeg' && function_exists('exif_read_data')
            ? (int) ((@exif_read_data($source, 'IFD0')['Orientation']) ?? 1) : 1;
        // Avoid exhausting a worker while decoding a large original or rotating it.
        $required = $dimensions[0] * $dimensions[1] * ($orientation === 1 ? 6 : 10) + $size + 12 * 1024 * 1024;
        $limit = ini_parse_quantity(ini_get('memory_limit'));
        if ($dimensions[0] * $dimensions[1] > 40000000 || ($limit > 0 && memory_get_usage(true) + $required > $limit)) {
            return $original;
        }
        $temporary = null;
        try {
            $image = @imagecreatefromstring(file_get_contents($source));
            if (! $image) {
                return $original;
            }
            $rotation = match ($orientation) {
                3, 4 => 180, 5, 6 => -90, 7, 8 => 90, default => 0
            };
            if ($rotation) {
                $image = imagerotate($image, $rotation, 0);
            }
            if (in_array($orientation, [2, 4, 5, 7], true)) {
                imageflip($image, IMG_FLIP_HORIZONTAL);
            }
            $ratio = min(1, 640 / imagesx($image), 480 / imagesy($image));
            $thumbnail = imagecreatetruecolor(max(1, (int) round(imagesx($image) * $ratio)), max(1, (int) round(imagesy($image) * $ratio)));
            imagealphablending($thumbnail, false);
            imagesavealpha($thumbnail, true);
            imagecopyresampled($thumbnail, $image, 0, 0, 0, 0, imagesx($thumbnail), imagesy($thumbnail), imagesx($image), imagesy($image));
            $disk->makeDirectory(dirname($cache));
            $temporary = tempnam(dirname($disk->path($cache)), '.thumbnail-');
            if (! $temporary || ! imagewebp($thumbnail, $temporary, 76) || filesize($temporary) === 0 || filesize($temporary) >= $size) {
                return $original;
            }
            // Publish a complete derivative atomically when concurrent cards request it.
            if (! rename($temporary, $disk->path($cache))) {
                return $original;
            }

            return ['path' => $disk->path($cache), 'mime_type' => 'image/webp'];
        } catch (\Throwable) {
            return $original;
        } finally {
            if ($temporary && is_file($temporary)) {
                unlink($temporary);
            }
        }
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
                if (\Illuminate\Support\Facades\Schema::hasTable('website_commercial_media') && DB::table('website_commercial_media')->where('admin_media_id', $media->id)->exists()) {
                    return 0;
                }
                if (\Illuminate\Support\Facades\Schema::hasTable('website_media_assets') && DB::table('website_media_assets')->where('path', $row->path)->exists()) {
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
                Storage::disk('local')->deleteDirectory('admin-media/thumbnails/'.$media->id);
                DB::table('admin_media')->where('id', $media->id)->delete();

                return 1;
            });
        }

        return $count;
    }
}
