<?php

namespace App\Services\Shows;

use Illuminate\Support\Facades\Storage;
use Illuminate\Validation\ValidationException;

/** Bounded GIF parsing before ImageMagick; coalescing preserves transparency and disposal modes. */
final class GifFrames
{
    private function reject(): never
    {
        throw ValidationException::withMessages(['animation' => 'El GIF no es válido o excede los límites: 5 MB, 1024 × 1024, 1200 fotogramas y un presupuesto de 80 millones de píxeles visuales y 10 minutos visuales.']);
    }

    public function inspect(string $bytes): array
    {
        $length = strlen($bytes);
        if ($length < 14 || $length > 5 * 1024 * 1024 || ! in_array(substr($bytes, 0, 6), ['GIF87a', 'GIF89a'])) {
            $this->reject();
        }
        $word = fn (int $p) => $p + 1 < $length ? ord($bytes[$p]) + (ord($bytes[$p + 1]) << 8) : 0;
        $width = $word(6);
        $height = $word(8);
        if (! $width || ! $height || $width > 1024 || $height > 1024) {
            $this->reject();
        }
        $packed = ord($bytes[10]);
        $at = 13 + (($packed & 128) ? 3 * (2 ** (($packed & 7) + 1)) : 0);
        $delays = [];
        $transparency = [];
        $transparent = false;
        $sourcePixels = 0;
        $background = [0, 0, 0];
        $colorAt = 13 + ord($bytes[11]) * 3;
        if (($packed & 128) && $colorAt + 2 < $at) {
            $background = [ord($bytes[$colorAt]), ord($bytes[$colorAt + 1]), ord($bytes[$colorAt + 2])];
        }
        $delay = 100;
        $ended = false;
        $skip = function () use (&$at, $bytes, $length): void {
            while ($at < $length) {
                $size = ord($bytes[$at++]);
                if ($size === 0) {
                    return;
                }
                $at += $size;
                if ($at > $length) {
                    $this->reject();
                }
            }
            $this->reject();
        };
        while ($at < $length) {
            $marker = ord($bytes[$at++]);
            if ($marker === 0x3B) {
                $ended = true;
                break;
            }
            if ($marker === 0x21) {
                if ($at >= $length) {
                    $this->reject();
                }
                $label = ord($bytes[$at++]);
                if ($label === 0xF9) {
                    if ($at + 5 >= $length || ord($bytes[$at]) !== 4 || ord($bytes[$at + 5]) !== 0) {
                        $this->reject();
                    }
                    $transparent = (ord($bytes[$at + 1]) & 1) !== 0;
                    $delay = $word($at + 2) ? max(20, $word($at + 2) * 10) : 100;
                    $at += 6;
                } else {
                    $skip();
                }

                continue;
            }
            if ($marker !== 0x2C || $at + 9 >= $length) {
                $this->reject();
            }
            $left = $word($at);
            $top = $word($at + 2);
            $w = $word($at + 4);
            $h = $word($at + 6);
            if (! $w || ! $h || $left + $w > $width || $top + $h > $height) {
                $this->reject();
            }
            $packed = ord($bytes[$at + 8]);
            $at += 9 + (($packed & 128) ? 3 * (2 ** (($packed & 7) + 1)) : 0);
            if ($at >= $length || ord($bytes[$at]) < 2 || ord($bytes[$at]) > 8) {
                $this->reject();
            }
            $at++;
            $skip();
            $sourcePixels += $w * $h;
            $transparency[] = $transparent;
            $transparent = false;
            $delays[] = $delay;
            $delay = 100;
            if (count($delays) > 1200 || count($delays) * $width * $height > 80000000 || $sourcePixels > 40000000 || array_sum($delays) > 600000) {
                $this->reject();
            }
        }
        if (! $ended || ! $delays) {
            $this->reject();
        }

        return ['width' => $width, 'height' => $height, 'delays' => $delays, 'duration_ms' => array_sum($delays), 'frame_count' => count($delays), 'transparency' => $transparency, 'background' => $background];
    }

