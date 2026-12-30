<?php

namespace Database\Seeders;

use App\Services\Authorization\PermissionCatalog;
use Illuminate\Database\Seeder;
use Illuminate\Support\Facades\DB;

class OrganizerSetupSeeder extends Seeder
{
    public function run(): void
    {
        // Register capabilities, preserving configured grants, denials and user assignments.
        foreach (PermissionCatalog::all() as $name => $entry) {
            if (str_starts_with($name, 'website.')) {
                DB::table('permissions')->insertOrIgnore($entry);
            }
        }
        $this->call(OrganizerEventTypesSeeder::class);
    }
}
