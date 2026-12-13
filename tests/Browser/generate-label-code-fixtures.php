<?php

// Synthetic decoding fixtures generated with the same encoders as the label module.
require dirname(__DIR__, 2).'/vendor/autoload.php';
$encoder = new App\Services\Products\ProductLabelCode;
foreach (['qr', 'code128'] as $kind) {
    $geometry = $encoder->geometry('0523480123', $kind);
    $height = $kind === 'qr' ? $geometry['width'] : 50;
    $path = '';
    foreach ($geometry[$kind === 'qr' ? 'modules' : 'bars'] as $part) {
        $width = $part['width'] ?? 1;
        $path .= 'M'.$part['x'].' '.($part['y'] ?? 0).'h'.$width.'v'.($kind === 'qr' ? 1 : $height).'h'.(-$width).'z';
    }
    $svg = '<svg xmlns="http://www.w3.org/2000/svg" width="'.($geometry['width'] * 5).'" height="'.($height * 5).'" viewBox="0 0 '.$geometry['width'].' '.$height.'"><rect width="100%" height="100%" fill="white"/><path d="'.$path.'" fill="black"/></svg>';
    file_put_contents(dirname(__DIR__).'/Fixtures/barcodes/'.$kind.'-0523480123.svg', $svg);
}
