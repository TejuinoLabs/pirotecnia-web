<?php

namespace App\Services\Products;

use Illuminate\Validation\ValidationException;

/** UTF-8 interchange supplied by the operator. No field is evaluated as code or a formula. */
class ProductCsvFormat
{
    public const STORE = 'Pirotecnia San Rafael';

    public const HEADERS = ['Handle', 'REF', 'Nombre', 'Categoria', 'Descripción', 'Vendido por peso', 'Opción 1 nombre', 'Opción 1 valor', 'Opción 2 nombre', 'Opción 2 valor', 'Opción 3 nombre', 'Opción 3 valor', 'Coste', 'Codigo de barras', 'REF del componente', 'Cantidad del componente', 'Seguir el Inventario', 'Disponibles para la venta [Pirotecnia San Rafael]', 'Precio [Pirotecnia San Rafael]', 'En inventario [Pirotecnia San Rafael]', 'Existencias bajas [Pirotecnia San Rafael]'];

    public function parse(string $path): array
    {
        $file = fopen($path, 'rb');
        if (! $file) {
            throw ValidationException::withMessages(['file' => 'No se pudo leer el archivo.']);
        }
        try {
            $first = fgets($file);
            if ($first === false) {
                throw ValidationException::withMessages(['file' => 'El archivo está vacío.']);
            }
            $first = preg_replace('/^\xEF\xBB\xBF/', '', $first);
            $delimiter = ',';
            foreach ([',', ';', "\t"] as $candidate) {
                if (str_getcsv(rtrim($first, "\r\n"), $candidate, '"', '') === self::HEADERS) {
                    $delimiter = $candidate;
                    break;
                }
            }
            if (str_getcsv(rtrim($first, "\r\n"), $delimiter, '"', '') !== self::HEADERS) {
                throw ValidationException::withMessages(['file' => 'Las columnas no coinciden con el formato de 21 columnas de Pirotecnia San Rafael. Descarga una exportación como plantilla.']);
            }
            $raw = [];
            $errors = [];
            $line = 1;
            while (($row = fgetcsv($file, 0, $delimiter, '"', '')) !== false) {
                $line++;
                if (count($row) === 1 && ($row[0] === null || $row[0] === '')) {
                    continue;
                }
                if (count($raw) >= 10000) {
                    throw ValidationException::withMessages(['file' => 'El archivo admite como máximo 10,000 filas.']);
                }
                if (count($row) !== count(self::HEADERS)) {
                    $errors[] = ['row' => $line, 'message' => 'La fila debe contener 21 columnas.'];

                    continue;
                }
                foreach ($row as &$cell) {
                    $cell = (string) $cell;
                    if (! mb_check_encoding($cell, 'UTF-8') || str_contains($cell, "\0") || str_contains($cell, "\u{FFFD}")) {
                        $errors[] = ['row' => $line, 'message' => 'Usa texto UTF-8 sin caracteres nulos ni caracteres de reemplazo (�). Coteja el nombre con el archivo original.'];
                    }$cell = trim($cell);
                }unset($cell);
                $raw[] = ['row' => $line, 'cells' => array_combine(self::HEADERS, $row)];
            }
            if (! $raw && ! $errors) {
                throw ValidationException::withMessages(['file' => 'El archivo no contiene productos.']);
            }

            return $this->normalize($raw, $errors);
        } finally {
            fclose($file);
        }
    }

