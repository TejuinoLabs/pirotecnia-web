<?php

namespace Database\Seeders;

use App\Models\Role;
use App\Services\Authorization\PermissionCatalog;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class AuthorizationSeeder extends Seeder
{
    public function run(): void
    {
        DB::transaction(function () {
            foreach (PermissionCatalog::all() as $entry) {
                DB::table('permissions')->insertOrIgnore($entry);
            }
            foreach (PermissionCatalog::profiles() as $name => $profile) {
                $role = Role::firstOrCreate(['name' => $name], ['description' => $profile['label'], 'active' => true, 'permissions_configured' => true]);
                if (! $role->wasRecentlyCreated) {
                    continue;
                }
                foreach ($profile['permissions'] as $permission) {
                    DB::table('role_permissions')->insertOrIgnore(['role_id' => $role->id, 'permission' => $permission]);
                }
            }
        });
        $this->call(ScopedAuthorizationSeeder::class);
    }
}
