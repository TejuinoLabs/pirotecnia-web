<?php

namespace App\Services\Products;

use Dompdf\Dompdf;
use Illuminate\Validation\ValidationException;

/** A single vector drawing stream is consumed by SVG preview and native PDF canvas. */
class ProductLabelRenderer
{
    private const PT = 72 / 25.4;

    public function commands(array $plan, int $page): array
    {
        $config = $plan['configuration'];
        $commands = [];
        $text = function (float $x, float $y, string $value, float $size) use (&$commands) {
            $commands[] = ['kind' => 'text', 'x' => $x, 'y' => $y, 'text' => $value, 'size' => $size];
        };
        foreach ($plan['cells'] as $cell) {
            if ($cell['page'] !== $page) {
                continue;
            }
            $row = $cell['row'];
            $x = $cell['x'];
            $y = $cell['y'];
            $physicalY = $y + ($config['mode'] === 'external' ? $plan['layout']['guide_height'] : 0);
            if ($config['mode'] === 'external') {
                foreach ($row['guide'] as $line => $value) {
                    $text($x + .75, $y + $line * $config['identification_font'] / self::PT * 1.2, $value, $config['identification_font']);
                }
            }
            if ($config['cut_lines'] && ($row['format'] !== 'qr' || ($config['label_width'] - $config['qr_size'] >= .3 && $config['label_height'] - $config['qr_size'] >= .3))) {
                $commands[] = ['kind' => 'border', 'x' => $x, 'y' => $physicalY, 'width' => $config['label_width'], 'height' => $config['label_height']];
            }
            if (collect($row['issues'])->contains('severity', 'error')) {
                $text($x + 1, $physicalY + 1, 'Revisar código / dimensiones', 5);

                continue;
            }
            if ($row['format'] === 'qr') {
                $inside = $config['mode'] === 'internal' && count($row['guide']) ? count($row['guide']) * $config['identification_font'] / self::PT * 1.2 + .8 : 0;
                $reference = $config['human_readable'] ? $config['reference_font'] / self::PT * 1.2 + .5 : 0;
                $top = $physicalY + ($config['label_height'] - $config['qr_size'] - $inside - $reference) / 2;
                if ($config['mode'] === 'internal') {
                    foreach ($row['guide'] as $line => $value) {
                        $text($x + .75, $top + $line * $config['identification_font'] / self::PT * 1.2, $value, $config['identification_font']);
                    }
                }
                $unit = $config['qr_size'] / $row['geometry']['width'];
                $left = $x + ($config['label_width'] - $config['qr_size']) / 2;
                $rectangles = [];
                foreach ($row['geometry']['modules'] as $module) {
                    $rectangles[] = ['x' => $left + $module['x'] * $unit, 'y' => $top + $inside + $module['y'] * $unit, 'width' => $unit, 'height' => $unit];
                }
                // Paint the matrix once: individually antialiased squares create white seams in PDF.
                $commands[] = ['kind' => 'qr', 'x' => $left, 'y' => $top + $inside, 'rectangles' => $rectangles];
                if ($config['human_readable']) {
                    $text($x + ($config['label_width'] - app(ProductLabelService::class)->width($row['code'], $config['reference_font'])) / 2, $top + $inside + $config['qr_size'] + .5, $row['code'], $config['reference_font']);
                }

                continue;
            }
            $inside = $config['mode'] === 'internal' && count($row['guide']) ? count($row['guide']) * $config['identification_font'] / self::PT * 1.2 + .8 : 0;
            $reference = $config['human_readable'] ? $config['reference_font'] / self::PT * 1.2 + .5 : 0;
            $top = $physicalY + max(.75, ($config['label_height'] - $config['barcode_height'] - $inside - $reference) / 2);
            if ($config['mode'] === 'internal') {
                foreach ($row['guide'] as $line => $value) {
                    $text($x + .75, $top + $line * $config['identification_font'] / self::PT * 1.2, $value, $config['identification_font']);
                }
            }
            $barcodeX = $x + ($config['label_width'] - $row['barcode_width']) / 2;
            foreach ($row['geometry']['bars'] as $bar) {
                $commands[] = ['kind' => 'bar', 'x' => $barcodeX + $bar['x'] * $config['module_mm'], 'y' => $top + $inside, 'width' => $bar['width'] * $config['module_mm'], 'height' => $config['barcode_height']];
            }
            if ($config['human_readable']) {
                $text($x + ($config['label_width'] - app(ProductLabelService::class)->width($row['code'], $config['reference_font'])) / 2, $top + $inside + $config['barcode_height'] + .5, $row['code'], $config['reference_font']);
            }
        }

        return $commands;
    }

