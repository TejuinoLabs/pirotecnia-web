<?php

namespace App\Services\Shows;

use App\Models\ProductVisualEffect;
use App\Models\ShowDesign;
use App\Models\User;
use App\Services\Authorization\AuthorizationService;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

final class VisualEffects
{
    public const CATEGORIES = ['bombas', 'candiles', 'cakes', 'genericos', 'procedurales', 'composiciones', 'estaticos', 'chiflador', 'silbido', 'estallido', 'cracker', 'crepitacion', 'destello-sonoro', 'ambiente', 'combinado'];

    public function metadata(array $input): array
    {
        return Validator::make($input, ['name' => 'required|string|max:160', 'category' => 'required|in:'.implode(',', self::CATEGORIES), 'product_id' => 'nullable|integer|exists:products,id', 'anchor_x' => 'required|numeric|between:0,1', 'anchor_y' => 'required|numeric|between:0,1', 'default_scale' => 'required|numeric|between:0.01,10', 'active' => 'sometimes|boolean'])->validate();
    }

    public function upload(User $actor, UploadedFile $file, array $input): array
    {
        Gate::forUser($actor)->authorize('manageEffects', ShowDesign::class);
        $meta = $this->metadata($input);
        $v = Validator::make($input + ['animation' => $file], ['request_id' => 'required|uuid', 'animation' => 'required|file|mimes:gif|max:5120'])->validate();
        if ($meta['product_id'] ?? null) {
            app(AuthorizationService::class)->authorize($actor, 'products.view');
        }
        $bytes = file_get_contents($file->getRealPath());
        $hash = hash('sha256', json_encode($meta, JSON_THROW_ON_ERROR).hash('sha256', $bytes));
        if ($known = ProductVisualEffect::where('created_by', $actor->id)->where('request_id', $v['request_id'])->first()) {
            abort_unless(hash_equals($known->request_hash, $hash), 409, 'La solicitud corresponde a otro archivo o metadatos.');

            return $this->project($known);
        }
        $uuid = (string) Str::uuid();
        $directory = 'show-design-effects/'.$uuid;
        try {
            $decoded = app(GifFrames::class)->decode($bytes, $directory);
            $effect = DB::transaction(function () use ($actor, $v, $meta, $hash, $uuid, $directory, $decoded, $bytes) {
                DB::table('users')->where('id', $actor->id)->lockForUpdate()->first();
                $old = ProductVisualEffect::where('created_by', $actor->id)->where('request_id', $v['request_id'])->first();
                if ($old) {
                    abort_unless(hash_equals($old->request_hash, $hash), 409, 'La solicitud ya corresponde a otro recurso.');

                    return $old;
                }

                return ProductVisualEffect::create($meta + $decoded + ['uuid' => $uuid, 'directory' => $directory, 'created_by' => $actor->id, 'request_id' => $v['request_id'], 'request_hash' => $hash, 'sha256' => hash('sha256', $bytes)]);
            }, 3);

            return $this->project($effect);
        } finally {
            if (! ProductVisualEffect::where('directory', $directory)->exists()) {
                Storage::disk('local')->deleteDirectory($directory);
            }
        }
    }

    public function starters(): array
    {
        $catalog = json_decode(file_get_contents(resource_path('show-effects/catalog.json')), true, flags: JSON_THROW_ON_ERROR);
        $result = [];
        foreach ($catalog as $key => $entry) {
            $sha = hash_file('sha256', resource_path('show-effects/'.$entry['file']));
            $known = ProductVisualEffect::where('sha256', $sha)->where('name', $entry['name'])->where('category', $entry['category'])->first();
            $result[] = ['key' => $key, 'name' => $entry['name'], 'category' => $entry['category'], 'installed_id' => $known?->id];
        }

        return $result;
    }

