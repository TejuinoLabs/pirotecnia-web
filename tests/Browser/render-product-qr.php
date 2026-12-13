<?php

// Read-only rendering against an explicitly supplied disposable SQLite fixture.
$fixture = getenv('PSR_FIXTURE_DB') ?: '';
if (! str_starts_with($fixture, '/private/tmp/') || ! is_file($fixture)) {
    throw new RuntimeException('Indica una base sintética existente en /private/tmp mediante PSR_FIXTURE_DB.');
}
require dirname(__DIR__, 2).'/vendor/autoload.php';
$app = require dirname(__DIR__, 2).'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => $fixture]);
Illuminate\Support\Facades\DB::purge();
$actor = App\Models\User::findOrFail(1);
$presentation = Illuminate\Support\Facades\DB::table('product_presentations')->orderBy('id')->first();
$output = $argv[1] ?? '/private/tmp/psr-qr-render';
if (! is_dir($output)) {
    mkdir($output, 0755, true);
}
$results = [];
$presets = collect(app(App\Services\Products\ProductLabelLayout::class)->presets())->whereIn('id', ['qr-10', 'qr-15', 'qr-20', 'qr-25', 'qr-30'])->values()->all();
$presets[] = ['id' => 'both', 'configuration' => ['format' => 'both', 'label_width' => 55, 'label_height' => 30]];
foreach ($presets as $preset) {
    $plan = app(App\Services\Products\ProductLabelService::class)->plan($actor, ['items' => [['key' => 'presentation:'.$presentation->id, 'copies' => 2]], 'configuration' => $preset['configuration']]);
    file_put_contents($output.'/'.$preset['id'].'.pdf', app(App\Services\Products\ProductLabelRenderer::class)->pdf($plan));
    file_put_contents($output.'/'.$preset['id'].'.svg', app(App\Services\Products\ProductLabelRenderer::class)->svg($plan, 0));
    $results[$preset['id']] = ['configuration' => $plan['configuration'], 'layout' => $plan['layout'], 'cells' => array_map(fn ($cell) => array_intersect_key($cell, array_flip(['x', 'y', 'page'])) + ['code' => $cell['row']['code'], 'format' => $cell['row']['format']], $plan['cells'])];
}
file_put_contents($output.'/plans.json', json_encode($results, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE));
echo $output.PHP_EOL;
