<?php

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\Controller;
use App\Models\ProductVisualEffect;
use App\Models\ShowDesign;
use App\Services\Shows\Effects\EffectBuilder;
use App\Services\Shows\Effects\EffectDefinition;
use App\Services\Shows\VisualEffects;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Schema;

class EffectBuilderController extends Controller
{
    public function index()
    {
        Gate::authorize('viewAny', ShowDesign::class);
        abort_unless(Schema::hasTable('effect_media_files'), 503, 'Actualiza el esquema del constructor de efectos.');

        return response()->view('panel.shows.constructor')->header('Cache-Control', 'private, no-store');
    }

    public function presets()
    {
        Gate::authorize('viewAny', ShowDesign::class);

        return response()->json(['data' => EffectDefinition::catalog() + ['kinds' => EffectDefinition::KINDS]]);
    }

    public function store(Request $request, EffectBuilder $service)
    {
        $request->validate(['media' => 'nullable|file|max:20480']);

        return response()->json(['data' => $service->save($request->user(), $this->payload($request), $request->file('media'))], 201);
    }

    public function version(Request $request, ProductVisualEffect $effect, EffectBuilder $service)
    {
        $request->validate(['media' => 'nullable|file|max:20480']);

        return response()->json(['data' => $service->save($request->user(), $this->payload($request), $request->file('media'), $effect)], 201);
    }

    public function duplicate(Request $request, ProductVisualEffect $effect, EffectBuilder $service)
    {
        return response()->json(['data' => $service->duplicate($request->user(), $effect, $request->validate(['request_id' => 'required|uuid', 'name' => 'sometimes|string|max:160']))], 201);
    }

    public function active(Request $request, ProductVisualEffect $effect)
    {
        Gate::authorize('manageEffects', ShowDesign::class);
        $v = $request->validate(['active' => 'required|boolean']);
        $effect->update($v);

        return response()->json(['data' => ['id' => $effect->id, 'active' => $effect->active]]);
    }

    public function favorite(Request $request, ProductVisualEffect $effect)
    {
        Gate::authorize('viewAny', ShowDesign::class);
        $v = $request->validate(['favorite' => 'required|boolean']);
        if ($v['favorite']) {
            DB::table('effect_favorites')->insertOrIgnore(['user_id' => $request->user()->id, 'effect_id' => $effect->id]);
        } else {
            DB::table('effect_favorites')->where('user_id', $request->user()->id)->where('effect_id', $effect->id)->delete();
        }

        return response()->json(['data' => $v]);
    }

    public function versions(ProductVisualEffect $effect, VisualEffects $service)
    {
        Gate::authorize('viewAny', ShowDesign::class);
        $family = $effect->family_uuid ?: $effect->uuid;
        $rows = ProductVisualEffect::where(fn ($q) => $q->where('family_uuid', $family)->orWhere('uuid', $family))->with(['mediaFiles', 'components'])->orderByDesc('version')->limit(50)->get();

        return response()->json(['data' => $rows->map(fn ($e) => $service->project($e, false))]);
    }

    private function payload(Request $request): array
    {
        $input = $request->all();
        foreach (['config', 'edits', 'layers'] as $field) {
            if (isset($input[$field]) && is_string($input[$field])) {
                try {
                    $input[$field] = json_decode($input[$field], true, 16, JSON_THROW_ON_ERROR);
                } catch (\JsonException) {
                    abort(422, 'La configuración multimedia no es válida.');
                }
            }
        }

        return $input;
    }
}
