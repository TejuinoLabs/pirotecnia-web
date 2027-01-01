<?php

namespace App\Services\Packages;

use Illuminate\Validation\ValidationException;
use Symfony\Component\Process\Exception\ProcessTimedOutException;
use Symfony\Component\Process\PhpExecutableFinder;
use Symfony\Component\Process\Process;

final class PackageCatalogReader
{
    public function read(string $path): array
    {
        $binary = config('package-catalog.php_binary') ?: (new PhpExecutableFinder)->find(false);
        if (! $binary) {
            throw ValidationException::withMessages(['document' => 'No se encontró PHP CLI para leer el PDF. Configura PACKAGE_CATALOG_PHP_BINARY con el ejecutable de PHP del servidor.']);
        }
        $process = new Process([$binary, '-d', 'memory_limit=256M', base_path('bin/read-package-catalog.php'), $path], base_path(), ['APP_DEBUG' => 'false']);
        $process->setTimeout(18);
        try {
            $process->run();
        } catch (ProcessTimedOutException $error) {
            throw ValidationException::withMessages(['document' => 'El PDF excedió el tiempo de lectura. Divídelo en catálogos más pequeños.']);
        }
        if (! $process->isSuccessful()) {
            $error = json_decode($process->getErrorOutput(), true);
            throw ValidationException::withMessages(['document' => $error['message'] ?? 'No se pudo leer el PDF dentro de los límites de memoria. Usa un catálogo con texto seleccionable de hasta 30 páginas.']);
        }
        try {
            $data = json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
        } catch (\JsonException $error) {
            throw ValidationException::withMessages(['document' => 'El lector no pudo devolver un catálogo válido. Revisa el PDF antes de volver a importar.']);
        }
        $data['cover_bytes'] = isset($data['cover_base64']) ? base64_decode($data['cover_base64'], true) : null;
        unset($data['cover_base64']);

        return $data;
    }
}
