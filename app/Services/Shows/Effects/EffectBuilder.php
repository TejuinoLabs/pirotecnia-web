<?php

namespace App\Services\Shows\Effects;

use App\Models\EffectComponent;
use App\Models\EffectMediaFile;
use App\Models\ProductVisualEffect;
use App\Models\ShowDesign;
use App\Models\User;
use App\Services\Authorization\AuthorizationService;
use App\Services\Inventory\AuditService;
use App\Services\Shows\GifFrames;
use App\Services\Shows\VisualEffects;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

final class EffectBuilder
{
    public function save(User $actor, array $input, ?UploadedFile $media = null, ?ProductVisualEffect $base = null, bool $duplicate = false): array
    {
        Gate::forUser($actor)->authorize('manageEffects', ShowDesign::class);
        $v = Validator::make($input, ['request_id' => 'required|uuid', 'kind' => 'required|in:'.implode(',', EffectDefinition::KINDS), 'description' => 'nullable|string|max:3000', 'config' => 'sometimes|array', 'edits' => 'sometimes|array', 'layers' => 'sometimes|array', 'thumbnail' => 'nullable|string|max:400000', 'base_version' => 'sometimes|integer|min:1'])->validate();
        $meta = app(VisualEffects::class)->metadata($input);
        if ($meta['product_id'] ?? null) {
            app(AuthorizationService::class)->authorize($actor, 'products.view');
        }
        $hash = hash('sha256', json_encode([$v, $meta, $base?->id, $duplicate, $media ? hash_file('sha256', $media->getRealPath()) : null], JSON_THROW_ON_ERROR));
        if ($known = ProductVisualEffect::where('created_by', $actor->id)->where('request_id', $v['request_id'])->first()) {
            abort_unless(hash_equals($known->request_hash, $hash), 409, 'La solicitud corresponde a otro recurso.');

            return app(VisualEffects::class)->project($known);
        }
        if ($base && ! $duplicate) {
            abort_unless($base->kind === $v['kind'] && isset($v['base_version']) && (int) $base->version === (int) $v['base_version'] && ! $base->superseded_by, 409, 'El recurso cambió. Abre su versión más reciente antes de editar.');
        }
        $uuid = (string) Str::uuid();
        $directory = 'show-design-effects/'.$uuid;
        $committed = false;
        try {
            [$prepared, $files, $layers] = $this->prepare($v, $media, $directory, $base);
            if ($v['kind'] === 'procedural') {
                $meta['anchor_x'] = $prepared['anchor_x'];
                $meta['anchor_y'] = $prepared['anchor_y'];
            }
            if ($base && in_array($base->id, array_column($layers, 'resource_id'), true)) {
                abort(422, 'Una nueva versión no puede contenerse a sí misma.');
            }
            $effect = DB::transaction(function () use ($actor, $v, $meta, $hash, $base, $duplicate, $uuid, $prepared, $files, $layers) {
                DB::table('users')->where('id', $actor->id)->lockForUpdate()->first();
                if ($old = ProductVisualEffect::where('created_by', $actor->id)->where('request_id', $v['request_id'])->first()) {
                    abort_unless(hash_equals($old->request_hash, $hash), 409, 'La solicitud corresponde a otro recurso.');

                    return $old;
                }
                $parent = $base ? ProductVisualEffect::whereKey($base->id)->lockForUpdate()->firstOrFail() : null;
                if ($parent && ! $duplicate) {
                    abort_if($parent->superseded_by || (int) $parent->version !== (int) $v['base_version'], 409, 'Otra sesión creó una nueva versión. Conservamos tu captura.');
                }
                if ($layers) {
                    $ids = array_unique(array_column($layers, 'resource_id'));
                    sort($ids);
                    abort_unless(ProductVisualEffect::whereIn('id', $ids)->where('active', true)->lockForUpdate()->get()->count() === count($ids), 422, 'Uno de los recursos de la composición ya no está activo.');
                }
                $isVersion = $parent && ! $duplicate;
                $effect = ProductVisualEffect::create(array_replace($prepared, $meta, [
                    'uuid' => $uuid, 'kind' => $v['kind'], 'description' => $v['description'] ?? null,
                    'created_by' => $actor->id, 'request_id' => $v['request_id'], 'request_hash' => $hash,
                    'family_uuid' => $isVersion ? ($parent->family_uuid ?: $parent->uuid) : $uuid,
                    'version' => $isVersion ? $parent->version + 1 : 1, 'parent_id' => $isVersion ? $parent->id : null,
                ]));
                foreach ($files as $file) {
                    EffectMediaFile::create($file + ['effect_id' => $effect->id]);
                }
                foreach ($layers as $position => $layer) {
                    EffectComponent::create(['id' => (string) Str::uuid(), 'effect_id' => $effect->id, 'resource_id' => $layer['resource_id'], 'position' => $position, 'start_ms' => $layer['start_ms'], 'duration_ms' => $layer['duration_ms'], 'gain' => $layer['gain'], 'muted' => $layer['muted'], 'active' => $layer['active'], 'loop' => $layer['loop'], 'transform' => array_intersect_key($layer, array_flip(['x', 'y', 'rotation', 'scale', 'opacity']))]);
                }
                if ($isVersion) {
                    $parent->update(['superseded_by' => $effect->id]);
                }
                app(AuditService::class)->record($actor->id, 'show_effect_created', 'product_visual_effect', $effect->id, ['kind' => $effect->kind, 'version' => $effect->version]);

                return $effect;
            }, 3);
            $committed = $effect->uuid === $uuid;
            // A concurrent idempotent retry may have won using a different temporary directory.
            if (! $committed) {
                Storage::disk('local')->deleteDirectory($directory);
            }

            return app(VisualEffects::class)->project($effect);
        } finally {
            if (! $committed) {
                Storage::disk('local')->deleteDirectory($directory);
            }
        }
    }

