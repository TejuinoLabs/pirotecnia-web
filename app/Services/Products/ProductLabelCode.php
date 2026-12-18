<?php

namespace App\Services\Products;

use BaconQrCode\Common\ErrorCorrectionLevel;
use BaconQrCode\Encoder\Encoder;
use Picqer\Barcode\Types\TypeCode128;

/** Encodes existing strings only; all geometry includes the required quiet zone. */
class ProductLabelCode
{
    public function geometry(string $value, string $format, int $maximumLength = 255): ?array
    {
        if ($format === 'code39') {
            return app(ProductBarcode::class)->geometry($value);
        }
        if ($value === '' || strlen($value) > $maximumLength || preg_match('/[\x00-\x1F\x7F]/', $value)) {
            return null;
        }
        if ($format === 'qr') {
            $qr = Encoder::encode($value, ErrorCorrectionLevel::M(), 'UTF-8');
            $matrix = $qr->getMatrix();
            $modules = [];
            for ($y = 0; $y < $matrix->getHeight(); $y++) {
                for ($x = 0; $x < $matrix->getWidth(); $x++) {
                    if ($matrix->get($x, $y) === 1) {
                        $modules[] = ['x' => $x + 4, 'y' => $y + 4];
                    }
                }
            }

            return ['width' => $matrix->getWidth() + 8, 'quiet_modules' => 4, 'version' => $qr->getVersion()->getVersionNumber(), 'ecc' => 'M', 'modules' => $modules];
        }
        if ($format !== 'code128' || preg_match('/[^\x20-\x7E]/', $value)) {
            return null;
        }
        $barcode = (new TypeCode128)->getBarcode($value);
        $x = 10;
        $bars = [];
        foreach ($barcode->getBars() as $bar) {
            if ($bar->isBar()) {
                $bars[] = ['x' => $x, 'width' => $bar->getWidth()];
            }
            $x += $bar->getWidth();
        }

        return ['width' => $x + 10, 'quiet_modules' => 10, 'bars' => $bars];
    }
}
