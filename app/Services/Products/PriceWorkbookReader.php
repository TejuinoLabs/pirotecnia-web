<?php

namespace App\Services\Products;

use App\Services\Commercial\Fixed;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use PhpOffice\PhpSpreadsheet\Cell\Cell;
use PhpOffice\PhpSpreadsheet\Reader\IReadFilter;
use PhpOffice\PhpSpreadsheet\Reader\Xlsx;
use PhpOffice\PhpSpreadsheet\RichText\RichText;
use ZipArchive;

/** Read values and a restricted same-row multiplication; never run Excel's formula engine. */
class PriceWorkbookReader
{
    public const COLUMNS = ['wholesale' => 'E', 'credit' => 'F', 'medium' => 'G', 'public' => 'H'];

    public function read(string $path, ?string $costColumn = null): array
    {
        $zip = new ZipArchive;
        $this->require($zip->open($path) === true, 'El archivo debe ser un Excel .xlsx válido.');
        try {
            $bytes = 0;
            $this->require($zip->numFiles <= 2000, 'El Excel contiene demasiados componentes.');
            for ($i = 0; $i < $zip->numFiles; $i++) {
                $entry = $zip->statIndex($i);
                $bytes += $entry['size'];
                $this->require($entry['size'] <= 16000000 && $bytes <= 32000000, 'El contenido descomprimido del Excel excede el límite.');
            }
        } finally {
            $zip->close();
        }
        $reader = new Xlsx;
        $reader->setReadDataOnly(true);
        $reader->setReadEmptyCells(false);
        $reader->setReadFilter(new class implements IReadFilter
        {
            public function readCell($columnAddress, $row, $worksheetName = ''): bool
            {
                return $row <= 2001 && in_array($columnAddress, ['A', 'B', 'C', 'D', 'E', 'F', 'G', 'H', 'I'], true);
            }
        });
        try {
            $info = $reader->listWorksheetInfo($path);
            $this->require(count($info) > 0 && count($info) <= 20, 'El Excel no contiene una hoja válida.');
            $sheetName = $info[0]['worksheetName'];
            $this->require($info[0]['totalRows'] <= 2000, 'Se admiten hasta 2,000 filas en la primera hoja.');
            $reader->setLoadSheetsOnly([$sheetName]);
            $book = $reader->load($path);
        } catch (ValidationException $e) {
            throw $e;
        } catch (\Throwable $e) {
            throw ValidationException::withMessages(['file' => 'No se pudo leer el Excel. Guarda una copia en formato .xlsx y vuelve a cargarla.']);
        }
        try {
            $sheet = $book->getSheet(0);
            if (Str::upper(trim((string) $sheet->getCell('D1')->getValue())) === 'EXISTENCIA') {
                return app(PolvorinWorkbookReader::class)->read($sheet, $info[0]['totalRows'], $costColumn);
            }
            foreach (['C' => ['precio por pieza', 'precio nosotros', 'costo de compra'], 'E' => ['precio mayorista', 'precio mayoreo'], 'F' => ['precio mayoreo credito', 'precio mayorista credito'], 'G' => ['precio medio mayoreo', 'precio medio mayorista'], 'H' => ['precio publico']] as $column => $headers) {
                $header = Str::ascii(mb_strtolower(preg_replace('/\s+/u', ' ', trim((string) $sheet->getCell($column.'1')->getValue()))));
                $this->require(in_array($header, $headers, true), 'Revisa el encabezado de la columna '.$column.'. Usa el formato de Lista de Precios y Existencias.');
            }
            $rows = [];
            $errors = [];
            $skipped = 0;
            for ($number = 2; $number <= $info[0]['totalRows']; $number++) {
                $nameValue = $sheet->getCell('A'.$number)->getValue();
                $name = trim($nameValue instanceof RichText ? $nameValue->getPlainText() : (string) $nameValue);
                $costValue = $sheet->getCell('C'.$number)->getValue();
                if ($name === '' && $costValue === null) {
                    $skipped++;

                    continue; // Empty, subtotal or continuation of merged cells; never inherit identity.
                }
                if ($costValue === null) {
                    $hasLiteralPrice = false;
                    foreach (self::COLUMNS as $column) {
                        $cell = $sheet->getCell($column.$number);
                        $hasLiteralPrice = $hasLiteralPrice || (! $cell->isFormula() && $cell->getValue() !== null && $cell->getValue() !== '');
                    }
                    if (! $hasLiteralPrice) {
                        $skipped++;

                        continue; // Section heading without a cost or a literal tariff.
                    }
                }
                try {
                    $this->require($name !== '' && mb_strlen($name) <= 500, 'Captura un nombre de producto de hasta 500 caracteres.');
                    $this->require(! $sheet->getCell('C'.$number)->isFormula(), 'El costo de compra debe ser un importe, no una fórmula.');
                    $cost = $this->amount($costValue);
                    $prices = [];
                    foreach (self::COLUMNS as $key => $column) {
                        $prices[$key] = $this->price($sheet->getCell($column.$number), $cost, $number);
                    }
                    $rows[] = ['row' => $number, 'name' => $name, 'cost' => Fixed::money($cost), 'prices' => $prices];
                } catch (ValidationException $e) {
                    $errors[] = ['row' => $number, 'message' => $e->validator->errors()->first()];
                }
            }
            $this->require(count($rows) <= 500, 'Se admiten hasta 500 artículos por archivo.');
            $this->require(count($rows) + count($errors) > 0, 'No se encontraron artículos con costo y precios.');

            return ['sheet' => $sheetName, 'rows' => $rows, 'errors' => $errors, 'skipped' => $skipped];
        } finally {
            $book->disconnectWorksheets();
        }
    }

    private function price(Cell $cell, int $cost, int $row): ?string
    {
        $value = $cell->getValue();
        if ($value === null || $value === '') {
            return null;
        }
        if ($cell->isFormula()) {
            $this->require((bool) preg_match('/^=\$?C\$?(\d+)\s*\*\s*(\d{1,3}(?:\.\d{1,4})?)$/iD', trim($value), $match) && (int) $match[1] === $row, 'La fórmula de '.$cell->getCoordinate().' debe multiplicar el costo C'.$row.' por un número. Convierte otras fórmulas a valores.');
            $factor = Fixed::parse($match[2], 4);
            $price = intdiv($cost * $factor + 5000, 10000);
            $this->require($price > 0 && $price <= 99999999999, 'La tarifa calculada debe ser positiva y estar dentro del límite.');

            return Fixed::money($price);
        }

        return Fixed::money($this->amount($value));
    }

    private function amount(mixed $value): int
    {
        $text = is_numeric($value) ? (string) $value : '';
        $this->require((bool) preg_match('/^\d{1,9}(?:\.\d{1,2})?$/D', $text), 'Captura importes positivos con hasta dos decimales, sin símbolos ni separadores.');
        $amount = Fixed::parse($text);
        $this->require($amount > 0, 'Un importe en cero necesita revisión; no se importa como precio gratuito.');

        return $amount;
    }

    private function require(bool $condition, string $message): void
    {
        if (! $condition) {
            throw ValidationException::withMessages(['file' => $message]);
        }
    }
}
