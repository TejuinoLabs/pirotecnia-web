<?php

namespace App\Services\Shows\Effects;

use App\Models\ProductVisualEffect;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

final class EffectDefinition
{
    public const MAX_RENDER_COST = 80000;

    public const KINDS = ['gif', 'procedural', 'static', 'audio', 'synth', 'composition'];

    public static function catalog(): array
    {
        return json_decode(file_get_contents(resource_path('show-effects/constructor-presets.json')), true, flags: JSON_THROW_ON_ERROR);
    }

    public function visual(array $input): array
    {
        $defaults = self::catalog()['visual_defaults'];
        $v = Validator::make($input, ['config' => 'required|array:'.implode(',', array_keys($defaults)), 'config.shape' => 'required|in:'.implode(',', array_keys(self::catalog()['visual_presets'])), 'config.primary_color' => ['required', 'regex:/^#[a-fA-F0-9]{6}$/D'], 'config.secondary_color' => ['required', 'regex:/^#[a-fA-F0-9]{6}$/D'], 'config.distribution' => 'required|in:random,uniform,spiral', 'config.transition' => 'required|in:smooth,linear,soft', 'config.multicolor' => 'required|boolean'] + $this->numbers('config', [
            'seed' => [0, 2147483647, true], 'opacity' => [0, 1], 'brightness' => [.1, 2], 'pixel_size' => [1, 12, true], 'graphic_scale' => [.1, 2], 'particle_count' => [8, 600, true], 'particle_size' => [.5, 8], 'expansion' => [.1, 1.4], 'fade' => [.1, 5], 'trail_length' => [0, 1], 'curvature' => [0, 1], 'flicker' => [0, 1], 'size_variation' => [0, 1], 'color_variation' => [0, 1], 'duration_ms' => [200, 10000, true], 'playback_speed' => [.25, 2], 'appear' => [0, .4], 'disappear' => [.05, .8], 'repetitions' => [1, 8, true], 'interval_ms' => [0, 3000, true], 'direction' => [-360, 360], 'anchor_x' => [0, 1], 'anchor_y' => [0, 1],
        ]))->validate()['config'];
        $v = $this->typed($v, ['seed', 'pixel_size', 'particle_count', 'duration_ms', 'repetitions', 'interval_ms'], ['multicolor']);
        $duration = (int) round(($v['duration_ms'] * $v['repetitions'] + ($v['repetitions'] - 1) * $v['interval_ms']) / $v['playback_speed']);
        abort_if($duration > 60000, 422, 'El recurso visual admite hasta 60 segundos. Reduce las repeticiones.');

        return ['definition' => $v, 'duration_ms' => $duration, 'width' => 512, 'height' => 512, 'anchor_x' => $v['anchor_x'], 'anchor_y' => $v['anchor_y']];
    }

    public function sound(array $input): array
    {
        $defaults = self::catalog()['sound_defaults'];
        $v = Validator::make($input, ['config' => 'required|array:'.implode(',', array_keys($defaults)), 'config.preset' => 'required|in:'.implode(',', array_keys(self::catalog()['sound_presets'])), 'config.waveform' => 'required|in:sine,triangle,square,sawtooth,noise', 'config.filter' => 'required|in:lowpass,highpass'] + $this->numbers('config', ['seed' => [0, 2147483647, true], 'frequency_start' => [40, 10000], 'frequency_end' => [40, 10000], 'noise' => [0, 1], 'attack_ms' => [1, 1000, true], 'decay' => [.1, 12], 'cutoff' => [40, 10000], 'pulses' => [1, 80, true], 'pulse_jitter' => [0, 1], 'volume' => [0, 1], 'duration_ms' => [100, 15000, true]]))->validate()['config'];
        $v = $this->typed($v, ['seed', 'attack_ms', 'pulses', 'duration_ms']);
        $edits = $this->edits($input['edits'] ?? [], $v['duration_ms']);

        return ['definition' => ['synthesis' => $v, 'edits' => $edits], 'duration_ms' => $this->audioDuration($edits), 'width' => 512, 'height' => 256];
    }

    public function edits(array $input, int $duration): array
    {
        $defaults = self::catalog()['audio_edit_defaults'];
        $defaults['trim_end_ms'] = $duration;
        $edits = array_replace($defaults, $input);
        $v = Validator::make(['edits' => $edits], ['edits' => 'required|array:'.implode(',', array_keys($defaults)), 'edits.normalize' => 'required|boolean', 'edits.muted' => 'required|boolean'] + $this->numbers('edits', ['trim_start_ms' => [0, $duration - 20, true], 'trim_end_ms' => [20, $duration, true], 'gain' => [0, 2], 'fade_in_ms' => [0, 10000, true], 'fade_out_ms' => [0, 10000, true], 'pitch_semitones' => [-12, 12], 'speed' => [.25, 2], 'repeats' => [1, 8, true]]))->validate()['edits'];
        $v = $this->typed($v, ['trim_start_ms', 'trim_end_ms', 'fade_in_ms', 'fade_out_ms', 'repeats'], ['normalize', 'muted']);
        abort_unless($v['trim_end_ms'] - $v['trim_start_ms'] >= 20 && $this->audioDuration($v) >= 20 && $this->audioDuration($v) <= 60000, 422, 'El recorte debe durar al menos 20 ms y el resultado entre 20 ms y 60 segundos.');

        return $v;
    }

