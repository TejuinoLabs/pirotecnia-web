<?php

namespace App\Http\Controllers\Panel;

use App\Http\Controllers\Controller;
use App\Models\EffectExport;
use App\Models\ProductVisualEffect;
use App\Models\ShowDesign;
use App\Services\Shows\Effects\EffectExports;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;

class EffectExportController extends Controller
{
    public function store(Request $request, ProductVisualEffect $effect, EffectExports $service)
    {
        $request->validate(['file' => 'required|file|max:32768']);
        $input = $request->all();
        if (is_string($input['options'] ?? null)) {
            try {
                $input['options'] = json_decode($input['options'], true, 8, JSON_THROW_ON_ERROR);
            } catch (\JsonException) {
                abort(422, 'Los ajustes de exportación no son válidos.');
            }
        }

        return response()->json(['data' => $service->create($request->user(), $effect, $input, $request->file('file'))], 202);
    }

    public function listing(Request $request, ProductVisualEffect $effect, EffectExports $service)
    {
        Gate::authorize('viewAny', ShowDesign::class);

        return response()->json(['data' => EffectExport::where('effect_id', $effect->id)->where('created_by', $request->user()->id)->orderByDesc('created_at')->orderByDesc('id')->limit(10)->get()->map(fn ($e) => $service->project($e))]);
    }

    public function show(Request $request, EffectExport $export, EffectExports $service)
    {
        $this->authorizeExport($request, $export);

        return response()->json(['data' => $service->project($export)]);
    }

    public function download(Request $request, EffectExport $export)
    {
        $this->authorizeExport($request, $export);
        abort_unless($export->status === 'ready' && $export->output_path && Storage::disk('local')->exists($export->output_path), 404);
        $extension = ['png' => 'zip', 'gif' => 'gif', 'wav' => 'wav'][$export->format];

        return response()->download(Storage::disk('local')->path($export->output_path), 'efecto.'.$extension, ['Cache-Control' => 'private, no-store', 'X-Content-Type-Options' => 'nosniff']);
    }

    private function authorizeExport(Request $request, EffectExport $export): void
    {
        Gate::authorize('viewAny', ShowDesign::class);
        abort_unless((int) $export->created_by === (int) $request->user()->id, 404);
    }
}
