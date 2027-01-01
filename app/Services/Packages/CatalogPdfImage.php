<?php

namespace App\Services\Packages;

use Smalot\PdfParser\Document;
use Smalot\PdfParser\XObject\Image;

/** Decode bounded embedded artwork, without rendering PDF code or fetching resources. */
final class CatalogPdfImage
{
    public function extract(Document $document): ?string
    {
        $images = array_values($document->getObjectsByType('XObject', 'Image'));
        usort($images, fn ($a, $b) => (int) $a->getHeader()->get('Width')->getContent() * (int) $a->getHeader()->get('Height')->getContent() <=> (int) $b->getHeader()->get('Width')->getContent() * (int) $b->getHeader()->get('Height')->getContent());
        foreach ($images as $image) {
            $details = $image->getDetails();
            $width = (int) ($details['Width'] ?? 0);
            $height = (int) ($details['Height'] ?? 0);
            if ($width < 100 || $height < 100 || $width * $height > 2500000) {
                continue;
            }
            $bytes = $image->getContent();
            if (str_starts_with($bytes, "\xff\xd8") || str_starts_with($bytes, "\x89PNG")) {
                $size = @getimagesizefromstring($bytes);
                if ($size && $size[0] * $size[1] <= 2500000) {
                    return $bytes;
                }
            }
            if (($details['BitsPerComponent'] ?? 0) != 8 || strlen($bytes) !== $width * $height * 3) {
                continue;
            }
            $mask = $image->getHeader()->get('SMask');
            $alpha = $mask instanceof Image ? $mask->getContent() : null;
            if ($alpha !== null && strlen($alpha) !== $width * $height) {
                continue;
            }
            $raw = '';
            for ($y = 0; $y < $height; $y++) {
                $raw .= "\0";
                if ($alpha === null) {
                    $raw .= substr($bytes, $y * $width * 3, $width * 3);

                    continue;
                }
                for ($x = 0; $x < $width; $x++) {
                    $offset = $y * $width + $x;
                    $raw .= substr($bytes, $offset * 3, 3).$alpha[$offset];
                }
            }

            return "\x89PNG\r\n\x1a\n".$this->chunk('IHDR', pack('NNCCCCC', $width, $height, 8, $alpha === null ? 2 : 6, 0, 0, 0)).$this->chunk('IDAT', gzcompress($raw)).$this->chunk('IEND', '');
        }

        return null;
    }

    private function chunk(string $type, string $data): string
    {
        return pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
    }
}
