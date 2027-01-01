<?php

ob_start();
require __DIR__.'/create-event-operations-fixture.php';
ob_end_clean();
$service = app(App\Services\Shows\VisualEffects::class);
$effects = [];
foreach (['bomba-2', 'bomba-8', 'cake-49', 'cake-100'] as $key) {
    $effects[$key] = $service->starter($actor, $key, (string) Illuminate\Support\Str::uuid())['id'];
}
$design = app(App\Services\Shows\ShowDesigner::class)->create($actor, ['request_id' => (string) Illuminate\Support\Str::uuid(), 'name' => 'Noche de celebración · QA']);
$fixture = json_decode(file_get_contents($eventFixtureManifest), true, flags: JSON_THROW_ON_ERROR);
$fixture['show_designer'] = ['design' => $design['id'], 'effects' => $effects];
file_put_contents($eventFixtureManifest, json_encode($fixture, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
echo json_encode(['manifest' => $eventFixtureManifest, 'scenario' => $fixture['show_designer']], JSON_THROW_ON_ERROR).PHP_EOL;