    public function svg(array $plan, int $page): string
    {
        $width = $plan['layout']['paper_width'];
        $height = $plan['layout']['paper_height'];
        $svg = '<svg xmlns="http://www.w3.org/2000/svg" role="img" aria-label="Página '.($page + 1).' de etiquetas" width="'.$width.'mm" height="'.$height.'mm" viewBox="0 0 '.$width.' '.$height.'"><rect width="100%" height="100%" fill="white"/>';
        $dompdf = new Dompdf;
        $metrics = $dompdf->getFontMetrics();
        $font = $metrics->getFont('DejaVu Sans');
        foreach ($this->commands($plan, $page) as $draw) {
            if ($draw['kind'] === 'qr') {
                $path = '';
                foreach ($draw['rectangles'] as $rect) {
                    $path .= 'M'.$rect['x'].' '.$rect['y'].'h'.$rect['width'].'v'.$rect['height'].'h'.(-$rect['width']).'z';
                }
                $svg .= '<path d="'.$path.'" fill="black"/>';
            } elseif ($draw['kind'] === 'text') {
                $baseline = $draw['y'] + $metrics->getFontHeight($font, $draw['size']) / $dompdf->getOptions()->getFontHeightRatio() / self::PT;
                $svg .= '<text x="'.$draw['x'].'" y="'.$baseline.'" font-family="PSRLabel, DejaVu Sans, sans-serif" font-size="'.($draw['size'] / self::PT).'" fill="black">'.htmlspecialchars($draw['text'], ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8').'</text>';
            } else {
                $svg .= '<rect x="'.$draw['x'].'" y="'.$draw['y'].'" width="'.$draw['width'].'" height="'.$draw['height'].'" '.($draw['kind'] === 'border' ? 'fill="none" stroke="black" stroke-width="0.15" stroke-dasharray="0.8 0.8"' : 'fill="black"').'/>';
            }
        }

        return $svg.'</svg>';
    }

    public function pdf(array $plan): string
    {
        $this->assertPrintable($plan);
        $pdf = new Dompdf;
        $pdf->getOptions()->setPdfBackend('CPDF');
        $pdf->getOptions()->setIsRemoteEnabled(false);
        $pdf->getOptions()->setIsPhpEnabled(false);
        $pdf->setPaper([0, 0, $plan['layout']['paper_width'] * self::PT, $plan['layout']['paper_height'] * self::PT]);
        $pdf->loadHtml('<!doctype html><html><head><meta charset="utf-8"><style>@page{margin:0}body{margin:0}.page{page-break-after:always}</style></head><body>'.str_repeat('<div class="page"></div>', $plan['layout']['pages'] - 1).'<div></div></body></html>');
        $pdf->render();
        $pdf->getCanvas()->page_script(function ($number, $count, $canvas, $metrics) use ($plan) {
            $font = $metrics->getFont('DejaVu Sans');
            foreach ($this->commands($plan, $number - 1) as $draw) {
                $x = $draw['x'] * self::PT;
                $y = $draw['y'] * self::PT;
                if ($draw['kind'] === 'qr') {
                    $cpdf = $canvas->get_cpdf();
                    $cpdf->setColor([0, 0, 0]);
                    foreach ($draw['rectangles'] as $rect) {
                        $cpdf->rect($rect['x'] * self::PT, $canvas->get_height() - ($rect['y'] + $rect['height']) * self::PT, $rect['width'] * self::PT, $rect['height'] * self::PT);
                    }
                    $cpdf->fill();
                } elseif ($draw['kind'] === 'text') {
                    $canvas->text($x, $y, $draw['text'], $font, $draw['size'], [0, 0, 0]);
                } elseif ($draw['kind'] === 'border') {
                    $canvas->rectangle($x, $y, $draw['width'] * self::PT, $draw['height'] * self::PT, [0, 0, 0], .15 * self::PT, [.8 * self::PT, .8 * self::PT]);
                } else {
                    $canvas->filled_rectangle($x, $y, $draw['width'] * self::PT, $draw['height'] * self::PT, [0, 0, 0]);
                }
            }
        });

        return $pdf->output();
    }

    public function assertPrintable(array $plan): void
    {
        if (! $plan['printable']) {
            throw ValidationException::withMessages(['items' => collect($plan['issues'])->where('severity', 'error')->pluck('message')->unique()->values()->all()]);
        }
    }
}