    public function audioDuration(array $edits): int
    {
        return (int) round(($edits['trim_end_ms'] - $edits['trim_start_ms']) / $edits['speed'] * $edits['repeats']);
    }

    public function composition(array $input): array
    {
        $v = Validator::make($input, ['layers' => 'required|array|list|min:1|max:12', 'layers.*' => 'array:id,resource_id,start_ms,duration_ms,gain,muted,active,loop,x,y,scale,rotation,opacity', 'layers.*.id' => 'required|uuid|distinct', 'layers.*.resource_id' => 'required|integer', 'layers.*.muted' => 'required|boolean', 'layers.*.active' => 'required|boolean', 'layers.*.loop' => 'required|boolean'] + $this->numbers('layers.*', ['start_ms' => [0, 60000, true], 'duration_ms' => [20, 60000, true], 'gain' => [0, 2], 'x' => [0, 1], 'y' => [0, 1], 'scale' => [.01, 4], 'rotation' => [-3600, 3600], 'opacity' => [0, 1]]))->validate();
        $v['layers'] = array_map(fn ($layer) => $this->typed($layer, ['resource_id', 'start_ms', 'duration_ms'], ['muted', 'active', 'loop']), $v['layers']);
        $ids = array_column($v['layers'], 'resource_id');
        $resources = ProductVisualEffect::whereIn('id', $ids)->get()->keyBy('id');
        $nodes = 0;
        $work = 0;
        foreach ($v['layers'] as $i => $layer) {
            $resource = $resources[$layer['resource_id']] ?? null;
            if (! $resource || ! $resource->active || $layer['start_ms'] + $layer['duration_ms'] > 60000) {
                throw ValidationException::withMessages(['layers.'.$i => 'Elige un recurso activo y tiempos dentro de 60 segundos.']);
            }
            $this->budget($resource, 1, $nodes, $work);
        }
        abort_if($nodes > 48 || $work > 6000, 422, 'La composición supera el presupuesto de capas o partículas.');

        return ['layers' => $v['layers'], 'definition' => [], 'duration_ms' => max(array_map(fn ($l) => $l['start_ms'] + $l['duration_ms'], $v['layers'])), 'width' => 512, 'height' => 512];
    }

    public function renderCost(ProductVisualEffect $resource, array &$cache = [], int $depth = 0): int
    {
        abort_if($depth > 3, 422, 'El recurso supera los niveles de composición admitidos.');
        if (isset($cache[$resource->id])) {
            return $cache[$resource->id];
        }
        $cost = match ($resource->kind ?? 'gif') {
            'audio', 'synth' => 0,
            'procedural' => (int) ($resource->definition['particle_count'] * (1 + ceil($resource->definition['trail_length'] * 8))),
            'composition' => 0,
            default => 1,
        };
        if ($resource->kind === 'composition') {
            foreach ($resource->components as $component) {
                if ($component->active) {
                    $cost += $this->renderCost(ProductVisualEffect::findOrFail($component->resource_id), $cache, $depth + 1);
                }
            }
        }

        return $cache[$resource->id] = $cost;
    }

    private function budget(ProductVisualEffect $resource, int $depth, int &$nodes, int &$work): void
    {
        abort_if($depth > 3 || ++$nodes > 48, 422, 'La composición admite hasta tres niveles y 48 recursos resueltos.');
        $work += $resource->kind === 'procedural' ? (int) ($resource->definition['particle_count'] ?? 0) : 0;
        if ($resource->kind === 'composition') {
            foreach ($resource->components as $component) {
                $this->budget(ProductVisualEffect::findOrFail($component->resource_id), $depth + 1, $nodes, $work);
            }
        }
    }

    private function typed(array $values, array $integers = [], array $booleans = []): array
    {
        foreach ($values as $key => &$value) {
            if (in_array($key, $booleans, true)) {
                $value = (bool) $value;
            } elseif (in_array($key, $integers, true)) {
                $value = (int) $value;
            } elseif (is_numeric($value)) {
                $value = (float) $value;
            }
        }

        return $values;
    }

    private function numbers(string $prefix, array $fields): array
    {
        $rules = [];
        foreach ($fields as $field => $range) {
            $rules[$prefix.'.'.$field] = ['required', ($range[2] ?? false) ? 'integer' : 'numeric', 'between:'.$range[0].','.$range[1]];
        }

        return $rules;
    }
}
