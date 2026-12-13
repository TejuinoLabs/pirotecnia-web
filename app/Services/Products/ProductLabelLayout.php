<?php

namespace App\Services\Products;

use Illuminate\Support\Facades\Validator;
use Illuminate\Validation\ValidationException;

/** All output coordinates are in millimetres; the browser and PDF share these calculations. */
class ProductLabelLayout
{
    public const DEFAULTS = [
        'paper' => 'letter', 'orientation' => 'portrait', 'paper_width' => 215.9, 'paper_height' => 279.4,
        'margin_top' => 6, 'margin_bottom' => 6, 'margin_left' => 6, 'margin_right' => 6,
        'label_width' => 40, 'label_height' => 15, 'gap_x' => 3, 'gap_y' => 2,
        'barcode_height' => 8, 'barcode_max_width' => 0, 'module_mm' => .254,
        'identification_font' => 7, 'reference_font' => 7, 'copies' => 1,
        'format' => 'code39', 'qr_size' => 20, 'dpi' => 300, 'show_product' => true, 'show_presentation' => true,
        'mode' => 'external', 'cut_lines' => true, 'human_readable' => true,
    ];

    public const RANGES = [
        'qr_size' => [5, 290], 'paper_width' => [20, 500], 'paper_height' => [10, 1000], 'margin_top' => [0, 100], 'margin_bottom' => [0, 100], 'margin_left' => [0, 100], 'margin_right' => [0, 100],
        'label_width' => [10, 450], 'label_height' => [8, 300], 'gap_x' => [0, 50], 'gap_y' => [0, 50], 'barcode_height' => [5, 200], 'barcode_max_width' => [0, 450], 'module_mm' => [.25, 1], 'identification_font' => [5, 14], 'reference_font' => [5, 14],
    ];

    public const LABELS = ['format' => 'Formato del código', 'qr_size' => 'Tamaño QR incluida zona libre (mm)', 'dpi' => 'Resolución de impresora (DPI)', 'show_product' => 'Mostrar producto', 'show_presentation' => 'Mostrar presentación', 'paper' => 'Papel', 'orientation' => 'Orientación', 'mode' => 'Ubicación de la identificación', 'paper_width' => 'Ancho del papel (mm)', 'paper_height' => 'Alto o paso del papel (mm)', 'margin_top' => 'Margen superior (mm)', 'margin_bottom' => 'Margen inferior (mm)', 'margin_left' => 'Margen izquierdo (mm)', 'margin_right' => 'Margen derecho (mm)', 'label_width' => 'Ancho de etiqueta (mm)', 'label_height' => 'Alto de etiqueta (mm)', 'gap_x' => 'Separación horizontal (mm)', 'gap_y' => 'Separación vertical (mm)', 'barcode_height' => 'Altura de barras (mm)', 'barcode_max_width' => 'Ancho máximo del código (mm)', 'module_mm' => 'Barra estrecha (mm)', 'identification_font' => 'Fuente de identificación (pt)', 'reference_font' => 'Fuente del código (pt)', 'copies' => 'Copias por presentación', 'cut_lines' => 'Líneas de corte', 'human_readable' => 'Valor legible del código'];

    public function schema(): array
    {
        return ['ranges' => self::RANGES, 'labels' => self::LABELS];
    }

    public function configuration(array $input): array
    {
        $rules = ['format' => ['in:code39,code128,qr,both'], 'dpi' => ['in:203,300,600'], 'show_product' => ['boolean'], 'show_presentation' => ['boolean'], 'paper' => ['in:letter,a4,custom,roll'], 'orientation' => ['in:portrait,landscape'], 'mode' => ['in:external,internal,barcode'], 'cut_lines' => ['boolean'], 'human_readable' => ['boolean'], 'copies' => ['integer', 'between:1,500']];
        foreach (self::RANGES as $key => [$min,$max]) {
            $rules[$key] = ['numeric', 'between:'.$min.','.$max];
        }
        $config = array_replace(self::DEFAULTS, Validator::make($input, $rules, [
            'format.in' => 'Formato: selecciona Code 39, Code 128, QR o ambos.', 'dpi.in' => 'Resolución: selecciona 203, 300 o 600 DPI.',
            'numeric' => 'El campo :attribute debe ser un número.', 'between.numeric' => 'El campo :attribute debe estar entre :min y :max.', 'integer' => 'El campo :attribute debe ser un número entero.', 'boolean' => 'El campo :attribute solo admite activado o desactivado.',
            'paper.in' => 'Papel: selecciona Carta, A4, Personalizado o Rollo térmico.', 'orientation.in' => 'Orientación: selecciona Vertical u Horizontal.', 'mode.in' => 'Identificación: selecciona Exterior, Interior o Solo código de barras.',
        ], self::LABELS)->validate());
        foreach ($config as $key => $value) {
            if (is_numeric($value)) {
                $config[$key] = (float) $value;
            }
        }
        $config['cut_lines'] = (bool) $config['cut_lines'];
        $config['human_readable'] = (bool) $config['human_readable'];
        $config['show_product'] = (bool) $config['show_product'];
        $config['show_presentation'] = (bool) $config['show_presentation'];
        $config['dpi'] = (int) $config['dpi'];
        $config['copies'] = (int) $config['copies'];
        $this->grid($config, 0, 0);

        return $config;
    }

