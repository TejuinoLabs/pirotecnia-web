<?php

// Isolated, memory/time-bounded parser invoked by PackageCatalogReader; never a web endpoint.
if (PHP_SAPI !== 'cli' || $argc !== 2) {
    exit(2);
}
require dirname(__DIR__).'/vendor/autoload.php';
$app = require dirname(__DIR__).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
try {
    $result = app(App\Services\Packages\PackageCatalogPdf::class)->read($argv[1]);
    $result['cover_base64'] = isset($result['cover_bytes']) ? base64_encode($result['cover_bytes']) : null;
    unset($result['cover_bytes']);
    echo json_encode($result, JSON_THROW_ON_ERROR | JSON_INVALID_UTF8_SUBSTITUTE);
} catch (Illuminate\Validation\ValidationException $error) {
    fwrite(STDERR, json_encode(['message' => collect($error->errors())->flatten()->first()], JSON_THROW_ON_ERROR));
    exit(1);
} catch (Throwable $error) {
    fwrite(STDERR, json_encode(['message' => 'No se pudo analizar el catálogo.'], JSON_THROW_ON_ERROR));
    exit(1);
}
