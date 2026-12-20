<?php

namespace Tests\Feature\Authorization;

use App\Models\Role;
use App\Models\User;
use App\Services\Authorization\AccessContext;
use App\Services\Authorization\AuthorizationService;
use Database\Seeders\AuthorizationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Gate;
use Illuminate\Support\Str;
use Tests\TestCase;

class ScopedAuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private User $root;

    private User $person;

    private int $matriz;

    private int $branch;

    protected function setUp(): void
    {
        parent::setUp();
        $role = Role::create(['name' => 'root']);
        $this->root = User::factory()->create(['role_id' => $role->id, 'phone' => '3125550201']);
        $this->seed(AuthorizationSeeder::class);
        $this->person = User::factory()->create(['role_id' => Role::firstOrCreate(['name' => 'user'])->id, 'phone' => '3125550202']);
        $this->matriz = DB::table('inventory_locations')->insertGetId(['name' => 'Matriz ficticia', 'code' => 'F1-M', 'type' => 'warehouse', 'active' => true]);
        $this->branch = DB::table('inventory_locations')->insertGetId(['name' => 'Sucursal ficticia', 'code' => 'F1-S', 'type' => 'stand', 'active' => true]);
        $this->actingAs($this->root, 'api');
    }

    private function grant(string $key, array $extra = [], ?User $target = null): array
    {
        $role = Role::where('canonical_key', $key)->first();
        $subject = $role ? ['kind' => 'role', 'role_id' => $role->id] : ['kind' => 'permission', 'permission' => $key];

        return $this->postJson('/api/authorization/users/'.($target ?? $this->person)->id.'/assignments', array_replace($subject, ['scope_type' => 'global', 'reason' => 'Concesión ficticia de aceptación', 'request_id' => (string) Str::uuid()], $extra))->assertOk()->json('data');
    }

    private function activate(?User $user = null): void
    {
        $this->postJson('/api/authorization/users/'.($user ?? $this->person)->id.'/activate-scoped', ['reason' => 'Activación explícita de prueba'])->assertOk();
    }

    public function test_catalog_has_twelve_logical_roles_reuses_equivalents_and_seeding_never_changes_users_or_customizations(): void
    {
        $this->assertSame(12, Role::whereNotNull('canonical_key')->count());
        $this->assertSame('operations_manager', Role::where('canonical_key', 'event_coordinator')->value('name'));
        $this->assertSame('website_customer', Role::where('canonical_key', 'customer')->value('name'));
        $before = DB::table('users')->orderBy('id')->get()->toJson();
        $roles = Role::count();
        $cashier = Role::where('canonical_key', 'cashier')->firstOrFail();
        DB::table('role_permissions')->where('role_id', $cashier->id)->where('permission', 'sales.view_own')->delete();
        $this->grant('technician');
        $assignment = DB::table('authorization_role_assignments')->get()->toJson();
        $this->seed(AuthorizationSeeder::class);
        $this->seed(AuthorizationSeeder::class);
        $this->assertSame($roles, Role::count());
        $this->assertSame($before, DB::table('users')->orderBy('id')->get()->toJson());
        $this->assertSame($assignment, DB::table('authorization_role_assignments')->get()->toJson());
        $this->assertDatabaseMissing('role_permissions', ['role_id' => $cashier->id, 'permission' => 'sales.view_own']);
    }

    public function test_same_identity_exercises_two_roles_and_revoking_one_preserves_the_other_without_legacy_fallback(): void
    {
        $technician = $this->grant('technician');
        $cashier = $this->grant('cashier');
        // Staged grants do not modify the person's current permissions or password.
        $password = $this->person->password;
        $this->assertFalse(app(AuthorizationService::class)->allows($this->person, 'sales.record_own'));
        $this->activate();
        $this->actingAs($this->person, 'api')->getJson('/api/me/authorization')->assertOk()->assertJsonCount(2, 'data.roles');
        $auth = app(AuthorizationService::class);
        $this->assertTrue($auth->allows($this->person, 'mobile.receive'));
        $this->assertTrue($auth->allows($this->person, 'sales.record_own'));
        $this->assertFalse($auth->allows($this->person, 'inventory.adjustments.approve'));
        $this->assertSame($password, $this->person->fresh()->password);
        $this->actingAs($this->root, 'api')->deleteJson('/api/authorization/users/'.$this->person->id.'/assignments/role/'.$technician['id'], ['reason' => 'Revocar una función'])->assertOk();
        $this->assertFalse($auth->allows($this->person, 'mobile.receive')); // Primary legacy User would grant it.
        $this->assertTrue($auth->allows($this->person, 'sales.record_own'));
        $this->assertDatabaseHas('authorization_role_assignments', ['id' => $cashier['id'], 'revoked_at' => null]);
    }

    public function test_carlos_whole_grant_scope_and_limit_never_mix_or_add(): void
    {
        $this->grant('branch_manager', ['scope_type' => 'sale_location', 'scope_id' => $this->matriz]);
        foreach ([$this->matriz, $this->branch] as $location) {
            $this->grant('cashier', ['scope_type' => 'sale_location', 'scope_id' => $location]);
        }
        foreach ([1000, 500] as $limit) {
            $this->grant('sales.price.override', ['scope_type' => 'sale_location', 'scope_id' => $this->matriz, 'limits' => ['discount_bps' => $limit]]);
        }
        $this->activate();
        foreach ([$this->matriz, $this->branch] as $location) {
            $this->assertTrue(Gate::forUser($this->person)->allows('scoped-access', ['sales.record_own', AccessContext::resource('sale_location', $location)]));
        }
        $this->assertTrue(Gate::forUser($this->person)->allows('scoped-access', ['sales.view', AccessContext::resource('sale_location', $this->matriz)]));
        $this->assertFalse(Gate::forUser($this->person)->allows('scoped-access', ['sales.view', AccessContext::resource('sale_location', $this->branch)]));
        foreach ([999 => true, 1000 => true, 1001 => false, 1500 => false] as $amount => $expected) {
            $this->assertSame($expected, Gate::forUser($this->person)->allows('scoped-access', ['sales.price.override', AccessContext::resource('sale_location', $this->matriz, ['discount_bps' => $amount])]));
        }
        $this->assertFalse(app(AuthorizationService::class)->allows($this->person, 'sales.price.override', AccessContext::resource('sale_location', $this->branch, ['discount_bps' => 100])));
        $this->assertFalse(app(AuthorizationService::class)->allows($this->person, 'sales.price.override', AccessContext::resource('sale_location', $this->matriz))); // Omitting a limit is not authorization.
        $this->actingAs($this->person, 'api')->getJson('/api/cashier/context')->assertOk(); // Phase 5 resolves POS discovery from complete branch grants.
        $this->assertFalse(app(AuthorizationService::class)->allows($this->person, 'sales.view')); // Discovery does not flatten branch authority.
    }

    public function test_denial_inactive_roles_and_time_boundaries_are_authoritative_even_with_two_roles(): void
    {
        $this->travelTo(now()->startOfSecond());
        $this->grant('technician');
        $this->grant('mobile.receive');
        $this->activate();
        DB::table('user_permission_denials')->insert(['user_id' => $this->person->id, 'permission' => 'mobile.receive']);
        $this->assertFalse(app(AuthorizationService::class)->allows($this->person, 'mobile.receive'));
        DB::table('user_permission_denials')->where('user_id', $this->person->id)->delete();
        $this->grant('inventory.view', ['starts_at' => now()->addHour()->toIso8601String(), 'expires_at' => now()->addHours(2)->toIso8601String()]);
        $auth = app(AuthorizationService::class);
        $this->assertFalse($auth->allows($this->person, 'inventory.view'));
        $this->travel(1)->hours();
        $this->assertTrue($auth->allows($this->person, 'inventory.view'));
        $this->travel(1)->hours();
        $this->assertFalse($auth->allows($this->person, 'inventory.view'));
        DB::table('roles')->where('canonical_key', 'technician')->update(['active' => false]);
        $this->assertFalse($auth->allows($this->person, 'mobile.record'));
        DB::table('users')->where('id', $this->person->id)->update(['status' => 'inactive']);
        $this->assertFalse($auth->allows($this->person, 'mobile.receive'));
    }

    public function test_direct_api_and_legacy_admin_deny_reserved_grants_and_own_escalation(): void
    {
        $admin = User::factory()->create(['role_id' => Role::firstOrCreate(['name' => 'admin'])->id, 'phone' => '3125550203']);
        $this->actingAs($admin, 'api')->postJson('/api/authorization/users/'.$this->person->id.'/assignments', ['kind' => 'permission', 'permission' => 'platform.admin', 'scope_type' => 'global', 'reason' => 'Intento reservado', 'request_id' => (string) Str::uuid()])->assertForbidden();
        $this->actingAs($this->person, 'api')->postJson('/api/authorization/users/'.$this->person->id.'/assignments', ['kind' => 'role', 'role_id' => Role::where('name', 'root')->value('id'), 'scope_type' => 'global', 'reason' => 'Intento propio', 'request_id' => (string) Str::uuid()])->assertForbidden();
        $this->assertDatabaseCount('authorization_role_assignments', 0);
    }

    public function test_last_root_and_last_technical_admin_are_preserved_and_failed_activation_is_atomic(): void
    {
        $this->postJson('/api/authorization/users/'.$this->root->id.'/activate-scoped', ['reason' => 'Sin reemplazo válido'])->assertUnprocessable();
        $this->assertDatabaseHas('users', ['id' => $this->root->id, 'authorization_version' => 1]);
        $rootGrant = $this->grant('root', target: $this->root);
        $this->activate($this->root);
        $this->deleteJson('/api/authorization/users/'.$this->root->id.'/assignments/role/'.$rootGrant['id'], ['reason' => 'Quitar el último Root'])->assertUnprocessable();
        $this->assertDatabaseHas('authorization_role_assignments', ['id' => $rootGrant['id'], 'revoked_at' => null]);
    }

    public function test_request_replay_is_immutable_and_scoped_revision_changes_without_expanding_mobile_contract(): void
    {
        $request = (string) Str::uuid();
        $grant = $this->grant('cashier', ['scope_type' => 'sale_location', 'scope_id' => $this->matriz, 'request_id' => $request]);
        $this->assertSame($grant['id'], $this->grant('cashier', ['scope_type' => 'sale_location', 'scope_id' => $this->matriz, 'request_id' => $request])['id']);
        $this->assertDatabaseCount('authorization_role_assignments', 1);
        $this->postJson('/api/authorization/users/'.$this->person->id.'/assignments', ['kind' => 'permission', 'permission' => 'sales.view', 'scope_type' => 'global', 'request_id' => $request, 'reason' => 'No reutilizar en otro tipo'])->assertConflict();
        $this->postJson('/api/authorization/users/'.$this->person->id.'/assignments', ['kind' => 'role', 'role_id' => $grant['role_id'], 'scope_type' => 'sale_location', 'scope_id' => $this->branch, 'request_id' => $request, 'reason' => 'Cambiar la intención'])->assertConflict();
        $this->activate();
        $auth = app(AuthorizationService::class);
        $before = $auth->contract($this->person);
        $this->deleteJson('/api/authorization/users/'.$this->person->id.'/assignments/role/'.$grant['id'], ['reason' => 'Retirar la sucursal'])->assertOk();
        $after = $auth->contract($this->person);
        $this->assertNotSame($before['revision'], $after['revision']);
        $this->assertSame(array_keys($before), array_keys($after));
        $this->assertSame([], $after['permissions']);
        $audit = DB::table('inventory_audits')->where('action', 'authorization_assignment_revoked')->first();
        $this->assertNotNull(json_decode($audit->old_values)->scope_id);
        $this->assertNotNull(json_decode($audit->new_values)->revoked_by);
    }

    public function test_delegation_cannot_exceed_a_complete_grants_scope_limit_or_lifetime(): void
    {
        $this->travelTo(now()->startOfSecond());
        $operator = Role::create(['name' => 'test_access_operator', 'active' => true, 'permissions_configured' => true]);
        foreach (['users.update', 'permissions.assign'] as $permission) {
            DB::table('role_permissions')->insert(['role_id' => $operator->id, 'permission' => $permission]);
        }
        $this->postJson('/api/authorization/users/'.$this->person->id.'/assignments', ['kind' => 'role', 'role_id' => $operator->id, 'scope_type' => 'global', 'reason' => 'Operador sintético limitado', 'request_id' => (string) Str::uuid()])->assertOk();
        $this->grant('sales.price.override', ['scope_type' => 'sale_location', 'scope_id' => $this->matriz, 'limits' => ['discount_bps' => 1000], 'expires_at' => now()->addHour()->toIso8601String()]);
        $this->activate();
        $recipient = User::factory()->create(['phone' => '3125550204', 'role_id' => Role::where('canonical_key', 'customer')->value('id')]);
        $this->actingAs($this->person, 'api');
        $body = ['kind' => 'permission', 'permission' => 'sales.price.override', 'scope_type' => 'sale_location', 'scope_id' => $this->matriz, 'reason' => 'Delegación dentro del límite', 'limits' => ['discount_bps' => 500], 'expires_at' => now()->addMinutes(30)->toIso8601String(), 'request_id' => (string) Str::uuid()];
        $url = '/api/authorization/users/'.$recipient->id.'/assignments';
        $this->postJson($url, $body)->assertOk();
        foreach ([['scope_id' => $this->branch], ['limits' => ['discount_bps' => 1001]], ['expires_at' => now()->addHours(2)->toIso8601String()], ['expires_at' => null]] as $change) {
            $this->postJson($url, array_replace($body, $change, ['request_id' => (string) Str::uuid()]))->assertForbidden();
        }
        $this->assertDatabaseCount('authorization_permission_assignments', 2);
    }

    public function test_assignments_fail_closed_for_missing_resource_malformed_limits_and_cross_user_revocation(): void
    {
        $this->postJson('/api/authorization/users/'.$this->person->id.'/assignments', ['kind' => 'permission', 'permission' => 'inventory.view', 'scope_type' => 'warehouse', 'scope_id' => 99999999, 'reason' => 'Recurso que no existe', 'request_id' => (string) Str::uuid()])->assertNotFound();
        $grant = $this->grant('inventory.view');
        $this->activate();
        DB::table('authorization_permission_assignments')->where('id', $grant['id'])->update(['limits' => 'true']);
        $this->assertFalse(app(AuthorizationService::class)->allows($this->person, 'inventory.view'));
        $this->deleteJson('/api/authorization/users/'.$this->root->id.'/assignments/permission/'.$grant['id'], ['reason' => 'No pertenece al destino'])->assertNotFound();
    }

    public function test_managed_roles_use_conservative_canonical_ceiling_without_changing_legacy_profile(): void
    {
        $this->grant('warehouse_manager');
        $this->activate();
        $auth = app(AuthorizationService::class);
        $this->assertFalse($auth->allows($this->person, 'products.manage'));
        $this->assertTrue($auth->allows($this->person, 'events.preparation.edit'));
        DB::table('user_permission_denials')->insert(['user_id' => $this->person->id, 'permission' => 'events.prepare']);
        $this->assertFalse($auth->allows($this->person, 'events.preparation.edit'));
        $legacy = User::factory()->create(['role_id' => Role::where('canonical_key', 'warehouse_manager')->value('id'), 'phone' => '3125550205']);
        $this->assertTrue($auth->allows($legacy, 'products.manage'));
        $this->actingAs($this->root, 'api')->putJson('/api/authorization/users/'.$this->person->id, ['name' => $this->person->name, 'email' => $this->person->email, 'phone' => $this->person->phone, 'status' => 'active', 'roles' => [Role::firstOrCreate(['name' => 'admin'])->id], 'reason' => 'No volver al editor legado'])->assertUnprocessable();
    }

    public function test_temporary_root_cannot_replace_the_last_permanent_recovery_path(): void
    {
        $this->grant('root', ['expires_at' => now()->addHour()->toIso8601String()], $this->root);
        $this->postJson('/api/authorization/users/'.$this->root->id.'/activate-scoped', ['reason' => 'No perder la recuperación'])->assertUnprocessable();
        $this->assertDatabaseHas('users', ['id' => $this->root->id, 'authorization_version' => 1]);
        $this->assertFalse(Gate::forUser($this->root)->allows('scoped-access', ['inventory.view', AccessContext::resource('warehouse', $this->matriz)]));
    }

    public function test_people_picker_preserves_caller_filters_for_both_legacy_and_managed_accounts(): void
    {
        $this->grant('technician');
        $this->activate();
        $auth = app(AuthorizationService::class);
        $this->assertTrue($auth->usersWithPermission('mobile.receive')->whereKey($this->person->id)->exists());
        $this->assertTrue($auth->usersWithPermission('mobile.receive')->whereKey($this->root->id)->exists());
        $this->assertFalse($auth->usersWithPermission('mobile.receive')->where('users.id', -1)->exists());
        $this->assertSame([$this->person->id], $auth->usersWithPermission('mobile.receive')->whereKey($this->person->id)->pluck('users.id')->all());
    }

    public function test_mobile_override_cannot_restore_a_legacy_grant_after_scoped_revocation(): void
    {
        DB::table('users')->where('id', $this->person->id)->update(['role_id' => Role::firstOrCreate(['name' => 'admin'])->id]);
        DB::table('inventory_permissions')->insert(['user_id' => $this->person->id, 'permission' => 'mobile.override']);
        $this->person->refresh();
        $service = app(\App\Services\Mobile\TechnicianEventService::class);
        $this->assertTrue($service->canOverride($this->person));
        $this->grant('technician');
        $override = $this->grant('mobile.override');
        $this->activate();
        $this->assertTrue($service->canOverride($this->person));
        $this->deleteJson('/api/authorization/users/'.$this->person->id.'/assignments/permission/'.$override['id'], ['reason' => 'No recuperar el permiso legado'])->assertOk();
        $this->assertFalse($service->canOverride($this->person));
        $this->assertTrue(app(AuthorizationService::class)->allows($this->person, 'mobile.receive'));
    }
}
