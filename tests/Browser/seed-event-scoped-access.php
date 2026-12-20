<?php

// Builds only the existing isolated scenario, then opts fictitious actors into scoped access.
require __DIR__.'/seed-technician-sheet.php';
Illuminate\Support\Facades\Artisan::call('db:seed', ['--class' => Database\Seeders\AuthorizationSeeder::class, '--force' => true]);
foreach ([[$f['connected']['warehouse_user'], 'warehouse_manager', 'warehouse', $f['connected']['warehouse']], [$f['connected']['technician'], 'technician', 'global', null], [$f['connected']['recipient'], 'technician', 'global', null]] as [$user,$role,$scope,$resource]) {
    Illuminate\Support\Facades\DB::table('authorization_role_assignments')->insert(['user_id' => $user, 'role_id' => Illuminate\Support\Facades\DB::table('roles')->where('name', $role)->value('id'), 'scope_type' => $scope, 'scope_id' => $resource, 'granted_by' => 1, 'reason' => 'Aceptación ficticia de fase 4', 'request_id' => (string) Illuminate\Support\Str::uuid(), 'payload_hash' => str_repeat('f', 64)]);
    Illuminate\Support\Facades\DB::table('users')->where('id', $user)->update(['authorization_version' => 2]);
}
$f['phase4_scoped'] = true;
file_put_contents($manifest, json_encode($f, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
echo "Scoped fictitious actors ready.\n";