    private function normalize(array $raw, array $errors): array
    {
        $groups = [];
        $items = [];
        $refs = [];
        $originalCells = [];
        $shared = ['Nombre', 'Categoria', 'Descripción', 'Vendido por peso', 'Seguir el Inventario', 'Opción 1 nombre', 'Opción 2 nombre', 'Opción 3 nombre'];
        // Parent data may appear anywhere in its group; blank continuation cells inherit it.
        foreach ($raw as $row) {
            $r = $row['cells'];
            $handle = $r['Handle'];
            if ($handle === '') {
                $errors[] = ['row' => $row['row'], 'message' => 'Handle es obligatorio.'];

                continue;
            }
            foreach ($shared as $field) {
                if ($r[$field] === '') {
                    continue;
                }if (in_array($field, ['Vendido por peso', 'Seguir el Inventario', 'Opción 1 nombre', 'Opción 2 nombre', 'Opción 3 nombre'], true)) {
                    $groups[$handle][$field] ??= $r[$field];

                    continue;
                }if (isset($groups[$handle][$field]) && $groups[$handle][$field] !== $r[$field]) {
                    $errors[] = ['row' => $row['row'], 'message' => "El grupo $handle tiene valores distintos para $field."];
                } else {
                    $groups[$handle][$field] = $r[$field];
                }
            }
        }
        foreach ($raw as $position => $row) {
            $r = $row['cells'];
            if (isset($originalCells[$r['REF']]) && $r['REF del componente'] !== '') {
                foreach ($r as $key => $value) {
                    if ($value === '' && ! in_array($key, ['REF del componente', 'Cantidad del componente'], true)) {
                        $r[$key] = $originalCells[$r['REF']][$key];
                    }
                }
            }
            $originalCells[$r['REF']] ??= $r;
            $line = $row['row'];
            $handle = $r['Handle'];
            $g = $groups[$handle] ?? [];
            try {
                $ref = $r['REF'];
                $this->check($ref !== '' && mb_strlen($ref) <= 255, 'REF es obligatoria y admite hasta 255 caracteres.');
                $this->check(mb_strlen($handle) <= 255, 'Handle admite hasta 255 caracteres.');
                $base = $g['Nombre'] ?? '';
                $this->check($base !== '' && mb_strlen($base) <= 255, 'El grupo debe tener un Nombre (hasta 255 caracteres).');
                $options = [];
                for ($i = 1; $i <= 3; $i++) {
                    $name = $r["Opción $i nombre"] !== '' ? $r["Opción $i nombre"] : ($g["Opción $i nombre"] ?? '');
                    $value = $r["Opción $i valor"];
                    $this->check(mb_strlen($name) <= 255 && mb_strlen($value) <= 255, 'Las opciones admiten hasta 255 caracteres.');
                    $this->check($value === '' || $name !== '', 'La opción con valor debe tener nombre en el grupo.');
                    $options[] = ['name' => $name, 'value' => $value];
                }
                $this->check(mb_strlen($g['Categoria'] ?? '') <= 255, 'Categoria admite hasta 255 caracteres.');
                $this->check(strlen($g['Descripción'] ?? '') <= 65000, 'La descripción supera el tamaño permitido.');
                $label = $this->label($base, $options);
                $this->check(mb_strlen($label) <= 255, 'El nombre con sus opciones supera 255 caracteres.');
                $tracked = $this->flag($r['Seguir el Inventario'] !== '' ? $r['Seguir el Inventario'] : ($g['Seguir el Inventario'] ?? 'N'), 'Seguir el Inventario');
                $weight = $this->flag($r['Vendido por peso'] !== '' ? $r['Vendido por peso'] : ($g['Vendido por peso'] ?? 'N'), 'Vendido por peso');
                $sellable = $this->flag($r['Disponibles para la venta ['.self::STORE.']'], 'Disponibles para la venta');
                $stock = $this->decimal($r['En inventario ['.self::STORE.']'], 3, 'En inventario', true);
                $minimum = $this->decimal($r['Existencias bajas ['.self::STORE.']'], 3, 'Existencias bajas', true);
                $cost = $this->decimal($r['Coste'], 2, 'Coste', true);
                $price = $this->decimal($r['Precio ['.self::STORE.']'], 2, 'Precio', true);
                $this->check(mb_strlen($r['Codigo de barras']) <= 255, 'El código de barras admite hasta 255 caracteres.');
                $component = $r['REF del componente'];
                $componentQuantity = $this->decimal($r['Cantidad del componente'], 3, 'Cantidad del componente', true);
                $this->check(($component === '') === ($componentQuantity === null), 'Indica juntos REF y cantidad del componente.');
                $this->check($component === '' || ($component !== $ref && (float) $componentQuantity > 0), 'El componente debe ser otra REF y tener cantidad positiva.');
                $item = ['row' => $line, 'position' => $position, 'handle' => $handle, 'ref' => $ref, 'base_name' => $base, 'name' => $label, 'category' => $g['Categoria'] ?? '', 'description' => $g['Descripción'] ?? '', 'sold_by_weight' => $weight, 'options' => $options, 'barcode' => $r['Codigo de barras'], 'tracks_inventory' => $tracked, 'is_sellable' => $sellable, 'cost' => $cost, 'price' => $price, 'stock' => $stock, 'minimum' => $minimum, 'components' => $component === '' ? [] : [['ref' => $component, 'quantity' => $componentQuantity]]];
                if (isset($refs[$ref])) {
                    // A repeated variant can carry additional recipe components, never a second stock value.
                    $index = $refs[$ref];
                    $original = $items[$index];
                    $a = $item;
                    $b = $original;
                    foreach (['row', 'position', 'components'] as $field) {
                        unset($a[$field],$b[$field]);
                    }
                    $this->check($component !== '' && $a === $b, 'REF duplicada o datos distintos para la misma variante.');
                    $this->check(! in_array($component, array_column($original['components'], 'ref'), true), 'Componente duplicado.');
                    $items[$index]['components'][] = ['ref' => $component, 'quantity' => $componentQuantity];
                } else {
                    $refs[$ref] = count($items);
                    $items[] = $item;
                }
            } catch (\InvalidArgumentException $e) {
                $errors[] = ['row' => $line, 'message' => $e->getMessage()];
            }
        }

        return ['items' => $items, 'groups' => count($groups), 'source_rows' => count($raw), 'errors' => array_slice($errors, 0, 200), 'error_count' => count($errors)];
    }

    public function label(string $base, array $options): string
    {
        $values = array_values(array_filter(array_column($options, 'value'), fn ($v) => $v !== ''));

        return $base.($values ? ' · '.implode(' / ', $values) : '');
    }

    private function flag(string $value, string $field): bool
    {
        $this->check(in_array($value, ['Y', 'N'], true), "$field debe ser Y o N.");

        return $value === 'Y';
    }

    private function decimal(string $value, int $scale, string $field, bool $nullable = false): ?string
    {
        if ($value === '' && $nullable) {
            return null;
        }
        $this->check((bool) preg_match('/^\d{1,9}(?:\.\d{1,'.$scale.'})?$/D', $value), "$field debe ser un número positivo o cero con hasta $scale decimales y punto decimal.");
        $n = \App\Services\Commercial\Fixed::parse($value, $scale);

        return $scale === 2 ? \App\Services\Commercial\Fixed::money($n) : \App\Services\Commercial\Fixed::quantity($n);
    }

    private function check(bool $condition, string $message): void
    {
        if (! $condition) {
            throw new \InvalidArgumentException($message);
        }
    }
}