    public function starter(User $actor, string $key, string $request): array
    {
        Gate::forUser($actor)->authorize('manageEffects', ShowDesign::class);
        Validator::make(['request_id' => $request], ['request_id' => 'required|uuid'])->validate();
        $catalog = json_decode(file_get_contents(resource_path('show-effects/catalog.json')), true, flags: JSON_THROW_ON_ERROR);
        abort_unless(isset($catalog[$key]), 404);
        $entry = $catalog[$key];
        $path = resource_path('show-effects/'.$entry['file']);
        if ($existing = ProductVisualEffect::where('sha256', hash_file('sha256', $path))->where('name', $entry['name'])->where('category', $entry['category'])->first()) {
            return $this->project($existing);
        }

        return $this->upload($actor, new UploadedFile($path, $entry['file'], 'image/gif', null, true), ['request_id' => $request, 'name' => $entry['name'], 'category' => $entry['category'], 'anchor_x' => .5, 'anchor_y' => 1, 'default_scale' => 1]);
    }

    public function project(ProductVisualEffect $effect, bool $frames = true): array
    {
        $modern = array_key_exists('kind', $effect->getAttributes());
        if ($modern) {
            $effect->loadMissing(['mediaFiles', 'components']);
        }
        $pcm = $modern ? $effect->mediaFiles->firstWhere('role', 'pcm') : null;
        $kind = $effect->kind ?? 'gif';
        $base = ['created_by' => (int) $effect->created_by, 'created_at' => $effect->created_at?->toIso8601String(), 'id' => $effect->id, 'name' => $effect->name, 'description' => $effect->description, 'kind' => $kind, 'version' => (int) ($effect->version ?? 1), 'family_uuid' => $effect->family_uuid ?: $effect->uuid, 'parent_id' => $effect->parent_id, 'superseded_by' => $effect->superseded_by,
            'product_id' => $effect->product_id, 'category' => $effect->category,
            'width' => (int) $effect->width, 'height' => (int) $effect->height, 'duration_ms' => (int) $effect->duration_ms, 'frame_count' => (int) $effect->frame_count,
            'anchor_x' => $effect->anchor_x, 'anchor_y' => $effect->anchor_y, 'default_scale' => $effect->default_scale, 'active' => $effect->active,
            'thumbnail_url' => route('shows.effect.file', ['effect' => $effect->id, 'file' => 'thumbnail']),
            'animation_url' => $kind === 'gif' ? route('shows.effect.file', ['effect' => $effect->id, 'file' => 'source']) : null];
        if (! $frames) {
            return $base;
        }
        $layers = $modern ? $effect->components->map(fn ($l) => ['id' => $l->id, 'resource_id' => (int) $l->resource_id, 'start_ms' => (int) $l->start_ms, 'duration_ms' => (int) $l->duration_ms, 'gain' => $l->gain, 'muted' => $l->muted, 'active' => $l->active, 'loop' => $l->loop] + $l->transform)->all() : [];

        return $base + ['render_cost' => app(\App\Services\Shows\Effects\EffectDefinition::class)->renderCost($effect), 'definition' => $effect->definition, 'layers' => $layers, 'frames' => $effect->frames,
            'atlases' => $kind === 'gif' && $effect->atlas_count > 0 ? array_map(fn ($n) => route('shows.effect.file', ['effect' => $effect->id, 'file' => 'atlas-'.$n]), range(0, $effect->atlas_count - 1)) : [],
            'image_url' => $kind === 'static' ? route('shows.effect.file', ['effect' => $effect->id, 'file' => 'image']) : null,
            'original_url' => $modern && $effect->mediaFiles->firstWhere('role', 'original') ? route('shows.effect.file', ['effect' => $effect->id, 'file' => 'original']) : null,
            'audio_url' => $pcm ? route('shows.effect.file', ['effect' => $effect->id, 'file' => 'pcm']) : null,
            'source_duration_ms' => $pcm?->metadata['duration_ms'] ?? ($effect->definition['synthesis']['duration_ms'] ?? $effect->duration_ms),
            'waveform' => $pcm?->metadata['waveform'] ?? []];
    }
}
