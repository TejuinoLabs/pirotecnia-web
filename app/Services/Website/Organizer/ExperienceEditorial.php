<?php

namespace App\Services\Website\Organizer;

use App\Models\EventType;
use App\Models\User;
use App\Models\WebsiteMediaAsset;
use App\Services\Authorization\AuthorizationService;
use App\Services\Inventory\AuditService;
use App\Services\Website\WebsiteSettings;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;

/** Editorial configuration over the existing settings, event types and media library. */
final class ExperienceEditorial
{
    private ?array $configuration = null;

    private ?\Illuminate\Support\Collection $categoryRows = null;

    private ?\Illuminate\Support\Collection $assets = null;

    public function read(): array
    {
        return $this->configuration ??= array_replace([
            'hero_title' => 'Momentos que iluminan tu historia',
            'hero_description' => 'Descubre experiencias diseñadas para convertir tus celebraciones en recuerdos inolvidables.',
            'explore_label' => 'Explorar experiencias', 'organize_label' => 'Organiza tu evento',
            'hero_asset_id' => null, 'hero_video_url' => null, 'fallback_asset_id' => null,
            'categories' => [], 'pdf_path' => null, 'pdf_published' => false,
        ], app(WebsiteSettings::class)->read()['configuration']['experiences'] ?? []);
    }

    public function categories(bool $activeOnly = true)
    {
        if ($this->categoryRows !== null) {
            return $this->categoryRows->filter(fn ($c) => ! $activeOnly || $c['active'])->values();
        }
        $settings = $this->read()['categories'];
        $organizer = app(OrganizerConfiguration::class)->read()['event_type_options'];

        $this->categoryRows = EventType::orderBy('name')->get()->map(function ($type) use ($settings, $organizer) {
            $c = $settings[$type->id] ?? [];

            return ['id' => $type->id, 'name' => $c['name'] ?? $type->name, 'slug' => $c['slug'] ?? Str::slug($type->name).'-'.$type->id,
                'active' => (bool) ($c['active'] ?? $organizer[$type->id]['enabled'] ?? true),
                'icon' => $c['icon'] ?? 'sparkles', 'sort_order' => (int) ($c['sort_order'] ?? $organizer[$type->id]['sort_order'] ?? 0), 'fallback_asset_id' => $c['fallback_asset_id'] ?? null];
        })->sortBy('sort_order')->values();

        return $this->categoryRows->filter(fn ($c) => ! $activeOnly || $c['active'])->values();
    }

    public function asset(?string $id, int $width = 640): ?array
    {
        if (! $id) {
            return null;
        }
        if ($this->assets === null) {
            $c = $this->read();
            $ids = array_filter(array_merge([$c['hero_asset_id'], $c['fallback_asset_id']], array_column($c['categories'], 'fallback_asset_id')));
            $this->assets = WebsiteMediaAsset::whereIn('id', $ids)->whereNull('archived_at')->whereNotNull('rights_confirmed_at')->get()->keyBy('id');
        }
        $asset = $this->assets->get($id);
        if (! $asset || ! str_starts_with($asset->mime ?? '', 'image/') || ! $asset->path || ! Storage::disk('local')->exists($asset->path)) {
            return null;
        }

        return ['image' => route('organizer.experiences.media', ['asset' => $asset->id, 'width' => $width]), 'srcset' => $asset->width > 640 ? route('organizer.experiences.media', ['asset' => $asset->id, 'width' => 640]).' 640w, '.route('organizer.experiences.media', ['asset' => $asset->id, 'width' => 1280]).' 1280w' : null, 'alt' => $asset->alt, 'id' => $asset->id, 'illustrative' => true];
    }

    public function fallback(array $typeIds): ?array
    {
        foreach ($this->categories()->whereIn('id', $typeIds) as $category) {
            if ($image = $this->asset($category['fallback_asset_id'])) {
                return $image;
            }
        }

        return $this->asset($this->read()['fallback_asset_id']);
    }

    public function pdfAvailable(): bool
    {
        $c = $this->read();

        return $c['pdf_published'] && $c['pdf_path'] && Storage::disk('local')->exists($c['pdf_path']);
    }

