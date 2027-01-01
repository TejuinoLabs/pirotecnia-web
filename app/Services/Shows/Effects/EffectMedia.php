<?php

namespace App\Services\Shows\Effects;

use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Process;

final class EffectMedia
{
    public function audio(UploadedFile $file, string $directory): array
    {
        abort_if($file->getSize() > 20 * 1024 * 1024, 422, 'El audio supera 20 MB.');
        $head = file_get_contents($file->getRealPath(), false, null, 0, 16);
        $format = str_starts_with($head, 'RIFF') && substr($head, 8, 4) === 'WAVE' ? 'wav' : (str_starts_with($head, 'OggS') ? 'ogg' : ((str_starts_with($head, 'ID3') || (strlen($head) > 1 && ord($head[0]) === 255 && (ord($head[1]) & 224) === 224)) ? 'mp3' : null));
        abort_unless($format, 422, 'Selecciona un archivo WAV, MP3 u OGG válido.');
        abort_unless(Storage::disk('local')->putFileAs($directory, $file, 'original.'.$format), 503, 'No se pudo conservar el audio original.');
        $original = Storage::disk('local')->path($directory.'/original.'.$format);
        $probe = new Process([$this->binary('ffprobe'), '-v', 'error', '-protocol_whitelist', 'file', '-f', $format, '-select_streams', 'a', '-show_entries', 'format=duration:stream=sample_rate,channels', '-of', 'json', $original]);
        $probe->setTimeout(12);
        try {
            $probe->run();
            $data = $probe->isSuccessful() ? json_decode($probe->getOutput(), true) : null;
            $duration = (float) ($data['format']['duration'] ?? 0);
            $streams = $data['streams'] ?? [];
            if ($duration <= 0 || $duration > 60.1 || count($streams) !== 1 || (int) ($streams[0]['channels'] ?? 0) > 2 || (int) ($streams[0]['sample_rate'] ?? 0) > 96000) {
                throw ValidationException::withMessages(['media' => 'El audio debe durar hasta 60 segundos, con uno o dos canales y hasta 96 kHz.']);
            }
            $destination = Storage::disk('local')->path($directory.'/pcm.wav');
            $convert = new Process([$this->binary('ffmpeg'), '-v', 'error', '-nostdin', '-protocol_whitelist', 'file', '-f', $format, '-i', $original, '-map', '0:a:0', '-vn', '-t', '60', '-ac', '1', '-ar', '22050', '-c:a', 'pcm_s16le', '-map_metadata', '-1', '-y', $destination]);
            $convert->setTimeout(18);
            $convert->run();
            abort_unless($convert->isSuccessful() && is_file($destination), 422, 'No se pudo decodificar el audio. Prueba otro archivo.');
            $info = $this->wav($destination);

            return ['duration_ms' => $info['duration_ms'], 'files' => [
                $this->file($directory.'/original.'.$format, 'original', ['wav' => 'audio/wav', 'mp3' => 'audio/mpeg', 'ogg' => 'audio/ogg'][$format]),
                $this->file($directory.'/pcm.wav', 'pcm', 'audio/wav', $info),
            ]];
        } catch (\Symfony\Component\Process\Exception\ProcessTimedOutException) {
            throw ValidationException::withMessages(['media' => 'El audio requiere demasiado procesamiento. Reduce su tamaño o duración.']);
        }
    }

    public function image(UploadedFile $file, string $directory): array
    {
        abort_if($file->getSize() > 5 * 1024 * 1024, 422, 'La imagen supera 5 MB.');
        $bytes = file_get_contents($file->getRealPath());
        $size = @getimagesizefromstring($bytes);
        abort_unless($size && in_array($size[2], [IMAGETYPE_PNG, IMAGETYPE_JPEG, IMAGETYPE_WEBP], true) && $size[0] <= 1024 && $size[1] <= 1024, 422, 'La imagen debe ser PNG, JPEG o WebP de hasta 1024 × 1024.');
        $image = @imagecreatefromstring($bytes);
        abort_unless($image, 422, 'La imagen no se pudo decodificar.');
        $this->png($image, $directory.'/image.png');
        imagedestroy($image);

        return ['width' => $size[0], 'height' => $size[1], 'file' => $this->file($directory.'/image.png', 'image', 'image/png')];
    }

