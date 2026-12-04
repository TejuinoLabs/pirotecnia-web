<?php

namespace App\Services\IntelligentInventory;

use App\Services\Inventory\InventoryData as Data;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Facades\Validator;

/** One upload policy/storage boundary for inventory and commercial captures. */
class CaptureMedia
{
    public function upload(UploadedFile $file, int $version, callable $authorizeLocked, callable $present): array
    {
        Validator::make(['file' => $file], ['file' => ['required', 'file', 'max:10240', 'mimetypes:application/pdf,image/jpeg,image/png,image/webp,audio/mpeg,audio/mp4,audio/x-m4a,audio/wav,audio/x-wav,audio/webm,video/webm,audio/ogg,video/mp4']])->validate();
        $mime = $file->getMimeType();
        if (str_starts_with($mime, 'image/')) {
            $size = @getimagesize($file->getRealPath());
            Data::assert($size && $size[0] <= 12000 && $size[1] <= 12000 && $size[0] * $size[1] <= 40000000, 'Imagen demasiado grande o ilegible.');
        }
        $hash = hash_file('sha256', $file->getRealPath());
        $path = null;
        try {
            return DB::transaction(function () use ($file, $version, $authorizeLocked, $present, $mime, $hash, &$path) {
                $draft = $authorizeLocked();
                app(CaptureService::class)->editable($draft, $version);
                $q = DB::table('inventory_capture_evidence')->where('draft_id', $draft->id);
                if (! (clone $q)->where('sha256', $hash)->exists()) {
                    Data::assert((clone $q)->count() < 5 && (clone $q)->sum('size') + $file->getSize() <= 20 * 1024 * 1024, 'Máximo cinco archivos de 10 MB y 20 MB totales.');
                    $path = $file->store('inventory-captures/'.$draft->id, 'local');
                    Data::assert((bool) $path, 'No se pudo almacenar la evidencia.');
                    Data::insert('inventory_capture_evidence', ['draft_id' => $draft->id, 'path' => $path, 'mime' => $mime, 'size' => $file->getSize(), 'sha256' => $hash]);
                    Data::update('inventory_capture_drafts', $draft->id, ['version' => $version + 1, 'status' => 'draft']);
                }

                return $present();
            });
        } catch (\Throwable $e) {
            if ($path) {
                Storage::disk('local')->delete($path);
            }
            throw $e;
        }
    }
}
