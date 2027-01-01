<?php

namespace App\Services\Shows;

use App\Models\ProductVisualEffect;
use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** Only artistic coordinates/timing; no firing, installation, stock or financial fields. */
final class ShowDocument
{
    public static function settings(): array
    {
        return ['width' => 1600, 'height' => 900, 'background' => '#080d20', 'horizon' => .85, 'grid' => true, 'snap' => true, 'grid_step' => .025, 'time_snap_ms' => 100, 'zoom' => 1, 'pan_x' => 0, 'pan_y' => 0, 'timeline_zoom' => 60, 'loop' => false];
    }

    public function validate(array $input, array $existingInactive = []): array
    {
        $rules = [
            'name' => ['required', 'string', 'max:160'], 'event_id' => ['nullable', 'integer', 'exists:events,id'], 'package_id' => ['nullable', 'integer', 'exists:packages,id'],
            'status' => ['required', 'in:draft,review,approved,archived'], 'duration_ms' => ['required', 'integer', 'min:100', 'max:3600000'],
            'settings' => ['required', 'array:width,height,background,horizon,grid,snap,grid_step,time_snap_ms,zoom,pan_x,pan_y,timeline_zoom,loop'],
            'settings.width' => ['required', 'integer', 'between:320,3840'], 'settings.height' => ['required', 'integer', 'between:240,2160'],
            'settings.background' => ['required', 'regex:/^#[a-fA-F0-9]{6}$/D'],
            'settings.horizon' => ['required', 'numeric', 'between:0,1'], 'settings.grid' => ['required', 'boolean'], 'settings.snap' => ['required', 'boolean'],
            'settings.grid_step' => ['required', 'numeric', 'between:0.005,0.25'], 'settings.time_snap_ms' => ['required', 'integer', 'between:10,10000'],
            'settings.zoom' => ['required', 'numeric', 'between:0.25,4'], 'settings.pan_x' => ['required', 'numeric', 'between:-4000,4000'], 'settings.pan_y' => ['required', 'numeric', 'between:-4000,4000'],
            'settings.timeline_zoom' => ['required', 'numeric', 'between:10,200'], 'settings.loop' => ['required', 'boolean'],
            'tracks' => ['required', 'array', 'list', 'min:1', 'max:16'], 'tracks.*' => ['array:id,name,position,color'],
            'tracks.*.id' => ['required', 'uuid', 'distinct'], 'tracks.*.name' => ['required', 'string', 'max:80'], 'tracks.*.position' => ['required', 'integer', 'between:0,15'], 'tracks.*.color' => ['required', 'regex:/^#[a-fA-F0-9]{6}$/D'],
            'items' => ['present', 'array', 'list', 'max:240'], 'items.*' => ['array:id,track_id,effect_id,name,start_ms,duration_ms,x,y,rotation,scale,opacity,anchor_x,anchor_y,z_index,visible,locked,flip_x,group_id,gain,muted'],
            'items.*.id' => ['required', 'uuid', 'distinct'], 'items.*.track_id' => ['required', 'uuid'], 'items.*.effect_id' => ['required', 'integer'], 'items.*.name' => ['required', 'string', 'max:160'],
            'items.*.start_ms' => ['required', 'integer', 'min:0', 'max:3600000'], 'items.*.duration_ms' => ['required', 'integer', 'between:20,3600000'],
            'items.*.rotation' => ['required', 'numeric', 'between:-3600,3600'], 'items.*.scale' => ['required', 'numeric', 'between:0.01,10'], 'items.*.opacity' => ['required', 'numeric', 'between:0,1'],
            'items.*.z_index' => ['required', 'integer', 'between:-10000,10000'], 'items.*.group_id' => ['nullable', 'uuid'], 'items.*.gain' => ['sometimes', 'numeric', 'between:0,2'], 'items.*.muted' => ['sometimes', 'boolean'],
        ];
        foreach (['x', 'y', 'anchor_x', 'anchor_y'] as $field) {
            $rules['items.*.'.$field] = ['required', 'numeric', 'between:0,1'];
        }
        foreach (['visible', 'locked', 'flip_x'] as $field) {
            $rules['items.*.'.$field] = ['required', 'boolean'];
        }
        $data = Validator::make($input, $rules)->validate();
        $effects = ProductVisualEffect::whereIn('id', array_column($data['items'], 'effect_id'))->get()->keyBy('id');
        $tracks = array_column($data['tracks'], 'id');
        $costs = [];
        $events = [];
        $definitions = app(\App\Services\Shows\Effects\EffectDefinition::class);
        foreach ($data['items'] as $index => $item) {
            $effect = $effects[$item['effect_id']] ?? null;
            if (! in_array($item['track_id'], $tracks, true) || ! $effect || (! $effect->active && ($existingInactive[$item['id']] ?? null) !== (int) $effect->id)) {
                throw ValidationException::withMessages(['items.'.$index => 'Selecciona una pista del diseño y un efecto activo; los efectos archivados solo se conservan en sus instancias históricas.']);
            }
            if ($item['visible']) {
                $cost = $definitions->renderCost($effect, $costs);
                $events[] = [$item['start_ms'], $cost];
                $events[] = [$item['start_ms'] + $item['duration_ms'], -$cost];
            }
            if ($data['duration_ms'] < $item['start_ms'] + $item['duration_ms']) {
                throw ValidationException::withMessages(['items.'.$index.'.duration_ms' => 'El efecto termina después de la simulación. Amplía su duración o mueve el bloque.']);
            }
        }
        usort($events, fn ($a, $b) => ($a[0] <=> $b[0]) ?: ($a[1] <=> $b[1]));
        $running = 0;
        foreach ($events as [, $delta]) {
            $running += $delta;
            if ($running > \App\Services\Shows\Effects\EffectDefinition::MAX_RENDER_COST) {
                throw ValidationException::withMessages(['items' => 'Demasiadas partículas y estelas coinciden. Reduce su cantidad, oculta instancias o sepáralas en el tiempo.']);
            }
        }
        $data['name'] = trim($data['name']);
        $data['event_id'] ??= null;
        $data['package_id'] ??= null;

        return $data;
    }
}
