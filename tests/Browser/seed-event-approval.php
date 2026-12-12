<?php

// Synthetic SQLite fixtures only. Never used by application entry points.
if (! is_file('/private/tmp/psr-website-platform.sqlite')) {
    throw new RuntimeException('Seed the website platform fixture first.');
}
require getcwd().'/vendor/autoload.php';
$app = require getcwd().'/bootstrap/app.php';
$app->make(Illuminate\Contracts\Console\Kernel::class)->bootstrap();
config(['database.default' => 'sqlite', 'database.connections.sqlite.database' => '/private/tmp/psr-website-platform.sqlite']);
Illuminate\Support\Facades\DB::purge();
$source = App\Models\WebsiteEventRequest::firstOrNew(['uuid' => '77777777-7777-4777-a777-777777777777']);
$source->forceFill(['request_hash' => hash('sha256', 'synthetic-approval-fixture'), 'requested_date' => now('America/Mexico_City')->addDays(2)->toDateString(), 'expires_at' => now()->addDays(3), 'last_activity_at' => now(), 'status' => 'received', 'revision' => 1, 'event_id' => null, 'contact' => ['name' => 'Cliente de prueba desde landing', 'phone' => '3125550012', 'email' => 'fixture@example.test'], 'details' => ['occasion' => 'Celebración de prueba', 'venue_name' => 'Recinto de prueba', 'estimated_time' => '20:30', 'municipality' => 'Colima', 'state' => 'Colima']])->save();
App\Models\Event::where('client_name', 'Contrato anterior de prueba')->update(['event_date' => now('America/Mexico_City')->setTime(20, 0)->toDateTimeString()]);
if (! App\Models\Event::where('client_name', 'Contrato anterior de prueba')->exists()) {
    $event = new App\Models\Event;
    $event->forceFill(['date' => now()->toDateString(), 'client_name' => 'Contrato anterior de prueba', 'phone' => '3125550013', 'event_address' => 'Recinto de prueba', 'event_date' => now('America/Mexico_City')->setTime(20, 0)->toDateTimeString(), 'status' => 'pending'])->save();
}
echo $source->id;