    public function thumbnail(?string $data, string $directory, array $peaks = []): array
    {
        if ($data) {
            abort_unless(strlen($data) <= 400000 && preg_match('/^data:image\/png;base64,([A-Za-z0-9+\/=]+)$/D', $data, $match), 422, 'La miniatura debe ser PNG.');
            $bytes = base64_decode($match[1], true);
            $size = $bytes ? @getimagesizefromstring($bytes) : false;
            abort_unless($size && $size[2] === IMAGETYPE_PNG && $size[0] <= 640 && $size[1] <= 640, 422, 'La miniatura supera 640 × 640.');
            $image = @imagecreatefromstring($bytes);
            abort_unless($image, 422, 'La miniatura no es válida.');
        } else {
            $image = imagecreatetruecolor(320, 180);
            imagealphablending($image, false);
            imagefill($image, 0, 0, imagecolorallocatealpha($image, 0, 0, 0, 127));
            $color = imagecolorallocatealpha($image, 255, 78, 180, 0);
            if ($peaks) {
                foreach ($peaks as $i => $peak) {
                    $x = (int) ($i / count($peaks) * 316 + 2);
                    $h = (int) (min(1, $peak) * 75);
                    imageline($image, $x, 90 - $h, $x, 90 + $h, $color);
                }
            } else {
                for ($i = 0; $i < 24; $i++) {
                    $a = $i * M_PI / 12;
                    imageline($image, 160, 90, (int) (160 + cos($a) * 65), (int) (90 + sin($a) * 65), $color);
                }
            }
        }
        $this->png($image, $directory.'/thumbnail.png');
        imagedestroy($image);

        return $this->file($directory.'/thumbnail.png', 'thumbnail', 'image/png');
    }

    public function file(string $path, string $role, string $mime, array $metadata = []): array
    {
        return ['path' => $path, 'role' => $role, 'mime' => $mime, 'bytes' => Storage::disk('local')->size($path), 'sha256' => hash_file('sha256', Storage::disk('local')->path($path)), 'metadata' => $metadata];
    }

    public function binary(string $name): string
    {
        foreach ([$name === 'ffmpeg' ? config('show-effects.ffmpeg') : config('show-effects.ffprobe'), '/opt/homebrew/bin/'.$name, '/usr/local/bin/'.$name, '/usr/bin/'.$name] as $path) {
            if (is_string($path) && is_file($path) && is_executable($path)) {
                return $path;
            }
        }
        abort(503, 'El servidor necesita FFmpeg y ffprobe para importar audio.');
    }

    private function wav(string $path): array
    {
        $stream = fopen($path, 'rb');
        try {
            abort_unless(fread($stream, 4) === 'RIFF', 422, 'El audio procesado no es WAV.');
            fseek($stream, 12);
            $rate = $samples = 0;
            $offset = $length = 0;
            while (! feof($stream)) {
                $header = fread($stream, 8);
                if (strlen($header) !== 8) {
                    break;
                }
                $bytes = unpack('V', substr($header, 4))[1];
                if (substr($header, 0, 4) === 'fmt ') {
                    $fmt = fread($stream, $bytes);
                    $fields = unpack('vformat/vchannels/Vrate/Vbyte_rate/vblock/vbits', $fmt);
                    abort_unless($fields['format'] === 1 && $fields['channels'] === 1 && $fields['bits'] === 16 && $fields['rate'] === 22050, 422, 'El audio procesado usa un formato inesperado.');
                    $rate = $fields['rate'];
                } elseif (substr($header, 0, 4) === 'data') {
                    $offset = ftell($stream);
                    $length = min($bytes, filesize($path) - $offset);
                    break;
                } else {
                    fseek($stream, $bytes, SEEK_CUR);
                }
                if ($bytes % 2) {
                    fseek($stream, 1, SEEK_CUR);
                }
            }
            abort_unless($rate && $length > 0 && $length <= 22050 * 2 * 60, 422, 'El audio procesado excede el presupuesto de muestras.');
            $peaks = array_fill(0, 256, 0.0);
            while (! feof($stream) && $samples < $length / 2) {
                $chunk = fread($stream, min(32768, $length - $samples * 2));
                if (! $chunk) {
                    break;
                }
                foreach (unpack('v*', $chunk) as $sample) {
                    $value = abs($sample >= 32768 ? $sample - 65536 : $sample) / 32768;
                    $index = min(255, (int) ($samples++ / ($length / 2) * 256));
                    $peaks[$index] = max($peaks[$index], round($value, 5));
                }
            }

            return ['duration_ms' => (int) round($samples / $rate * 1000), 'sample_rate' => $rate, 'channels' => 1, 'waveform' => $peaks];
        } finally {
            fclose($stream);
        }
    }

    private function png(\GdImage $image, string $path): void
    {
        imagesavealpha($image, true);
        ob_start();
        imagepng($image);
        $bytes = ob_get_clean();
        abort_unless(Storage::disk('local')->put($path, $bytes), 503, 'No se pudo conservar el archivo multimedia.');
    }
}