    public function save(User $actor, array $input, ?UploadedFile $pdf = null): void
    {
        $auth = app(AuthorizationService::class);
        $auth->authorize($actor, 'website.organizer.configure');
        $v = validator($input + ['pdf' => $pdf], [
            'revision' => 'required|integer|min:0', 'hero_title' => 'required|string|max:160', 'hero_description' => 'required|string|max:600',
            'explore_label' => 'required|string|max:60', 'organize_label' => 'required|string|max:60',
            'hero_asset_id' => 'nullable|uuid', 'fallback_asset_id' => 'nullable|uuid', 'hero_video_url' => 'nullable|string|max:2048',
            'pdf_published' => 'required|boolean', 'pdf' => 'nullable|file|mimes:pdf|max:10240',
            'categories' => 'present|array|max:100', 'categories.*' => 'array:name,slug,icon,active,sort_order,fallback_asset_id',
            'categories.*.name' => 'required|string|max:180', 'categories.*.slug' => 'required|alpha_dash|max:180|distinct',
            'categories.*.icon' => 'required|in:sparkles,heart,cake,building,star,gift,church,graduation,music',
            'categories.*.active' => 'required|boolean', 'categories.*.sort_order' => 'required|integer|between:0,100000', 'categories.*.fallback_asset_id' => 'nullable|uuid',
        ])->validate();
        $this->configuration = null;
        $before = $this->read();
        foreach (array_keys($v['categories']) as $id) {
            abort_unless(EventType::whereKey($id)->exists(), 422, 'La categoría no existe.');
        }
        $ids = array_filter(array_merge([$v['hero_asset_id'] ?? null, $v['fallback_asset_id'] ?? null], array_column($v['categories'], 'fallback_asset_id')));
        foreach (array_unique($ids) as $id) {
            $a = WebsiteMediaAsset::whereKey($id)->whereNull('archived_at')->whereNotNull('rights_confirmed_at')->first();
            if (! $a || ! str_starts_with($a->mime ?? '', 'image/') || ! $a->path || ! Storage::disk('local')->exists($a->path)) {
                throw ValidationException::withMessages(['hero_asset_id' => 'Selecciona imágenes disponibles y con derechos confirmados en la biblioteca.']);
            }
        }
        $video = app(VideoUrl::class)->normalize($v['hero_video_url'] ?? null);
        $v['hero_video_url'] = $video['url'] ?? null;
        $changedPublic = collect($v)->except(['revision', 'pdf'])->all() !== collect($before)->except('pdf_path')->all();
        if ($changedPublic || $pdf) {
            $auth->authorize($actor, 'website.publish');
        }
        $path = null;
        try {
            DB::transaction(function () use ($actor, $v, $before, $pdf, &$path) {
                $row = DB::table('website_platform_settings')->where('id', 1)->lockForUpdate()->first();
                abort_unless((int) ($row->revision ?? 0) === (int) $v['revision'], 409, 'La configuración cambió. Recarga antes de guardar.');
                if ($pdf) {
                    abort_unless(str_starts_with(file_get_contents($pdf->getRealPath(), false, null, 0, 8), '%PDF-'), 422, 'El archivo no es un PDF válido.');
                    $path = 'experience-catalogs/'.Str::uuid().'.pdf';
                    abort_unless(Storage::disk('local')->put($path, file_get_contents($pdf->getRealPath())), 422, 'No se pudo guardar el PDF.');
                }
                $next = collect($v)->except(['revision', 'pdf'])->all();
                $next['pdf_path'] = $path ?? $before['pdf_path'];
                if ($next['pdf_published'] && ! $next['pdf_path']) {
                    throw ValidationException::withMessages(['pdf' => 'Carga un catálogo antes de habilitar su descarga.']);
                }
                $all = app(WebsiteSettings::class)->read()['configuration'];
                $all['experiences'] = $next;
                DB::table('website_platform_settings')->updateOrInsert(['id' => 1], ['configuration' => json_encode($all, JSON_THROW_ON_ERROR), 'revision' => (int) $v['revision'] + 1, 'updated_by' => $actor->id, 'created_at' => $row->created_at ?? now(), 'updated_at' => now()]);
                app(AuditService::class)->record($actor->id, 'website.experiences.configuration', 'website_platform_settings', 1, ['revision' => (int) $v['revision'] + 1, 'pdf_replaced' => (bool) $pdf]);
            });
        } catch (\Throwable $e) {
            if ($path) {
                Storage::disk('local')->delete($path);
            }
            throw $e;
        } finally {
            $this->configuration = null;
            $this->assets = null;
            $this->categoryRows = null;
        }
    }
}
