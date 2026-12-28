<?php

// Uses the existing isolated, synthetic collaboration fixture. Never uses the operational DB.
require __DIR__.'/seed-request-collaboration.php';
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;

$actor = App\Models\User::findOrFail(1);
DB::table('products')->update(['is_decoration' => true]);
$shipments = app(App\Services\PublicCatalog\PublicRequestShipments::class);
foreach (DB::table('public_catalog_requests')->get() as $index => $record) {
    $customer = json_decode(Crypt::decryptString($record->customer), true);
    $customer['delivery_method'] = $index === 0 ? 'shipping' : 'pickup';
    DB::table('public_catalog_requests')->where('id', $record->id)->update(['status' => 'confirmed', 'assigned_to' => 1, 'customer' => Crypt::encryptString(json_encode($customer))]);
    DB::table('public_request_collaborations')->where('request_id', $record->id)->update(['phase' => 'submitted']);
    $items = json_decode($record->items, true);
    $shipments->mutate($actor, $record->id, ['action' => 'create', 'operation_id' => (string) Str::uuid(), 'customer_note' => 'Estamos preparando tu entrega. Te avisaremos al registrar la salida.', 'internal_note' => 'INTERNAL_FIXTURE_PRIVATE', 'responsible_label' => 'Equipo de entregas', 'items' => [['presentation_id' => $items[0]['presentation_id'], 'quantity' => 1]]]);
    $service = app(App\Services\PublicCatalog\RequestCollaboration::class);
    $service->mutate($record->id, ['action' => 'comment', 'revision' => 0, 'operation_id' => (string) Str::uuid(), 'message' => 'Hola, puedes consultar aquí el avance de tu solicitud.'], $actor);
}
echo "Entregas sintéticas no pirotécnicas listas.\n";
