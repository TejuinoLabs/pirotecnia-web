<?php

// The included seed only accepts a new temporary SQLite file. Never use an operational database.
require __DIR__.'/seed-dynamic-promotions.php';
$promotion = Illuminate\Support\Facades\DB::table('promotions')->first();
$configuration = json_decode($promotion->configuration, true);
unset($configuration['conditions'], $configuration['customer_limit']);
$configuration['automatic'] = false;
$configuration['code'] = 'DECORA10';
app(App\Services\Promotions\PromotionConfiguration::class)->save(App\Models\User::findOrFail(1), [
    'name' => $promotion->name, 'version' => $promotion->version, 'publication_state' => 'active', 'priority' => 10,
    'configuration' => $configuration,
], $promotion->id);
echo "Promoción POS sintética lista.\n";
