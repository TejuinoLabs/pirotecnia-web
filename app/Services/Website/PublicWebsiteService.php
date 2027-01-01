<?php

namespace App\Services\Website;

use App\Models\WebsiteContent;
use Illuminate\Support\Facades\Schema;
use Illuminate\Support\Facades\Storage;

/** Explicit public projection. Never serializes a model or queries operational event data. */
class PublicWebsiteService
{
    public const SECTIONS = [
        'services' => 'Servicios', 'collaborators' => 'Colaboradores', 'directions' => 'Cómo llegar', 'community' => 'Comunidad San Rafael', 'general' => 'Información general', 'hero' => 'Portada', 'gallery' => 'Galería',
        'events' => 'Eventos públicos', 'testimonials' => 'Testimonios', 'faqs' => 'Preguntas frecuentes',
        'contact' => 'Contacto', 'departments' => 'Departamentos', 'hours' => 'Horarios', 'locations' => 'Establecimientos', 'claims' => 'Permisos y reconocimientos', 'legal' => 'Documentos legales', 'social' => 'Redes sociales', 'seo' => 'Metadatos SEO',
    ];

    public const SINGLETONS = ['general', 'hero', 'contact', 'seo'];

    public const MIMES = ['image/jpeg', 'image/png', 'image/webp', 'image/avif', 'video/mp4', 'video/webm'];

