<?php

namespace Database\Seeders;

use App\Models\Role;
use App\Services\Authorization\CanonicalRoles;
use App\Services\Authorization\PermissionCatalog;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;

class ScopedAuthorizationSeeder extends Seeder
{
    public function run(): void
    {
        if (! Schema::hasColumn('roles', 'canonical_key')) {
            return;
        }
        DB::transaction(function () {
            foreach (PermissionCatalog::all() as $permission) {
                DB::table('permissions')->insertOrIgnore($permission);
            }
            foreach (CanonicalRoles::definitions() as $key => $definition) {
                $role = Role::where('canonical_key', $key)->first() ?? Role::firstOrCreate(['name' => $definition['name']], ['description' => $definition['label'], 'active' => true, 'permissions_configured' => true]);
                if ($role->wasRecentlyCreated) {
                    foreach ($definition['permissions'] as $permission) {
                        DB::table('role_permissions')->insertOrIgnore(['role_id' => $role->id, 'permission' => $permission]);
                    }
                }
                // Tag only; never replace configured permissions or user assignments.
                if ($role->canonical_key === null) {
                    $role->forceFill(['canonical_key' => $key])->save();
                }
            }
        });
    }
}
