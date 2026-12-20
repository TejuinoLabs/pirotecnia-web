<?php

namespace Tests\Feature\Authorization;

use App\Models\Role;
use App\Models\User;
use App\Services\Authorization\CanonicalRoles;
use Database\Seeders\MissingRolesSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Schema;
use RuntimeException;
use Tests\TestCase;

class MissingRolesSeederTest extends TestCase
{
    use RefreshDatabase;

    public function test_it_creates_the_twelve_canonical_roles_with_their_defined_permissions(): void
    {
        $this->seed(MissingRolesSeeder::class);

        $this->assertSame(12, Role::whereNotNull('canonical_key')->count());
        foreach (CanonicalRoles::definitions() as $key => $definition) {
            $role = Role::where('canonical_key', $key)->firstOrFail();
            $this->assertSame($definition['name'], $role->name);
            $this->assertEqualsCanonicalizing($definition['permissions'], DB::table('role_permissions')->where('role_id', $role->id)->pluck('permission')->all());
        }
        $this->assertDatabaseCount('users', 0);
        $this->assertDatabaseCount('authorization_role_assignments', 0);
    }

    public function test_repeated_runs_reuse_equivalents_and_preserve_customizations_and_user_access(): void
    {
        $existing = Role::create(['name' => 'cashier', 'description' => 'Perfil personalizado', 'active' => false, 'permissions_configured' => true]);
        $admin = Role::create(['name' => 'admin', 'description' => 'Administrador legado']);
        $person = User::factory()->create(['role_id' => $admin->id, 'phone' => '3125550199']);
        DB::table('permissions')->insertOrIgnore(['name' => 'customers.view', 'module' => 'customers']);
        DB::table('role_permissions')->insert(['role_id' => $existing->id, 'permission' => 'customers.view']);
        DB::table('user_role')->insert(['user_id' => $person->id, 'role_id' => $existing->id]);
        $users = DB::table('users')->orderBy('id')->get()->toJson();
        $assignments = DB::table('user_role')->get()->toJson();
        $adminBefore = $admin->fresh()->getAttributes();

        $this->seed(MissingRolesSeeder::class);
        $this->assertSame($existing->id, Role::where('canonical_key', 'cashier')->value('id'));
        $snapshot = Role::orderBy('id')->get()->toJson();
        $this->seed(MissingRolesSeeder::class);

        $this->assertSame($snapshot, Role::orderBy('id')->get()->toJson());
        $this->assertSame($users, DB::table('users')->orderBy('id')->get()->toJson());
        $this->assertSame($assignments, DB::table('user_role')->get()->toJson());
        $this->assertSame($adminBefore, $admin->fresh()->getAttributes());
        $this->assertFalse($existing->fresh()->active);
        $this->assertSame('Perfil personalizado', $existing->fresh()->description);
        $this->assertSame(['customers.view'], DB::table('role_permissions')->where('role_id', $existing->id)->pluck('permission')->all());
    }

    public function test_missing_schema_is_reported_before_writing_roles(): void
    {
        Schema::rename('permissions', 'permissions_unavailable');
        $before = Role::orderBy('id')->get()->toJson();
        try {
            $this->seed(MissingRolesSeeder::class);
            $this->fail('Expected a missing authorization migration error.');
        } catch (RuntimeException $error) {
            $this->assertStringContainsString('Faltan migraciones de autorización', $error->getMessage());
            $this->assertSame($before, Role::orderBy('id')->get()->toJson());
        } finally {
            Schema::rename('permissions_unavailable', 'permissions');
        }
    }
}
