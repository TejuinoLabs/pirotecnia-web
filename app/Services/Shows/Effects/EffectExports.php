<?php

namespace App\Services\Shows\Effects;

use App\Jobs\Shows\RenderEffectExport;
use App\Models\EffectExport;
use App\Models\ProductVisualEffect;
use App\Models\ShowDesign;
use App\Models\User;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;
use Illuminate\Support\Str;

final class EffectExports
{
    public function create(User $actor, ProductVisualEffect $effect, array $input, UploadedFile $file): array
    {
        Gate::forUser($actor)->authorize('manageEffects', ShowDesign::class);
        abort_unless((config('queue.connections.database.connection') ?: config('database.default')) === config('database.default'), 503, 'La cola multimedia necesita la misma conexión de datos que el diseñador.');
        $v = Validator::make($input, ['request_id' => 'required|uuid', 'format' => 'required|in:gif,png,wav', 'options' => 'required|array:width,height,fps,duration_ms,transparent,pixel_scale', 'options.width' => 'required|integer|in:128,256,512', 'options.height' => 'required|integer|in:128,256,512', 'options.fps' => 'required|integer|between:1,30', 'options.duration_ms' => 'required|integer|between:100,60000', 'options.transparent' => 'required|boolean', 'options.pixel_scale' => 'required|integer|between:1,8'])->validate();
        foreach (['width', 'height', 'fps', 'duration_ms', 'pixel_scale'] as $field) {
            $v['options'][$field] = (int) $v['options'][$field];
        }
        $v['options']['transparent'] = (bool) $v['options']['transparent'];
        abort_if($file->getSize() > 32 * 1024 * 1024, 422, 'La exportación supera 32 MB. Reduce resolución o duración.');
        $count = (int) ceil($v['options']['duration_ms'] * $v['options']['fps'] / 1000);
        if ($v['format'] !== 'wav') {
            abort_if($count > 240 || $v['options']['width'] * $v['options']['height'] * $count > 16000000, 422, 'Reduce resolución, duración o FPS: hasta 240 fotogramas y 16 millones de píxeles.');
        }
        $hash = hash('sha256', json_encode([$effect->id, $v, hash_file('sha256', $file->getRealPath())], JSON_THROW_ON_ERROR));
        if ($known = EffectExport::where('created_by', $actor->id)->where('request_id', $v['request_id'])->first()) {
            abort_unless(hash_equals($known->request_hash, $hash), 409, 'La solicitud corresponde a otra exportación.');

            return $this->project($known);
        }
        $id = (string) Str::uuid();
        $directory = 'show-effect-exports/'.$id;
        $saved = false;
        try {
            abort_unless(Storage::disk('local')->putFileAs($directory, $file, $v['format'] === 'wav' ? 'input.wav' : 'input.zip'), 503, 'No se pudo conservar el archivo para exportar.');
            if ($v['format'] !== 'wav') {
                $this->archive(Storage::disk('local')->path($directory.'/input.zip'), $count)->close();
            }
            $export = DB::transaction(function () use ($actor, $effect, $v, $hash, $id, $directory) {
                DB::table('users')->where('id', $actor->id)->lockForUpdate()->first();
                if ($old = EffectExport::where('created_by', $actor->id)->where('request_id', $v['request_id'])->first()) {
                    abort_unless(hash_equals($old->request_hash, $hash), 409, 'La solicitud corresponde a otra exportación.');

                    return $old;
                }
                abort_if(EffectExport::where('created_by', $actor->id)->whereIn('status', ['queued', 'processing'])->count() >= 3, 422, 'Espera a que terminen tus exportaciones pendientes.');
                $export = EffectExport::create(['id' => $id, 'effect_id' => $effect->id, 'created_by' => $actor->id, 'request_id' => $v['request_id'], 'request_hash' => $hash, 'format' => $v['format'], 'status' => 'queued', 'progress' => 0, 'options' => $v['options'], 'directory' => $directory]);
                // The database queue shares the transaction: both intent and enqueue commit together.
                RenderEffectExport::dispatch($id)->onConnection('database')->onQueue(config('show-effects.export_queue', 'show-effects'));

                return $export;
            }, 3);
            $saved = $export->id === $id;

            return $this->project($export);
        } finally {
            if (! $saved) {
                Storage::disk('local')->deleteDirectory($directory);
            }
        }
    }

    public function archive(string $path, int $frames): \ZipArchive
    {
        abort_unless(class_exists(\ZipArchive::class), 503, 'La exportación requiere soporte ZIP.');
        $zip = new \ZipArchive;
        abort_unless($zip->open($path, \ZipArchive::RDONLY | \ZipArchive::CHECKCONS) === true, 422, 'El archivo de fotogramas no es válido.');
        try {
            abort_unless($zip->numFiles === $frames, 422, 'La cantidad de fotogramas no coincide con los ajustes.');
            $total = 0;
            for ($i = 0; $i < $frames; $i++) {
                $entry = $zip->statName(sprintf('frame-%04d.png', $i));
                abort_unless($entry && $entry['size'] > 0 && $entry['size'] <= 4 * 1024 * 1024, 422, 'Los fotogramas deben ser PNG numerados.');
                $total += $entry['size'];
                abort_if($total > 32 * 1024 * 1024, 422, 'El archivo expandido supera 32 MB.');
            }

            return $zip;
        } catch (\Throwable $error) {
            $zip->close();
            throw $error;
        }
    }

    public function project(EffectExport $export): array
    {
        return ['id' => $export->id, 'effect_id' => $export->effect_id, 'format' => $export->format, 'status' => $export->status, 'progress' => $export->progress, 'error_code' => $export->error_code,
            'download_url' => $export->status === 'ready' ? route('shows.export.download', $export) : null];
    }
}
