<?php

// Disposable synthetic fixture only. The shared seed validates a new, separate SQLite file.
require __DIR__.'/seed-pos-improvements.php';
$service = app(App\Services\PublicCatalog\PublicCatalogService::class);
foreach (['Cliente Uno', 'Cliente Dos'] as $index => $name) {
    $service->receive(['request_id' => (string) Illuminate\Support\Str::uuid(), 'name' => $name, 'phone' => '312555019'.($index + 1), 'email' => 'cliente'.($index + 1).'@example.test', 'privacy_consent' => true, 'delivery' => false, 'assistance' => $index === 1, 'items' => [['presentation_id' => 1, 'quantity' => 2]]]);
}
echo "Dos solicitudes sintéticas de colaboración listas.\n";