    public function grid(array $config, float $guideHeight, int $total): array
    {
        [$width,$height] = match ($config['paper']) {
            'letter' => [215.9, 279.4], 'a4' => [210, 297], default => [$config['paper_width'], $config['paper_height']],
        };
        if ($config['orientation'] === 'landscape') {
            [$width,$height] = [$height, $width];
        }
        $availableWidth = $width - $config['margin_left'] - $config['margin_right'];
        $availableHeight = $height - $config['margin_top'] - $config['margin_bottom'];
        $cellHeight = $config['label_height'] + ($config['mode'] === 'external' ? $guideHeight : 0);
        $columns = (int) floor(($availableWidth + $config['gap_x'] + .000001) / ($config['label_width'] + $config['gap_x']));
        $rows = (int) floor(($availableHeight + $config['gap_y'] + .000001) / ($cellHeight + $config['gap_y']));
        if ($columns < 1 || $rows < 1) {
            $errors = [];
            if ($columns < 1) {
                $message = 'Combinación incompatible: el ancho de etiqueta ('.$config['label_width'].' mm) no cabe en los '.round($availableWidth, 2).' mm disponibles. Revisa papel, orientación y márgenes laterales.';
                foreach (['label_width', 'paper', 'orientation', 'margin_left', 'margin_right'] as $field) {
                    $errors['configuration.'.$field] = $message;
                }
            }
            if ($rows < 1) {
                $message = 'Combinación incompatible: la etiqueta y su guía necesitan '.round($cellHeight, 2).' mm de alto, pero hay '.round($availableHeight, 2).' mm disponibles. Revisa alto del papel y márgenes superior e inferior.';
                foreach (['label_height', 'paper', 'orientation', 'margin_top', 'margin_bottom'] as $field) {
                    $errors['configuration.'.$field] = $message;
                }
            }
            throw ValidationException::withMessages($errors);
        }
        $capacity = $columns * $rows;
        $pages = $total ? (int) ceil($total / $capacity) : 0;
        if ($pages > 500) {
            throw ValidationException::withMessages(['items' => 'El documento excede 500 páginas. Divide la cola en lotes más pequeños.']);
        }
        $usedWidth = $columns * $config['label_width'] + ($columns - 1) * $config['gap_x'];
        $usedHeight = $rows * $cellHeight + ($rows - 1) * $config['gap_y'];

        return ['paper_width' => $width, 'paper_height' => $height, 'available_width' => $availableWidth, 'available_height' => $availableHeight, 'columns' => $columns, 'rows' => $rows, 'guide_height' => $guideHeight, 'cell_height' => $cellHeight, 'labels_per_page' => $capacity, 'pages' => $pages, 'total_labels' => $total, 'unused_width' => $availableWidth - $usedWidth, 'unused_height' => $availableHeight - $usedHeight, 'unused_area_mm2' => max(0, $availableWidth * $availableHeight * $pages - $total * $config['label_width'] * $cellHeight)];
    }

    public function position(array $config, array $grid, int $index): array
    {
        $within = $index % $grid['labels_per_page'];

        return ['page' => (int) floor($index / $grid['labels_per_page']), 'x' => $config['margin_left'] + ($within % $grid['columns']) * ($config['label_width'] + $config['gap_x']), 'y' => $config['margin_top'] + (intdiv($within, $grid['columns'])) * ($grid['cell_height'] + $config['gap_y'])];
    }

    public function presets(): array
    {
        return [
            ...array_map(fn ($size) => ['id' => 'qr-'.$size, 'name' => 'QR '.(['10' => 'micro', '15' => 'pequeño', '20' => 'estándar', '25' => 'grande', '30' => 'extra grande'][(string) $size]).' · '.$size.' × '.$size.' mm', 'configuration' => array_replace(self::DEFAULTS, ['format' => 'qr', 'label_width' => $size, 'label_height' => $size, 'qr_size' => $size, 'mode' => 'barcode', 'cut_lines' => false, 'human_readable' => false, 'show_product' => false, 'show_presentation' => false])], [10, 15, 20, 25, 30]),
            ['id' => 'compact', 'name' => 'Código compacto', 'configuration' => self::DEFAULTS],
            ['id' => 'standard', 'name' => 'Código estándar', 'configuration' => array_replace(self::DEFAULTS, ['label_width' => 55, 'label_height' => 20, 'barcode_height' => 10])],
            ['id' => 'large', 'name' => 'Código grande', 'configuration' => array_replace(self::DEFAULTS, ['label_width' => 80, 'label_height' => 30, 'barcode_height' => 15, 'module_mm' => .3, 'reference_font' => 9])],
            ['id' => 'thermal', 'name' => 'Etiqueta térmica', 'configuration' => array_replace(self::DEFAULTS, ['paper' => 'roll', 'paper_width' => 58, 'paper_height' => 25, 'label_width' => 50, 'label_height' => 25, 'margin_left' => 4, 'margin_right' => 4, 'margin_top' => 0, 'margin_bottom' => 0, 'gap_x' => 0, 'gap_y' => 0, 'mode' => 'barcode', 'cut_lines' => false, 'barcode_height' => 12])],
            ['id' => 'custom', 'name' => 'Diseño personalizado', 'configuration' => array_replace(self::DEFAULTS, ['paper' => 'custom'])],
        ];
    }
}