    public function decode(string $bytes, string $directory): array
    {
        $info = $this->inspect($bytes);
        abort_unless(class_exists(\Imagick::class), 503, 'La biblioteca necesita Imagick para procesar GIF por fotogramas.');
        $limits = [];
        foreach ([\Imagick::RESOURCETYPE_MEMORY => 67108864, \Imagick::RESOURCETYPE_MAP => 134217728, \Imagick::RESOURCETYPE_DISK => 1073741824, \Imagick::RESOURCETYPE_THREAD => 1] as $resource => $limit) {
            $limits[$resource] = \Imagick::getResourceLimit($resource);
            \Imagick::setResourceLimit($resource, $limits[$resource] > 0 ? min($limit, $limits[$resource]) : $limit);
        }
        $source = $canvas = $restore = $atlas = $best = null;
        $started = microtime(true);
        $bestArea = -1;
        try {
            Storage::disk('local')->put($directory.'/source.gif', $bytes);
            $source = new \Imagick;
            $source->readImage('gif:'.Storage::disk('local')->path($directory.'/source.gif'));
            if ($source->getNumberImages() !== $info['frame_count']) {
                $this->reject();
            }
            $background = sprintf('rgb(%d,%d,%d)', ...$info['background']);
            $canvas = new \Imagick;
            $canvas->newImage($info['width'], $info['height'], new \ImagickPixel($info['transparency'][0] ? 'transparent' : $background), 'png');
            $atlasSize = max(512, 2 ** (int) ceil(log(max($info['width'], $info['height']), 2)));
            $atlas = new \Imagick;
            $atlas->newImage($atlasSize, $atlasSize, new \ImagickPixel('transparent'), 'png');
            $frames = [];
            $elapsed = $number = $atlasIndex = $x = $y = $rowHeight = $usedWidth = $usedHeight = $pixels = 0;
            $previous = null;
            while ($source->getNumberImages() > 0) {
                $source->setIteratorIndex(0);
                $frame = $source->getImage();
                $source->removeImage();
                if (microtime(true) - $started > 18) {
                    throw ValidationException::withMessages(['animation' => 'El GIF requiere demasiado procesamiento. Reduce sus dimensiones o fotogramas.']);
                }
                if ($previous && $previous['dispose'] === 2) {
                    $erase = new \Imagick;
                    $erase->newImage($previous['width'], $previous['height'], new \ImagickPixel($previous['transparent'] ? 'transparent' : $background), 'png');
                    $canvas->compositeImage($erase, \Imagick::COMPOSITE_COPY, $previous['x'], $previous['y']);
                    $erase->clear();
                } elseif ($previous && $previous['dispose'] === 3 && $restore) {
                    $canvas->clear();
                    $canvas = clone $restore;
                }
                $restore?->clear();
                $restore = $frame->getImageDispose() === 3 ? clone $canvas : null;
                $page = $frame->getImagePage();
                $previous = ['dispose' => $frame->getImageDispose(), 'x' => $page['x'], 'y' => $page['y'], 'width' => $frame->getImageWidth(), 'height' => $frame->getImageHeight(), 'transparent' => $info['transparency'][$number]];
                $frame->setImagePage(0, 0, 0, 0);
                $canvas->compositeImage($frame, \Imagick::COMPOSITE_OVER, $page['x'], $page['y']);
                // A black border around extracted alpha fixes trimming even for fully opaque GIFs.
                $alpha = clone $canvas;
                $alpha->setImageAlphaChannel(\Imagick::ALPHACHANNEL_EXTRACT);
                $maximum = max(array_column($alpha->getImageChannelStatistics(), 'maxima'));
                if ($maximum <= 0) {
                    $left = $top = 0;
                    $w = $h = 1;
                } else {
                    $alpha->borderImage(new \ImagickPixel('black'), 1, 1);
                    $alpha->trimImage(0);
                    $bounds = $alpha->getImagePage();
                    $left = max(0, $bounds['x'] - 1);
                    $top = max(0, $bounds['y'] - 1);
                    $w = $alpha->getImageWidth();
                    $h = $alpha->getImageHeight();
                }
                $alpha->clear();
                $tile = clone $canvas;
                $tile->cropImage($w, $h, $left, $top);
                $tile->setImagePage(0, 0, 0, 0);
                if ($x + $w > $atlasSize) {
                    $x = 0;
                    $y += $rowHeight;
                    $rowHeight = 0;
                }
                if ($y + $h > $atlasSize) {
                    $pixels += $usedWidth * $usedHeight;
                    $atlas->cropImage($usedWidth, $usedHeight, 0, 0);
                    $this->writePng($atlas, $directory.'/atlas-'.$atlasIndex++.'.png');
                    $atlas->clear();
                    $atlas->newImage($atlasSize, $atlasSize, new \ImagickPixel('transparent'), 'png');
                    $x = $y = $rowHeight = $usedWidth = $usedHeight = 0;
                }
                $atlas->compositeImage($tile, \Imagick::COMPOSITE_OVER, $x, $y);
                $frames[] = ['atlas' => $atlasIndex, 'x' => $x, 'y' => $y, 'width' => $w, 'height' => $h, 'offset_x' => $left, 'offset_y' => $top, 'start_ms' => $elapsed, 'duration_ms' => $info['delays'][$number]];
                $usedWidth = max($usedWidth, $x + $w);
                $usedHeight = max($usedHeight, $y + $h);
                $x += $w;
                $rowHeight = max($rowHeight, $h);
                $tile->clear();
                if ($w * $h > $bestArea) {
                    $best?->clear();
                    $best = clone $canvas;
                    $bestArea = $w * $h;
                }
                $elapsed += $info['delays'][$number++];
                $frame->clear();
            }
            abort_if($pixels + $usedWidth * $usedHeight > 48000000, 422, 'Los fotogramas superan el presupuesto visual del recurso. Reduce sus dimensiones.');
            $atlas->cropImage($usedWidth, $usedHeight, 0, 0);
            $this->writePng($atlas, $directory.'/atlas-'.$atlasIndex.'.png');
            $best->thumbnailImage(160, 120, true);
            $this->writePng($best, $directory.'/thumbnail.png');

            return array_diff_key($info, ['delays' => true, 'transparency' => true, 'background' => true]) + ['frames' => $frames, 'atlas_count' => $atlasIndex + 1];
        } catch (\ImagickException) {
            throw ValidationException::withMessages(['animation' => 'No se pudo decodificar el GIF. Verifica el archivo o reduce sus dimensiones y fotogramas.']);
        } finally {
            $atlas?->clear();
            $best?->clear();
            $restore?->clear();
            $canvas?->clear();
            $source?->clear();
            foreach ($limits as $resource => $value) {
                \Imagick::setResourceLimit($resource, $value);
            }
        }
    }

    private function writePng(\Imagick $image, string $path): void
    {
        $image->stripImage();
        $image->setImageFormat('png32');
        abort_unless(Storage::disk('local')->put($path, $image->getImageBlob()), 503, 'No se pudo conservar la animación procesada.');
    }
}
