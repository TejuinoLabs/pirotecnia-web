<?php

namespace Database\Seeders;

use App\Models\Role;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\Schema;
use RuntimeException;

/** Completes the canonical catalog without running demo or user seeders. */
class MissingRolesSeeder extends Seeder
{
    public function run(): void
    {
        foreach ([
            'roles' => ['name', 'description', 'active', 'permissions_configured', 'canonical_key'],
            'permissions' => ['name', 'module', 'sensitive'],
            'role_permissions' => ['role_id', 'permission'],
        ] as $table => $columns) {
            if (! Schema::hasTable($table) || ! Schema::hasColumns($table, $columns)) {
                throw new RuntimeException('Faltan migraciones de autorización. Revisa migrate:status antes de ejecutar MissingRolesSeeder. No se modificaron roles.');
            }
        }

        $before = Role::count();
        $this->call(ScopedAuthorizationSeeder::class);
        $created = Role::count() - $before;
        $this->command?->info("Catálogo completado: {$created} roles creados. Se conservaron los roles existentes, sus permisos y las asignaciones de usuarios.");
    }
}
