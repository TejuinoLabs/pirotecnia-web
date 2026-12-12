<?php

// Generates comparison/decoder fixtures against the disposable browser database only.
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => getenv('PSR_FIXTURE_DB') ?: '/private/tmp/psr-product-labels.sqlite']);
Illuminate\Support\Facades\DB::purge();
$actor = App\Models\User::findOrFail(1);
$root = App\Models\Product::where('name', 'Cañón Bebé')->firstOrFail();
$rows = app(App\Services\Products\ProductLabelService::class)->selection($actor, ['product_ids' => [$root->id]]);
$output = dirname(__DIR__, 2).'/docs/implementacion/M07-etiquetas/evidencia';
if (! is_dir($output)) {
    mkdir($output, 0755, true);
}
$results = [];
foreach (['external', 'internal', 'barcode', 'thermal'] as $mode) {
    $config = $mode === 'thermal' ? collect(app(App\Services\Products\ProductLabelLayout::class)->presets())->firstWhere('id', 'thermal')['configuration'] : ['mode' => $mode, 'label_height' => $mode === 'internal' ? 20 : 15];
    $items = array_map(fn ($row) => ['key' => $row['key'], 'copies' => $mode === 'thermal' ? 2 : 20], $rows);
    $plan = app(App\Services\Products\ProductLabelService::class)->plan($actor, ['configuration' => $config, 'items' => $items]);
    file_put_contents($output.'/'.$mode.'.pdf', app(App\Services\Products\ProductLabelRenderer::class)->pdf($plan));
    file_put_contents($output.'/'.$mode.'-page1.svg', app(App\Services\Products\ProductLabelRenderer::class)->svg($plan, 0));
    $results[$mode] = ['layout' => $plan['layout'], 'configuration' => $plan['configuration'], 'codes' => array_column($rows, 'code'), 'copies' => $mode === 'thermal' ? 2 : 20];
}
file_put_contents($output.'/planos.json', json_encode($results, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
echo json_encode($results,JSON_UNESCAPED_UNICODE);
