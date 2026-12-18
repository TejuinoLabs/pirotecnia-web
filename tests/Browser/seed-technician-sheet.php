<?php

// The included fixture builder accepts only a newly created temporary manifest.
require __DIR__.'/seed-event-operations.php';
$f = json_decode(file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR);
$event = $f['connected']['events'][0];
$requirement = App\Services\Inventory\InventoryData::insert('event_requirements', ['event_id' => $event, 'requirement_type' => 'specific_product', 'product_id' => $f['connected']['products']['radio'], 'quantity_required' => 3, 'snapshot' => ['product_name' => 'Radio exclusivo del evento']]);
$role = Illuminate\Support\Facades\DB::table('roles')->where('name', 'warehouse_manager')->value('id');
App\Models\User::findOrFail(1)->forceFill(['role_id' => $role])->save();
foreach (Illuminate\Support\Facades\DB::table('inventory_locations')->where('type', 'warehouse')->pluck('id') as $location) {
    Illuminate\Support\Facades\DB::table('authorization_scopes')->insertOrIgnore(['user_id' => 1, 'kind' => 'warehouse', 'resource_id' => $location]);
}
$f['digital_sheet'] = ['event_id' => $event, 'requirement_id' => $requirement, 'warehouse_user' => 1, 'technician' => $f['connected']['technician']];
file_put_contents($manifest, json_encode($f, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
echo json_encode(['digital_sheet' => $f['digital_sheet']], JSON_THROW_ON_ERROR).PHP_EOL;
