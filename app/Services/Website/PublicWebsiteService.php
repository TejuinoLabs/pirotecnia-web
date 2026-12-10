<?php

namespace App\Services\Website;

use App\Models\WebsiteContent;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/** Explicit public projection. Never serializes a model or queries operational event data. */
class PublicWebsiteService
{
    public const SECTIONS = [
        'general' => 'Información general', 'hero' => 'Portada', 'gallery' => 'Galería',
        'events' => 'Eventos públicos', 'testimonials' => 'Testimonios', 'faqs' => 'Preguntas frecuentes',
        'contact' => 'Contacto y horarios', 'legal' => 'Documentos legales', 'social' => 'Redes sociales', 'seo' => 'Metadatos SEO',
    ];

    public const SINGLETONS = ['general', 'hero', 'contact', 'seo'];

    public const MIMES = ['image/jpeg', 'image/png', 'image/webp', 'image/avif', 'video/mp4', 'video/webm'];

    public static function fields(string $section): array
    {
        return match ($section) {
            'general' => ['about_title' => 'Título de Nosotros', 'about_body' => 'Historia y presentación verificada'],
            'hero' => ['hero_title' => 'Mensaje principal', 'hero_subtitle' => 'Texto de apoyo', 'alt' => 'Descripción accesible del medio'],
            'gallery' => ['alt' => 'Texto alternativo', 'category' => 'Categoría'],
            'events' => ['date' => 'Fecha pública del evento', 'alt' => 'Texto alternativo', 'category' => 'Categoría'],
            'testimonials' => ['author' => 'Nombre autorizado para publicación'],
            'contact' => ['contact_phone' => 'Teléfono con código de país', 'contact_email' => 'Correo institucional', 'contact_address' => 'Dirección pública autorizada', 'contact_hours' => 'Horarios confirmados'],
            'legal' => ['slug' => 'Identificador del documento', 'url' => 'Enlace oficial opcional'],
            'social' => ['url' => 'URL oficial HTTPS'],
            'seo' => ['seo_title' => 'Título para buscadores', 'seo_description' => 'Descripción', 'alt' => 'Descripción de imagen para compartir'],
            default => [],
        };
    }

    public function published(): array
    {
        $site = ['settings' => array_filter(['contact_phone' => config('public-website.phone')]), 'entries' => array_fill_keys(['gallery', 'events', 'testimonials', 'faqs', 'legal', 'social'], [])];
        if (! Schema::hasTable('website_contents')) {
            return $site;
        }
        if (WebsiteContent::where('section', 'contact')->whereNull('published_version_id')->whereHas('versions', fn ($query) => $query->where('action', 'unpublish'))->exists()) {
            unset($site['settings']['contact_phone']);
        }
        $records = WebsiteContent::query()->whereNotNull('published_version_id')->with('publishedVersion')->orderBy('id')->get();
        foreach ($records as $working) {
            $record = $this->publishedRecord($working);
            if (! $record) {
                continue;
            }
            $payload = $record->payload ?? [];
            $media = $this->mediaUrl($record);
            if (in_array($record->section, self::SINGLETONS, true)) {
                $allowed = match ($record->section) {
                    'general' => ['about_title', 'about_body'],
                    'hero' => ['hero_title', 'hero_subtitle'],
                    'contact' => ['contact_phone', 'contact_email', 'contact_address', 'contact_hours'],
                    'seo' => ['seo_title', 'seo_description'],
                };
                $site['settings'] = array_merge($site['settings'], array_intersect_key($payload, array_flip($allowed)));
                if ($record->section === 'hero' && $media) {
                    $site['settings'] += ['hero_media_url' => $media, 'hero_media_type' => str_starts_with($record->media_mime, 'video/') ? 'video' : 'image', 'hero_alt' => $payload['alt'] ?? '', 'hero_media_srcset' => $this->mediaSrcset($record), 'hero_media_width' => $record->media_width, 'hero_media_height' => $record->media_height];
                }
                if ($record->section === 'seo' && $media && str_starts_with($record->media_mime, 'image/')) {
                    $site['settings']['seo_image_url'] = $media;
                    $site['settings']['seo_image_width'] = $record->media_width;
                    $site['settings']['seo_image_height'] = $record->media_height;
                    $site['settings']['seo_image_alt'] = $payload['alt'] ?? '';
                }

                continue;
            }
            if (! array_key_exists($record->section, $site['entries'])) {
                continue;
            }
            $site['entries'][$record->section][] = [
                'id' => $record->id, 'title' => $record->title, 'body' => $record->body,
                'media_url' => $media, 'media_srcset' => $media ? $this->mediaSrcset($record) : null, 'media_width' => $record->media_width, 'media_height' => $record->media_height, 'media_type' => $media ? (str_starts_with($record->media_mime, 'video/') ? 'video' : 'image') : null,
                ...array_intersect_key($payload, array_flip(['alt', 'category', 'url', 'date', 'author', 'slug'])),
            ];
        }

        return $site;
    }

    public function publishedRecord(WebsiteContent $content): ?WebsiteContent
    {
        $version = $content->publishedVersion;
        if (! $version || $version->content_id !== $content->id || ! in_array($version->action, ['publish', 'legacy_import'], true)) {
            return null;
        }
        $record = new WebsiteContent;
        $record->setRawAttributes($version->snapshot);
        $record->exists = true;
        $record->published_version_id = $version->id;
        if (! $record->publication_confirmed || ! $record->published_at || $record->published_at->gt(now())) {
            return null;
        }
        if ($version->action === 'legacy_import') {
            if (! trim((string) $record->publication_evidence)) {
                return null;
            }
        } elseif (! app(WebsiteContentService::class)->isApproved($record)) {
            return null;
        }

        return $record;
    }

    public function mediaAvailable(WebsiteContent $record): bool
    {
        return $record->media_path && preg_match('/^website-media\/[a-f0-9-]{36}\.(webp|mp4|webm)$/', $record->media_path) && in_array($record->media_mime, self::MIMES, true) && Storage::disk('local')->exists($record->media_path);
    }

    public function mediaUrl(WebsiteContent $record): ?string
    {
        if (! $record->id || ! $this->mediaAvailable($record)) {
            return null;
        }

        return route('website.media', array_filter(['content' => $record->id, 'v' => $record->published_version_id]));
    }

    public function mediaSrcset(WebsiteContent $record): ?string
    {
        if ($record->media_mime !== 'image/webp' || ! $record->media_width || ! $this->mediaUrl($record)) {
            return null;
        }
        $sources = [];
        foreach ([640, 1280] as $width) {
            if ($record->media_width > $width && Storage::disk('local')->exists(str_replace('.webp', '-'.$width.'.webp', $record->media_path))) {
                $sources[] = route('website.media', array_filter(['content' => $record->id, 'w' => $width, 'v' => $record->published_version_id])).' '.$width.'w';
            }
        }
        $sources[] = $this->mediaUrl($record).' '.$record->media_width.'w';

        return implode(', ', $sources);
    }
}
