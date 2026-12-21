<?php

// Only the private SQLite fixture created by the shared acceptance builder is used.
require __DIR__.'/seed-pos-ui2.php';
$fixture = json_decode(file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR);
if (! str_starts_with(storage_path(), '/private/tmp/psr-access-phase2-')) {
    throw new RuntimeException('Wrong fixture storage');
}
$id = (string) Illuminate\Support\Str::uuid();
$photo = 'admin-media/'.$id.'.png';
$bytes = file_get_contents(resource_path('images/receipts/psr-logo.png'));
Illuminate\Support\Facades\Storage::disk('local')->put($photo, $bytes);
Illuminate\Support\Facades\DB::table('admin_media')->insert(['id' => $id, 'path' => $photo, 'kind' => 'image', 'mime_type' => 'image/png', 'size' => strlen($bytes), 'created_by' => $admin->id, 'created_at' => now(), 'updated_at' => now()]);
$product = App\Models\Product::findOrFail($fixture['ui2']['root']);
$product->forceFill(['image_url' => 'https://expired.example.test/admin/media/'.$id.'?expires=1&signature=expired'])->save();
$catalog = app(App\Services\PublicCatalog\PublicCatalogService::class);
$catalog->configure($admin, ['revision' => 0, 'enabled' => true, 'delivery_enabled' => true, 'authorization_reference' => 'Configuración sintética de aceptación', 'origin_latitude' => 19.24, 'origin_longitude' => -103.72, 'max_km' => 20, 'distance_method' => 'radius', 'minimum_fee' => '0.00', 'rapid_fee' => '120.00', 'scheduled_fee' => '70.00', 'ranges' => [['up_to_km' => 20, 'fee' => '70.00']]]);
$catalog->approveProduct($admin, $product->id, ['active' => true, 'image_approved' => false, 'publication_state' => 'published', 'non_regulated_offering' => true, 'non_regulated_confirmed' => true, 'authorization_reference' => 'Artículo sintético no regulado de prueba']);
$fixture['build'] = '/private/tmp/psr-orders-build';
$fixture['orders'] = ['product' => $product->id];
file_put_contents($manifest, json_encode($fixture, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT));
