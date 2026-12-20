<?php

namespace Tests\Feature\Authorization;

use App\Models\Role;
use App\Models\User;
use App\Services\Authorization\AuthorizationService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class NavigationContextTest extends TestCase
{
    use RefreshDatabase;

    private User $actor;

    protected function setUp(): void
    {
        parent::setUp();
        $role = Role::firstOrCreate(['name' => 'admin']);
        $this->actor = User::factory()->create(['role_id' => $role->id, 'phone' => '3125550361']);
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        $this->actingAs($this->actor, 'api');
    }

    public function test_contract_is_additive_and_context_selection_does_not_change_revision(): void
    {
        $normal = $this->getJson('/api/me/authorization')->assertOk()->assertHeader('Cache-Control', 'no-store, private')->json('data');
        foreach (['roles', 'permissions', 'modules', 'commercial_accounts', 'revision', 'access_version', 'contexts', 'active_context'] as $key) {
            $this->assertArrayHasKey($key, $normal);
        }
        $personal = $this->withHeader('X-Access-Context', 'personal')->getJson('/api/me/authorization')->assertOk()->json('data');
        $this->assertSame($normal['revision'], $personal['revision']);
        $this->assertSame('personal', $personal['active_context']);
        $this->assertSame([], collect($personal['contexts'])->firstWhere('id', 'personal')['permissions']);
    }

    public function test_scoped_capabilities_do_not_become_global_or_expose_another_users_scopes(): void
    {
        $user = User::factory()->create(['role_id' => $this->actor->role_id, 'phone' => '3125550362', 'authorization_version' => 2]);
        $location = DB::table('inventory_locations')->insertGetId(['name' => 'Sucursal ficticia', 'code' => 'CTX-1', 'type' => 'warehouse', 'active' => true]);
        DB::table('authorization_permission_assignments')->insert(['user_id' => $user->id, 'permission' => 'inventory.view', 'scope_type' => 'warehouse', 'scope_id' => $location, 'granted_by' => $this->actor->id, 'reason' => 'Concesión de prueba', 'request_id' => (string) Str::uuid(), 'payload_hash' => str_repeat('a', 64)]);
        $this->actingAs($user, 'api');
        $data = $this->getJson('/api/me/authorization')->assertOk()->json('data');
        $this->assertNotContains('inventory.view', $data['permissions']);
        $scope = collect($data['contexts'])->firstWhere('id', 'warehouse:'.$location);
        $this->assertContains('inventory.view', $scope['permissions']);
        $this->assertSame([], $scope['modules']);
        $this->withHeader('X-Access-Context', 'warehouse:999999')->getJson('/api/authorization/role-options')->assertForbidden();
        DB::table('authorization_permission_assignments')->where('user_id', $user->id)->update(['revoked_at' => now()]);
        $this->withHeader('X-Access-Context', 'warehouse:'.$location)->postJson('/api/authorization/context', ['context' => 'warehouse:'.$location])->assertForbidden();
    }

    public function test_multirole_same_session_has_events_and_warehouse_and_revocation_denies_direct_access(): void
    {
        $user = User::factory()->create(['role_id' => Role::firstOrCreate(['name' => 'warehouse'])->id, 'phone' => '3125550363']);
        DB::table('user_role')->insert(['user_id' => $user->id, 'role_id' => Role::where('name', 'technician')->value('id')]);
        $this->actingAs($user, 'api');
        $contract = $this->getJson('/api/me/authorization')->assertOk()->json('data');
        $this->assertContains('inventory', array_column($contract['modules'], 'id'));
        $this->assertContains('assigned', array_column($contract['modules'], 'id'));
        $this->assertSame(2, count($contract['roles']));
        DB::table('user_permission_denials')->insert(['user_id' => $user->id, 'permission' => 'inventory.view']);
        $new = $this->getJson('/api/me/authorization')->assertOk()->json('data');
        $this->assertNotSame($contract['revision'], $new['revision']);
        $this->assertNotContains('inventory', array_column($new['modules'], 'id'));
        $this->withHeader('X-Access-Context', 'global')->withHeader('X-Access-Revision', $contract['revision'])->postJson('/api/authorization/context', ['context' => 'global'])->assertOk();
        $this->postJson('/api/inventory/adjustments', [])->assertForbidden();
    }

    public function test_personal_context_blocks_internal_routes_even_for_admin_and_old_tab_cannot_use_next_identity(): void
    {
        $this->actingAs($this->actor);
        $this->post('/workspace/context', ['context' => 'personal'])->assertRedirect('/workspace');
        $this->get('/workspace')->assertOk()->assertSee('Mi cuenta de cliente');
        $this->get('/settings')->assertForbidden();
        $this->post('/workspace/context', ['context' => 'global'])->assertRedirect('/workspace');
        $this->get('/settings')->assertOk();
        $this->withSession(['access_context.'.$this->actor->id => 'warehouse:999999'])->get('/workspace')->assertOk()->assertSessionHas('access_context.'.$this->actor->id, 'global');
        $this->get('/settings')->assertOk();
        $this->withHeader('X-Access-User', '99999')->postJson('/inventory/operations/authorization/context', ['context' => 'personal'])->assertUnauthorized();
    }

    public function test_company_context_narrows_accounts_and_removes_internal_staff_actions(): void
    {
        $ids = [];
        foreach (['Empresa ficticia A', 'Empresa ficticia B'] as $name) {
            $ids[] = $this->postJson('/api/commercial/accounts', ['name' => $name, 'type' => 'distributor', 'mode' => 'consignment', 'principal_id' => $this->actor->id, 'active' => true, 'authorization' => 'approved'])->assertCreated()->json('data.id');
        }
        $profile = $this->getJson('/api/me/authorization')->assertOk()->json('data');
        $this->withHeader('X-Access-Context', 'commercial_account:'.$ids[0]);
        $context = $this->getJson('/api/commercial/accounts/context')->assertOk()->json('data');
        $this->assertFalse($context['can_manage']);
        $this->assertTrue($context['commercial_only']);
        $this->assertNull($context['users']);
        $this->getJson('/api/commercial/accounts/'.$ids[1])->assertNotFound();
        $this->postJson('/api/commercial/accounts', [])->assertForbidden();
        $this->assertSame($profile['revision'], $this->getJson('/api/me/authorization')->assertOk()->json('data.revision'));
        DB::table('commercial_members')->where('account_id', $ids[0])->where('user_id', $this->actor->id)->update(['active' => false]);
        $this->getJson('/api/commercial/accounts/'.$ids[0])->assertForbidden();
    }

    public function test_limited_grants_remain_separate_capabilities_not_flat_permissions(): void
    {
        $user = User::factory()->create(['role_id' => $this->actor->role_id, 'phone' => '3125550364', 'authorization_version' => 2]);
        foreach ([1000, 2000] as $limit) {
            DB::table('authorization_permission_assignments')->insert(['user_id' => $user->id, 'permission' => 'sales.price.override', 'scope_type' => 'global', 'limits' => json_encode(['discount_cents' => $limit]), 'granted_by' => $this->actor->id, 'reason' => 'Facultad limitada de prueba', 'request_id' => (string) Str::uuid(), 'payload_hash' => str_repeat('b', 64)]);
        }
        $this->actingAs($user, 'api');
        $data = $this->getJson('/api/me/authorization')->assertOk()->json('data');
        $this->assertNotContains('sales.price.override', $data['permissions']);
        $global = collect($data['contexts'])->firstWhere('id', 'global');
        $this->assertSame([1000, 2000], array_column(array_column($global['capabilities'], 'limits'), 'discount_cents'));
        $this->assertSame([], $global['permissions']);
    }

    public function test_selected_warehouse_and_sale_location_only_narrow_existing_access(): void
    {
        $ids = [];
        foreach (['CTX-A', 'CTX-B'] as $code) {
            $ids[] = DB::table('inventory_locations')->insertGetId(['name' => $code, 'code' => $code, 'type' => 'warehouse', 'active' => true]);
        }
        $this->withHeader('X-Access-Context', 'warehouse:'.$ids[0])->getJson('/api/inventory')->assertOk();
        $this->assertSame([$ids[0]], app(\App\Services\AuthorizationScopes\WarehouseScope::class)->ids($this->actor));
        $this->getJson('/api/inventory?location_id='.$ids[1])->assertNotFound();
        $this->withHeader('X-Access-Context', 'sale_location:'.$ids[0])->getJson('/api/cashier/context')->assertOk()->assertJsonPath('data.selected_location_id', $ids[0]);
        $this->getJson('/api/cashier/context?location_id='.$ids[1])->assertNotFound();
    }

    public function test_stale_revision_rejects_pending_write_before_mutation(): void
    {
        $revision = app(AuthorizationService::class)->contract($this->actor)['revision'];
        DB::table('user_permission_denials')->insert(['user_id' => $this->actor->id, 'permission' => 'inventory.adjust']);
        $this->withHeaders(['X-Access-Context' => 'global', 'X-Access-Revision' => $revision])
            ->postJson('/api/inventory/adjustments', [])->assertForbidden();
        $this->assertDatabaseCount('inventory_movements', 0);
    }
}
