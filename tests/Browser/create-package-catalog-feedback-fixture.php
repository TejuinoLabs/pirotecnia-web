<?php

// The source is the user-provided PDF; all packages and contracts are disposable test records.
ob_start();
require __DIR__.'/create-event-operations-fixture.php';
ob_end_clean();
$source = getenv('PSR_CATALOG_SAMPLE_PDF');
if (! $source || ! is_file($source)) {
    throw new RuntimeException('Provide the explicitly supplied catalog PDF.');
}
$extraction = app(App\Services\Packages\PackageCatalogReader::class)->read($source);
$events = [];
foreach ([1, 2] as $number) {
    $events[] = App\Models\Event::forceCreate(['date' => now()->toDateString(), 'event_date' => now()->addDays(2), 'phone' => '312555044'.$number, 'client_name' => 'Contrato sintético '.$number, 'event_address' => 'QA', 'status' => 'confirmed']);
}
foreach ($extraction['items'] as $item) {
    $package = App\Models\Package::forceCreate(['name' => 'Paquete '.$item['name'], 'description' => 'Información previa sintética', 'price' => '500.00', 'status' => 'active']);
    foreach ($events as $event) {
        $event->packages()->attach($package->id, ['quantity' => 1, 'price' => '500.00']);
    }
    if (App\Services\Packages\PackageCatalogImport::nameKey($item['name']) === 'extravagante') {
        App\Models\Package::forceCreate(['name' => $package->name, 'description' => 'Duplicado histórico que no debe actualizarse', 'price' => '600.00', 'status' => 'active']);
    }
}
echo json_encode(['manifest' => $eventFixtureManifest, 'services' => count($extraction['items']), 'legacy_contracts_per_package' => 2], JSON_THROW_ON_ERROR).PHP_EOL;