    public static function fields(string $section): array
    {
        $fields = match ($section) {
            'general' => ['about_title' => 'Título de Nosotros', 'about_body' => 'Historia y presentación verificada', 'history' => 'Historia institucional', 'mission' => 'Misión', 'vision' => 'Visión', 'values' => 'Valores (uno por línea)', 'founded' => 'Año de fundación', 'coverage' => 'Cobertura', 'alt' => 'Descripción de fotografía institucional'],
            'departments' => ['phone' => 'Teléfono con código de país'],
            'hours' => ['week' => 'Horario semanal', 'closed' => 'Días cerrados', 'days' => 'Días (1 lunes a 7 domingo, separados por comas)', 'month' => 'Mes exclusivo (1 a 12; vacío para habitual)', 'start_date' => 'Inicio de vigencia opcional', 'end_date' => 'Fin de vigencia opcional', 'opens' => 'Apertura (HH:MM)', 'closes' => 'Cierre (HH:MM)', 'opens_second' => 'Segunda apertura opcional', 'closes_second' => 'Segundo cierre opcional'],
            'locations' => ['address' => 'Dirección', 'kind' => 'Tipo: matriz o temporal', 'parking' => 'Estacionamiento: si o no', 'start_date' => 'Inicio de temporada opcional', 'end_date' => 'Fin de temporada opcional'],
            'services' => ['alt' => 'Descripción del medio', 'proposal_kind' => 'Propuesta: personalizada o predeterminada'],
            'collaborators' => ['alt' => 'Descripción accesible', 'url' => 'Enlace oficial opcional'],
            'directions' => ['alt' => 'Descripción de fotografía de entrada o video de llegada', 'location_name' => 'Establecimiento'],
            'community' => [],
            'claims' => [],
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

        if (in_array($section, ['hero', 'gallery', 'events', 'services', 'testimonials', 'collaborators', 'directions'], true)) {
            $fields += ['video_url' => 'Video demostrativo (YouTube, Vimeo o proveedor autorizado)', 'alt' => 'Descripción accesible'];
        }

        return $fields + ['sort_order' => 'Orden de presentación', 'publish_at' => 'Publicar a partir de (hora de México)', 'publish_until' => 'Retirar al vencer (hora de México)'];
    }

    public function published(): array
    {
        return $this->project();
    }

    /** Only called after server authorization; never changes the public snapshot. */
    public function preview(WebsiteContent $content, ?int $versionId = null): array
    {
        return $this->project($content, $versionId);
    }

    private function project(?WebsiteContent $preview = null, ?int $versionId = null): array
    {
        $site = ['settings' => array_filter(['contact_phone' => config('public-website.phone')]), 'entries' => array_fill_keys(['gallery', 'events', 'testimonials', 'faqs', 'legal', 'social', 'departments', 'hours', 'locations', 'claims', 'services', 'collaborators', 'directions', 'community'], [])];
        if (! Schema::hasTable('website_contents')) {
            return $site;
        }
        if (WebsiteContent::where('section', 'contact')->whereNull('published_version_id')->whereHas('versions', fn ($query) => $query->where('action', 'unpublish'))->exists()) {
            unset($site['settings']['contact_phone']);
        }
        $records = WebsiteContent::query()->whereNotNull('published_version_id')->with('publishedVersion')->orderBy('id')->get();
        if ($preview) {
            $records = $records->reject(fn ($record) => $record->id === $preview->id)->push($preview);
        }
        $sorting = [];
        $weeklyVersions = [];
        foreach ($records as $working) {
            $isPreview = $preview && $working->id === $preview->id;
            $record = $isPreview ? $preview : $this->publishedRecord($working);
            if (! $record) {
                continue;
            }
            $payload = $record->payload ?? [];
            if ($isPreview) {
                $payload += array_fill_keys(array_keys(self::fields($record->section)), '');
            }
            $externalVideo = null;
            try {
                $externalVideo = ! empty($payload['video_url']) ? app(\App\Services\Website\Organizer\VideoUrl::class)->normalize($payload['video_url']) : null;
            } catch (\Illuminate\Validation\ValidationException) {
            }
            if ($record->section === 'hours' && ! empty($payload['week'])) {
                $weeklyVersions[$record->id] = $isPreview ? PHP_INT_MAX : ($working->published_version_id ?? 0);
            }
            $sorting[$record->id] = (int) ($payload['sort_order'] ?? 0);
            $media = $isPreview
                ? ($this->mediaAvailable($record) ? route('settings.website.media', array_filter(['content' => $record->id, 'version' => $versionId])) : null)
                : $this->mediaUrl($record);
            $srcset = $isPreview ? null : $this->mediaSrcset($record);
            if (in_array($record->section, self::SINGLETONS, true)) {
                $allowed = match ($record->section) {
                    'general' => ['about_title', 'about_body', 'history', 'mission', 'vision', 'values', 'founded', 'coverage'],
                    'hero' => ['hero_title', 'hero_subtitle'],
                    'contact' => ['contact_phone', 'contact_email', 'contact_address', 'contact_hours'],
                    'seo' => ['seo_title', 'seo_description'],
                };
                $site['settings'] = array_merge($site['settings'], array_intersect_key($payload, array_flip($allowed)));
                if ($record->section === 'general' && $media && str_starts_with($record->media_mime, 'image/')) {
                    $site['settings'] += ['about_media_url' => $media, 'about_media_srcset' => $srcset, 'about_alt' => $payload['alt'] ?? '', 'about_media_width' => $record->media_width, 'about_media_height' => $record->media_height];
                }
                if ($record->section === 'hero' && $externalVideo) {
                    $site['settings']['hero_external_video'] = $externalVideo;
                }
                if ($record->section === 'hero' && $media) {
                    $site['settings'] += ['hero_media_url' => $media, 'hero_media_type' => str_starts_with($record->media_mime, 'video/') ? 'video' : 'image', 'hero_alt' => $payload['alt'] ?? '', 'hero_media_srcset' => $srcset, 'hero_media_width' => $record->media_width, 'hero_media_height' => $record->media_height];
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
                'external_video' => $externalVideo, 'media_url' => $media, 'media_srcset' => $media ? $srcset : null, 'media_width' => $record->media_width, 'media_height' => $record->media_height, 'media_type' => $media ? (str_starts_with($record->media_mime, 'video/') ? 'video' : 'image') : null,
                ...array_intersect_key($payload, array_flip(['alt', 'category', 'url', 'date', 'author', 'slug', 'phone', 'days', 'month', 'start_date', 'end_date', 'opens', 'closes', 'opens_second', 'closes_second', 'address', 'kind', 'parking', 'closed', 'week', 'proposal_kind', 'location_name'])),
            ];
        }

        foreach ($site['entries'] as &$entries) {
            usort($entries, fn ($a, $b) => ($sorting[$a['id']] <=> $sorting[$b['id']]) ?: ($a['id'] <=> $b['id']));
        }
        unset($entries);
        $expanded = [];
        foreach ($site['entries']['hours'] as $row) {
            if (empty($row['week'])) {
                $expanded[] = $row;

                continue;
            }
            $week = json_decode($row['week'], true);
            if (! is_array($week)) {
                continue;
            }
            foreach ($week as $day => $hours) {
                $expanded[] = array_replace($row, ['days' => (string) $day, 'closed' => ! empty($hours['closed']) ? '1' : '0', 'opens' => $hours['opens'] ?? '', 'closes' => $hours['closes'] ?? '', 'opens_second' => $hours['opens_second'] ?? '', 'closes_second' => $hours['closes_second'] ?? '']);
            }
        }
        $site['entries']['hours'] = $expanded;
        $today = now(config('public-website.timezone'));
        $valid = fn ($row) => (empty($row['start_date']) || $row['start_date'] <= $today->toDateString())
            && (empty($row['end_date']) || $row['end_date'] >= $today->toDateString());
        $site['entries']['locations'] = array_values(array_filter($site['entries']['locations'], $valid));
        $hours = array_values(array_filter($site['entries']['hours'], fn ($row) => ! empty($row['days']) && $valid($row) && (empty($row['month']) || (int) $row['month'] === $today->month)));
        // Explicit special dates override a seasonal month; a seasonal month overrides regular hours per weekday.
        $priority = fn ($row) => ! empty($row['start_date']) || ! empty($row['end_date']) ? 2 : (! empty($row['month']) ? 1 : 0);
        $days = [];
        $weeklyByDay = [];
        foreach ($hours as $row) {
            foreach (explode(',', $row['days']) as $day) {
                if (isset($weeklyVersions[$row['id']])) {
                    $p = $priority($row);
                    $current = $weeklyByDay[$day][$p] ?? null;
                    if (! $current || $weeklyVersions[$row['id']] > $weeklyVersions[$current]) {
                        $weeklyByDay[$day][$p] = $row['id'];
                    }
                }
                $days[$day] = max($days[$day] ?? 0, $priority($row));
            }
        }
        $site['entries']['hours'] = [];
        foreach ($hours as $row) {
            $applicable = array_filter(explode(',', $row['days']), fn ($day) => $days[$day] === $priority($row) && (! isset($weeklyByDay[$day][$priority($row)]) || $weeklyByDay[$day][$priority($row)] === $row['id']));
            if ($applicable) {
                $row['days'] = implode(',', $applicable);
                unset($row['week']);
                $site['entries']['hours'][] = $row;
            }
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
        if (! empty($record->payload['publish_until']) && now(config('public-website.timezone'))->gte(\Illuminate\Support\Carbon::parse($record->payload['publish_until'], config('public-website.timezone')))) {
            return null;
        }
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
        return $record->media_path && preg_match('/^(?:website-media|admin-media)\/[a-f0-9-]{36}\.(webp|mp4|webm|jpg|jpeg|png|avif)$/', $record->media_path) && in_array($record->media_mime, self::MIMES, true) && Storage::disk('local')->exists($record->media_path);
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
