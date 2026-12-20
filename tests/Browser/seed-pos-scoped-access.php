<?php

// The shared builder creates a new private SQLite fixture and normal login credentials.
require __DIR__.'/create-user-access-fixture.php';
app(Database\Seeders\RolePermissionsSeeder::class)->run();
$fixture = json_decode(file_get_contents($manifest), true, flags: JSON_THROW_ON_ERROR);
$cashier = App\Models\User::findOrFail($users['brotherA']['id']);
$reviewer = App\Models\User::findOrFail($users['brotherB']['id']);
$matriz = Illuminate\Support\Facades\DB::table('inventory_locations')->where('code', 'F2-M')->value('id');
$branch = Illuminate\Support\Facades\DB::table('inventory_locations')->where('code', 'F2-S')->value('id');
foreach ([[$cashier, 'cashier', $matriz, []], [$cashier, 'cashier', $branch, []], [$cashier, 'branch_manager', $matriz, []], [$cashier, 'sales.discounts.apply', $matriz, ['discount_bps' => 2000]], [$reviewer, 'general_admin', null, []]] as [$person, $key, $location, $limits]) {
    $role = App\Models\Role::where('canonical_key', $key)->first();
    Illuminate\Support\Facades\DB::table('authorization_'.($role ? 'role' : 'permission').'_assignments')->insert(['user_id' => $person->id, ...($role ? ['role_id' => $role->id] : ['permission' => $key]), 'scope_type' => $location ? 'sale_location' : 'global', 'scope_id' => $location, 'limits' => json_encode($limits), 'granted_by' => $admin->id, 'reason' => 'Aceptación ficticia fase 5', 'request_id' => (string) Illuminate\Support\Str::uuid(), 'payload_hash' => str_repeat('0', 64)]);
    $person->forceFill(['authorization_version' => 2])->save();
}
$role = Illuminate\Support\Facades\DB::table('product_roles')->insertGetId(['name' => 'Mercancía']);
$product = new App\Models\Product;
$product->forceFill(['name' => 'Artículo sintético fase 5', 'sku' => 'F5-SYNTHETIC', 'unit' => 'pza', 'description' => 'Solo aceptación aislada', 'sale_price' => '100.00', 'product_role_id' => $role, 'is_sellable' => true, 'tracks_inventory' => false, 'requires_document_review' => false])->save();
$register = app(App\Services\Cashier\PosShiftService::class)->registers($admin, ['location_id' => $matriz, 'name' => 'Caja Matriz de prueba']);
$nativePassword = Illuminate\Support\Str::random(32);
$native = App\Models\User::factory()->create(['name' => 'Operador Flutter ficticio', 'email' => 'flutter@fixture.test', 'phone' => '3125550444', 'password' => $nativePassword, 'role_id' => App\Models\Role::where('canonical_key', 'cashier')->value('id'), 'authorization_version' => 2]);
Illuminate\Support\Facades\DB::table('authorization_role_assignments')->insert(['user_id' => $native->id, 'role_id' => $native->role_id, 'scope_type' => 'sale_location', 'scope_id' => $matriz, 'granted_by' => $admin->id, 'reason' => 'Aceptación Flutter fase 5', 'request_id' => (string) Illuminate\Support\Str::uuid(), 'payload_hash' => str_repeat('0', 64)]);
$fixture['phase5'] = ['cashier' => $cashier->id, 'reviewer' => $reviewer->id, 'matriz' => $matriz, 'branch' => $branch, 'product' => $product->id, 'register' => $register['id']];
$fixture['phase5']['flutter'] = ['id' => $native->id, 'email' => $native->email, 'password' => $nativePassword];
$fixture['build'] = '/private/tmp/psr-phase5-build';
file_put_contents($manifest, json_encode($fixture, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
