<?php

namespace App\Services\Products;

use App\Services\Inventory\InventoryData;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ProductCatalogBackup
{
    public function create(string $file, string $output): array
    {
        InventoryData::assert(! file_exists($output) && ! file_exists($output.'.manifest.json'), 'El destino de respaldo ya existe.');
        $plan = app(ProductImportRepair::class)->diagnose($file);
        $snapshot = DB::transaction(function () {
            $tables = [];
            foreach (Schema::getTables(Schema::getCurrentSchemaName()) as $table) {
                $name = $table['name'];
                $rows = DB::table($name)->get()->map(fn ($r) => (array) $r)->all();
                usort($rows, fn ($a, $b) => json_encode($a) <=> json_encode($b));
                $tables[$name] = ['columns' => Schema::getColumnListing($name), 'rows' => $rows];
            }

            return ['version' => 1, 'tables' => $tables];
        });
        InventoryData::assert($plan['expected_hash'] === app(ProductImportRepair::class)->diagnose($file)['expected_hash'], 'La base cambió durante el respaldo. Repite el diagnóstico y respaldo.');
        $stream = fopen($output, 'xb');
        InventoryData::assert((bool) $stream, 'No se pudo crear respaldo.');
        chmod($output, 0600);
        try {
            $bytes = gzencode(json_encode($snapshot, JSON_THROW_ON_ERROR), 6);
            InventoryData::assert(fwrite($stream, $bytes) === strlen($bytes), 'Escritura de respaldo incompleta.');
        } finally {
            fclose($stream);
        }
        $manifest = ['version' => 1, 'file' => realpath($output), 'sha256' => hash_file('sha256', $output), 'plan_hash' => $plan['expected_hash'], 'file_hash' => $plan['file_hash'], 'tables' => []];
        foreach ($snapshot['tables'] as $name => $table) {
            $manifest['tables'][$name] = ['count' => count($table['rows']), 'hash' => hash('sha256', json_encode($table, JSON_THROW_ON_ERROR))];
        }$manifest['signature'] = $this->signature($manifest);
        file_put_contents($output.'.manifest.json', json_encode($manifest, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
        chmod($output.'.manifest.json', 0600);
        $this->verify($output.'.manifest.json');

        return $manifest;
    }

    public function verify(string $file): array
    {
        $manifest = json_decode((string) @file_get_contents($file), true);
        InventoryData::assert(is_array($manifest) && isset($manifest['signature'],$manifest['file'],$manifest['sha256'],$manifest['plan_hash']), 'Manifiesto de respaldo inválido.');
        $signature = $manifest['signature'];
        unset($manifest['signature']);
        InventoryData::assert(hash_equals($signature, $this->signature($manifest)), 'El manifiesto fue modificado o pertenece a otra instalación.');
        InventoryData::assert(is_file($manifest['file']) && hash_equals($manifest['sha256'], hash_file('sha256', $manifest['file'])), 'Respaldo con hash incorrecto.');
        $snapshot = json_decode(gzdecode(file_get_contents($manifest['file'])), true, 512, JSON_THROW_ON_ERROR);
        foreach ($manifest['tables'] as $name => $t) {
            InventoryData::assert(isset($snapshot['tables'][$name]) && count($snapshot['tables'][$name]['rows']) === $t['count'] && hash_equals($t['hash'], hash('sha256', json_encode($snapshot['tables'][$name], JSON_THROW_ON_ERROR))), 'La verificación de tablas del respaldo falló.');
        }

        return $manifest + ['signature' => $signature];
    }

    private function signature(array $m): string
    {
        unset($m['signature']);

        return hash_hmac('sha256', json_encode($m, JSON_THROW_ON_ERROR), (string) config('app.key'));
    }
}
