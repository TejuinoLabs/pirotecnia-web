<?php

namespace App\Jobs\Shows;

use App\Models\EffectExport;
use App\Services\Shows\Effects\EffectExports;
use App\Services\Shows\Effects\EffectMedia;
use Illuminate\Contracts\Queue\ShouldQueue;
use Illuminate\Foundation\Queue\Queueable;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;

class RenderEffectExport implements ShouldQueue
{
    use Queueable;

    public int $tries = 1;

    public int $timeout = 60;

    public bool $failOnTimeout = true;

    public function __construct(public string $exportId) {}

    public function handle(): void
    {
        if (! EffectExport::whereKey($this->exportId)->where('status', 'queued')->update(['status' => 'processing', 'progress' => 1])) {
            return;
        }
        $export = EffectExport::findOrFail($this->exportId);
        try {
            $path = $export->format === 'wav' ? $this->audio($export) : $this->images($export);
            $export->update(['status' => 'ready', 'progress' => 100, 'output_path' => $path]);
        } catch (\Throwable $error) {
            $export->update(['status' => 'failed', 'error_code' => 'EXPORT_PROCESSING_FAILED']);
            Storage::disk('local')->delete([$export->directory.'/result.gif', $export->directory.'/result.zip', $export->directory.'/result.wav']);
            Log::warning('Show effect export failed.', ['export_id' => $export->id, 'exception_type' => get_class($error)]);
        } finally {
            Storage::disk('local')->delete([$export->directory.'/input.zip', $export->directory.'/input.wav']);
            Storage::disk('local')->deleteDirectory($export->directory.'/temporary');
        }
    }

    public function failed(?\Throwable $error): void
    {
        $export = EffectExport::find($this->exportId);
        if ($export && $export->status !== 'ready') {
            $export->update(['status' => 'failed', 'error_code' => 'EXPORT_WORKER_FAILED']);
            Storage::disk('local')->deleteDirectory($export->directory);
        }
    }

    private function audio(EffectExport $export): string
    {
        $file = new UploadedFile(Storage::disk('local')->path($export->directory.'/input.wav'), 'input.wav', 'audio/wav', null, true);
        app(EffectMedia::class)->audio($file, $export->directory.'/temporary');
        $path = $export->directory.'/result.wav';
        abort_unless(Storage::disk('local')->copy($export->directory.'/temporary/pcm.wav', $path), 503);

        return $path;
    }

    private function images(EffectExport $export): string
    {
        $o = $export->options;
        $count = (int) ceil($o['duration_ms'] * $o['fps'] / 1000);
        $zip = app(EffectExports::class)->archive(Storage::disk('local')->path($export->directory.'/input.zip'), $count);
        $gif = null;
        $result = null;
        $limits = [];
        try {
            if ($export->format === 'gif') {
                abort_unless(class_exists(\Imagick::class), 503);
                foreach ([\Imagick::RESOURCETYPE_MEMORY => 67108864, \Imagick::RESOURCETYPE_MAP => 134217728, \Imagick::RESOURCETYPE_DISK => 1073741824, \Imagick::RESOURCETYPE_THREAD => 1] as $r => $limit) {
                    $limits[$r] = \Imagick::getResourceLimit($r);
                    \Imagick::setResourceLimit($r, $limits[$r] > 0 ? min($limits[$r], $limit) : $limit);
                }
                $gif = new \Imagick;
            } else {
                $result = new \ZipArchive;
                abort_unless($result->open(Storage::disk('local')->path($export->directory.'/result.zip'), \ZipArchive::CREATE | \ZipArchive::OVERWRITE) === true, 503);
            }
            $started = microtime(true);
            for ($i = 0; $i < $count; $i++) {
                abort_if(microtime(true) - $started > 50, 422);
                $name = sprintf('frame-%04d.png', $i);
                $stream = $zip->getStream($name);
                abort_unless($stream, 422);
                try {
                    $bytes = stream_get_contents($stream, 4 * 1024 * 1024 + 1);
                } finally {
                    fclose($stream);
                }
                $size = @getimagesizefromstring($bytes);
                abort_unless(strlen($bytes) <= 4 * 1024 * 1024 && $size && $size[2] === IMAGETYPE_PNG && $size[0] === $o['width'] && $size[1] === $o['height'], 422);
                $image = @imagecreatefromstring($bytes);
                abort_unless($image, 422);
                imagesavealpha($image, true);
                ob_start();
                imagepng($image);
                $clean = ob_get_clean();
                imagedestroy($image);
                if ($result) {
                    $result->addFromString($name, $clean);
                } else {
                    $frame = new \Imagick;
                    $frame->readImageBlob($clean);
                    $frame->setImageFormat('gif');
                    $frame->setImageDispose(\Imagick::DISPOSE_BACKGROUND);
                    $frame->setImageDelay((int) (round(($i + 1) * 100 / $o['fps']) - round($i * 100 / $o['fps'])));
                    $gif->addImage($frame);
                    $frame->clear();
                }
                $export->update(['progress' => 2 + (int) (($i + 1) / $count * 92)]);
            }
            if ($gif) {
                $gif->setImageIterations(0);
                $gif->setImageFormat('gif');
                abort_unless($gif->writeImages(Storage::disk('local')->path($export->directory.'/result.gif'), true), 503);
            }

            return $export->directory.($gif ? '/result.gif' : '/result.zip');
        } finally {
            $zip->close();
            $result?->close();
            $gif?->clear();
            foreach ($limits as $r => $limit) {
                \Imagick::setResourceLimit($r, $limit);
            }
        }
    }
}
