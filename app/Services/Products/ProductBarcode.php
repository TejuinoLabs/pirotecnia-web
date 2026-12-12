<?php

namespace App\Services\Products;

/** Code 39, without optional Mod43. Standard narrow/wide alphabet; no external service. */
class ProductBarcode
{
    // Standard symbol patterns, also documented by ZXing Code39Reader (Apache-2.0).
    private const ALPHABET = '0123456789ABCDEFGHIJKLMNOPQRSTUVWXYZ-. $/+%';

    private const PATTERNS = [0x034, 0x121, 0x061, 0x160, 0x031, 0x130, 0x070, 0x025, 0x124, 0x064, 0x109, 0x049, 0x148, 0x019, 0x118, 0x058, 0x00D, 0x10C, 0x04C, 0x01C, 0x103, 0x043, 0x142, 0x013, 0x112, 0x052, 0x007, 0x106, 0x046, 0x016, 0x181, 0x0C1, 0x1C0, 0x091, 0x190, 0x0D0, 0x085, 0x184, 0x0C4, 0x0A8, 0x0A2, 0x08A, 0x02A];

    public function geometry(string $value): ?array
    {
        if (! preg_match('~^[0-9A-Z .$/+%\\-]{1,30}$~D', $value)) {
            return null;
        }
        $x = 10;
        $bars = [];
        foreach (str_split('*'.$value.'*') as $char) {
            $pattern = $char === '*' ? 0x094 : self::PATTERNS[strpos(self::ALPHABET, $char)];
            for ($i = 0; $i < 9; $i++) {
                $width = ($pattern & (1 << (8 - $i))) ? 3 : 1;
                if ($i % 2 === 0) {
                    $bars[] = ['x' => $x, 'width' => $width];
                }
                $x += $width;
            }
            $x++;
        }

        return ['width' => $x + 9, 'bars' => $bars, 'quiet_modules' => 10];
    }

    public function svg(string $value): ?string
    {
        $geometry = $this->geometry($value);
        if (! $geometry) {
            return null;
        }
        $bars = '';
        foreach ($geometry['bars'] as $bar) {
            $bars .= '<rect x="'.$bar['x'].'" y="0" width="'.$bar['width'].'" height="50"/>';
        }
        $width = $geometry['width'];

        return '<svg xmlns="http://www.w3.org/2000/svg" role="img" aria-label="Código de barras" viewBox="0 0 '.$width.' 50" width="'.($width * .3).'mm" height="15mm"><rect width="100%" height="100%" fill="white"/><g fill="black">'.$bars.'</g></svg>';
    }
}