    public function duplicate(User $actor, ProductVisualEffect $source, array $input): array
    {
        $copy = $this->capture($source);
        $copy['name'] = $input['name'] ?? mb_substr($source->name.' · copia', 0, 160);
        $copy['request_id'] = $input['request_id'] ?? null;

        return $this->save($actor, $copy, null, $source, true);
    }

    public function capture(ProductVisualEffect $effect): array
    {
        $definition = $effect->definition ?? [];

        return ['kind' => $effect->kind ?? 'gif', 'name' => $effect->name, 'description' => $effect->description, 'category' => $effect->category, 'product_id' => $effect->product_id, 'active' => $effect->active, 'anchor_x' => $effect->anchor_x, 'anchor_y' => $effect->anchor_y, 'default_scale' => $effect->default_scale, 'base_version' => $effect->version ?? 1,
            'config' => $effect->kind === 'synth' ? $definition['synthesis'] : $definition,
            'edits' => $definition['edits'] ?? [],
            'layers' => $effect->components->map(fn ($l) => ['id' => $l->id, 'resource_id' => $l->resource_id, 'start_ms' => $l->start_ms, 'duration_ms' => $l->duration_ms, 'gain' => $l->gain, 'muted' => $l->muted, 'active' => $l->active, 'loop' => $l->loop] + $l->transform)->all()];
    }

    private function prepare(array $v, ?UploadedFile $upload, string $directory, ?ProductVisualEffect $base): array
    {
        $definitions = app(EffectDefinition::class);
        $media = app(EffectMedia::class);
        $fields = ['directory' => $directory, 'width' => 512, 'height' => 512, 'duration_ms' => 2000, 'frames' => [], 'frame_count' => 0, 'atlas_count' => 0, 'definition' => null, 'sha256' => hash('sha256', json_encode($v, JSON_THROW_ON_ERROR))];
        $files = [];
        $layers = [];
        $copied = $base?->mediaFiles->map(fn ($f) => array_intersect_key($f->toArray(), array_flip(['path', 'role', 'mime', 'bytes', 'sha256', 'metadata'])))->all() ?? [];
        switch ($v['kind']) {
            case 'procedural': $fields = array_replace($fields, $definitions->visual($v));
                break;
            case 'synth': $fields = array_replace($fields, $definitions->sound($v));
                break;
            case 'composition':
                $result = $definitions->composition($v);
                $layers = $result['layers'];
                unset($result['layers']);
                $fields = array_replace($fields, $result);
                break;
            case 'audio':
                if ($upload) {
                    $result = $media->audio($upload, $directory);
                    $files = $result['files'];
                    $rawDuration = $result['duration_ms'];
                } else {
                    abort_unless($base && $base->kind === 'audio', 422, 'Selecciona un audio para importar.');
                    $files = $copied;
                    $rawDuration = (int) ($base->mediaFiles->firstWhere('role', 'pcm')?->metadata['duration_ms'] ?? 0);
                }
                $edits = $definitions->edits($v['edits'] ?? [], $rawDuration);
                $fields = array_replace($fields, ['height' => 256, 'duration_ms' => $definitions->audioDuration($edits), 'definition' => ['edits' => $edits]]);
                break;
            case 'static':
                if ($upload) {
                    $result = $media->image($upload, $directory);
                    $files[] = $result['file'];
                    $fields['width'] = $result['width'];
                    $fields['height'] = $result['height'];
                } else {
                    abort_unless($base && $base->kind === 'static', 422, 'Selecciona una imagen.');
                    $files = $copied;
                    $fields['width'] = $base->width;
                    $fields['height'] = $base->height;
                }
                $config = Validator::make($v['config'] ?? [], ['duration_ms' => 'required|integer|between:100,60000'])->validate();
                $config['duration_ms'] = (int) $config['duration_ms'];
                $fields['definition'] = $config;
                $fields['duration_ms'] = $config['duration_ms'];
                break;
            case 'gif':
                if ($upload) {
                    $fields = array_replace($fields, app(GifFrames::class)->decode(file_get_contents($upload->getRealPath()), $directory));
                } else {
                    abort_unless($base && ($base->kind ?? 'gif') === 'gif', 422, 'Selecciona un GIF.');
                    foreach (['directory', 'width', 'height', 'duration_ms', 'frames', 'frame_count', 'atlas_count', 'sha256'] as $field) {
                        $fields[$field] = $base->$field;
                    } $files = $copied;
                }
                break;
        }
        $files = array_values(array_filter($files, fn ($file) => $file['role'] !== 'thumbnail'));
        if ($v['kind'] !== 'gif' || ! empty($v['thumbnail'])) {
            $peaks = collect($files)->firstWhere('role', 'pcm')['metadata']['waveform'] ?? [];
            $files[] = $media->thumbnail($v['thumbnail'] ?? null, $directory, $peaks);
        } elseif ($base && ! $upload && $old = $base->mediaFiles->firstWhere('role', 'thumbnail')) {
            $files[] = array_intersect_key($old->toArray(), array_flip(['path', 'role', 'mime', 'bytes', 'sha256', 'metadata']));
        }

        return [$fields, $files, $layers];
    }
}
