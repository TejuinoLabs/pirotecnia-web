<?php

// Extends only the existing isolated SQLite harness, never the business database.
ob_start();
require __DIR__.'/create-event-operations-fixture.php';
ob_end_clean();
$essential = App\Models\Package::forceCreate(['name' => 'Paquete Esencial', 'description' => 'Descripción previa sintética', 'price' => '500.00', 'duration' => '15 segundos', 'status' => 'active']);
$fiesta = App\Models\Package::forceCreate(['name' => 'Fiesta', 'description' => 'Registro previo sintético', 'price' => '600.00', 'status' => 'active']);
$profile = App\Models\WebsiteCommercialProfile::forceCreate(['package_id' => $essential->id, 'name' => 'Esencial', 'slug' => 'esencial', 'summary' => 'Ficha anterior sintética', 'description' => 'Presentación comercial anterior', 'price_cents' => 50000, 'price_mode' => 'fixed', 'show_price' => true, 'status' => 'published', 'revision' => 1, 'updated_by' => $actor->id]);
$manifest = json_decode(file_get_contents($eventFixtureManifest), true, flags: JSON_THROW_ON_ERROR);
$manifest['catalog_import'] = ['essential' => $essential->id, 'fiesta' => $fiesta->id, 'public_profile' => $profile->id];
file_put_contents($eventFixtureManifest, json_encode($manifest, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
echo json_encode(['manifest' => $eventFixtureManifest, 'scenario' => $manifest['catalog_import']], JSON_THROW_ON_ERROR).PHP_EOL;
