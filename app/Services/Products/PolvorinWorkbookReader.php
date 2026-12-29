<?php

namespace App\Services\Products;

use App\Services\Commercial\Fixed;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Worksheet\Worksheet;

/** Import the saved snapshot; never execute formulas or replay historical movements. */
class PolvorinWorkbookReader
{
    public function read(Worksheet $sheet, int $lastRow, ?string $costColumn): array
    {
        $this->check(in_array($costColumn, ['B', 'C'], true), 'Selecciona qué columna del control de polvorín se usará como costo: B (distribuidor) o C (PRECIO).');
        foreach (['A' => 'producto', 'C' => 'precio', 'D' => 'existencia', 'F' => 'menudeo', 'G' => 'm mayoereo', 'H' => 'precios mayoreo', 'I' => 'precio especial'] as $column => $header) {
            $value = Str::ascii(mb_strtolower(trim((string) $sheet->getCell($column.'1')->getValue())));
            $this->check(preg_replace('/\s+/u', ' ', $value) === $header, 'Revisa el encabezado de la columna '.$column.' del control de polvorín.');
        }
        $rows = $errors = [];
        $skipped = 0;
        for ($number = 2; $number <= $lastRow; $number++) {
            $name = trim((string) $sheet->getCell('A'.$number)->getValue());
            $hasData = false;
            foreach (['B', 'C', 'D', 'F', 'G', 'H', 'I'] as $column) {
                $hasData = $hasData || $sheet->getCell($column.$number)->getValue() !== null;
            }
            if (! $hasData) {
                $skipped++;

                continue;
            }
            try {
                $this->check($name !== '' && mb_strlen($name) <= 255, 'Captura un nombre de producto de hasta 255 caracteres.');
                $values = [];
                foreach (['cost' => $costColumn, 'stock' => 'D', 'public' => 'F', 'medium' => 'G', 'wholesale' => 'H', 'credit' => 'I'] as $key => $column) {
                    $cell = $sheet->getCell($column.$number);
                    $value = $cell->isFormula() ? $cell->getOldCalculatedValue() : $cell->getValue();
                    $this->check(! $cell->isFormula() || ($value !== null && $value !== ''), 'La fórmula de '.$cell->getCoordinate().' no tiene un resultado guardado. Recalcula y guarda el Excel antes de cargarlo.');
                    if ($value === null || $value === '') {
                        $values[$key] = null;

                        continue;
                    }
                    $precision = $key === 'stock' ? 3 : 2;
                    $this->check(is_numeric($value) && preg_match('/^\d{1,9}(?:\.\d{1,'.$precision.'})?$/D', (string) $value), 'Valor inválido en '.$cell->getCoordinate().': usa números no negativos con hasta '.$precision.' decimales.');
                    $amount = Fixed::parse((string) $value, $precision);
                    $this->check($key === 'stock' || $amount > 0, 'Un costo o precio en cero necesita revisión en '.$cell->getCoordinate().'.');
                    $values[$key] = $key === 'stock' ? number_format($amount / 1000, 3, '.', '') : Fixed::money($amount);
                }
                $rows[] = ['row' => $number, 'name' => $name, 'cost' => $values['cost'], 'stock' => $values['stock'],
                    'prices' => array_intersect_key($values, array_flip(['public', 'medium', 'wholesale', 'credit']))];
            } catch (ValidationException $e) {
                $errors[] = ['row' => $number, 'message' => $e->validator->errors()->first()];
            }
        }
        $this->check(count($rows) <= 500, 'Se admiten hasta 500 artículos por archivo.');
        $this->check(count($rows) + count($errors) > 0, 'No se encontraron productos en el control de polvorín.');

        return ['sheet' => $sheet->getTitle(), 'format' => 'polvorin', 'cost_column' => $costColumn, 'rows' => $rows, 'errors' => $errors, 'skipped' => $skipped,
            'labels' => ['public' => 'Menudeo (F)', 'medium' => 'Medio mayoreo (G)', 'credit' => 'Especial (I)', 'wholesale' => 'Mayoreo (H)']];
    }

    private function check(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['file' => $message]);
        }
    }
}
