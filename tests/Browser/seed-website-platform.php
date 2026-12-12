<?php

// Isolated synthetic data only. Does not open the configured business database.
foreach (['APP_ENV' => 'testing', 'DB_CONNECTION' => 'sqlite', 'DB_DATABASE' => '/private/tmp/psr-website-platform.sqlite', 'SESSION_DRIVER' => 'array', 'CACHE_STORE' => 'array', 'QUEUE_CONNECTION' => 'sync', 'MAIL_MAILER' => 'array'] as $key => $value) {
    $_ENV[$key] = $_SERVER[$key] = $value;
    putenv($key.'='.$value);
}
if (file_exists('/private/tmp/psr-website-platform.sqlite')) {
    throw new RuntimeException('Elimina únicamente la base sintética anterior antes de regenerarla.');
}
touch('/private/tmp/psr-website-platform.sqlite');
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => '/private/tmp/psr-website-platform.sqlite']);
Illuminate\Support\Facades\DB::purge();
Illuminate\Support\Facades\Artisan::call('migrate', ['--force' => true]);
$role = App\Models\Role::firstOrCreate(['name' => 'admin']);
$admin = App\Models\User::factory()->create(['name' => 'Administración de prueba', 'email' => 'admin-platform@example.test', 'phone' => '3125550011', 'role_id' => $role->id]);
Illuminate\Support\Facades\Artisan::call('db:seed', ['--class' => Database\Seeders\AuthorizationSeeder::class, '--force' => true]);
$customerRole = App\Models\Role::create(['name' => 'portal_fixture', 'permissions_configured' => true, 'active' => true]);
$customer = App\Models\User::factory()->create(['name' => 'Cliente de demostración', 'email' => 'customer-platform@example.test', 'phone' => '3125550022', 'role_id' => $customerRole->id]);
$client = Illuminate\Support\Facades\DB::table('clients')->insertGetId(['name' => 'Cliente sintético', 'email' => 'client-platform@example.test', 'phone' => '3125550033', 'active' => true]);
app(App\Services\Website\CorporateWebsiteSeed::class)->run($admin);
$service = app(App\Services\Website\WebsiteContentService::class);
foreach (App\Models\WebsiteContent::whereNotIn('section', ['hours', 'claims'])->get() as $content) {
    $data = $content->only(['id', 'revision', 'section', 'title', 'body', 'payload', 'publication_evidence']);
    $approved = $service->save($admin, $data + ['action' => 'approve', 'rights_confirmed' => true]);
    $service->save($admin, $approved->only(['id', 'revision', 'section', 'title', 'body', 'payload', 'publication_evidence']) + ['action' => 'publish']);
}
$package = App\Models\Package::create(['name' => 'Paquete sintético', 'price' => 1000]);
$event = new App\Models\Event;
$event->forceFill(['package_id' => $package->id, 'date' => now()->toDateString(), 'phone' => '3125550000', 'client_name' => 'Cliente sintético', 'event_address' => 'Ubicación sintética', 'event_date' => now()->addDays(10), 'status' => 'confirmed'])->save();
app(App\Services\Website\WebsitePlatformService::class)->setCustomerAccess($admin, ['user_id' => $customer->id, 'client_id' => $client]);
app(App\Services\Website\WebsitePlatformService::class)->setEventAccess($admin, ['client_id' => $client, 'event_id' => $event->id, 'grant' => true]);
Illuminate\Support\Facades\DB::table('website_availability')->insert(['date' => now('America/Mexico_City')->addDays(2)->toDateString(), 'status' => 'limited', 'reviewed_by' => $admin->id, 'reviewed_at' => now()]);
echo "Base sintética preparada.\n";
