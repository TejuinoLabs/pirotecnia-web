<?php

namespace Tests\Feature\Authorization;

use App\Models\Event;
use App\Models\Role;
use App\Models\User;
use App\Services\Authorization\AccessContext;
use App\Services\Authorization\AuthorizationService;
use Database\Seeders\AuthorizationSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class UnifiedPanelNavigationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $this->admin = User::factory()->create(['role_id' => Role::firstOrCreate(['name' => 'admin'])->id, 'phone' => '3125556100']);
        $this->seed(AuthorizationSeeder::class);
        $this->actingAs($this->admin, 'api');
    }

    private function warehouse(string $code): int
    {
        return DB::table('inventory_locations')->insertGetId(['name' => 'Almacén ficticio '.$code, 'code' => $code, 'type' => 'warehouse', 'active' => true]);
    }

    private function grant(User $user, string $permission, string $scope, int $id, array $extra = []): void
    {
        DB::table('authorization_permission_assignments')->insert(array_merge(['user_id' => $user->id, 'permission' => $permission, 'scope_type' => $scope, 'scope_id' => $id, 'granted_by' => $this->admin->id, 'reason' => 'Verificación ficticia de panel unificado', 'request_id' => (string) Str::uuid(), 'payload_hash' => str_repeat('a', 64)], $extra));
    }

    public function test_staff_has_one_panel_without_workspace_tabs_or_global_resource_selector(): void
    {
        $this->warehouse('UNIFIED-A');
        $this->warehouse('UNIFIED-B');
        $profile = $this->getJson('/api/me/authorization')->assertOk()->json('data');
        $this->assertSame(['global'], array_column($profile['workspaces'], 'id'));
        $this->assertGreaterThan(1, count($profile['contexts'])); // Existing clients retain their filters.
        $this->actingAs($this->admin, 'web')->get('/workspace')->assertOk()->assertSee('Panel interno')->assertSee('Punto de venta')->assertSee('Inventario y equipos')->assertDontSee('Contexto activo')->assertDontSee('Cambiar contexto')->assertDontSee('space=')->assertDontSee('Mi cuenta personal')->assertDontSee('id="module-scope"', false);
    }

    public function test_scoped_functions_share_one_menu_without_promoting_grants_or_limits(): void
    {
        $warehouse = $this->warehouse('UNIFIED-C');
        $foreign = $this->warehouse('UNIFIED-D');
        $person = User::factory()->create(['role_id' => Role::where('name', 'user')->value('id'), 'phone' => '3125556101', 'authorization_version' => 2]);
        $event = Event::forceCreate(['date' => now()->toDateString(), 'event_date' => now()->addDay(), 'client_name' => 'Cliente ficticio', 'phone' => '3125556199', 'event_address' => 'Sitio ficticio', 'status' => 'confirmed', 'inventory_location_id' => $foreign]);
        $this->grant($person, 'events.preparation.view', 'warehouse', $warehouse);
        $this->grant($person, 'events.view_assigned', 'event', $event->id);
        $this->grant($person, 'events.prices.update', 'warehouse', $warehouse, ['limits' => json_encode(['amount_cents' => 100])]);
        $this->actingAs($person, 'api');
        $profile = $this->getJson('/api/me/authorization')->assertOk()->json('data');
        $this->assertSame(['global'], array_column($profile['workspaces'], 'id'));
        $this->assertSame('global', $profile['active_context']);
        $global = collect($profile['contexts'])->firstWhere('id', 'global');
        $modules = array_column($global['modules'], 'id');
        $this->assertContains('event-operations', $modules);
        $this->assertContains('assigned', $modules);
        $this->assertSame(count($modules), count(array_unique($modules)));
        $this->assertNotContains('events.prices.update', $global['contextual_permissions']);
        $this->assertSame([], $profile['permissions']);
        $auth = app(AuthorizationService::class);
        $this->assertFalse($auth->allows($person, 'events.preparation.view'));
        $this->assertTrue($auth->allows($person, 'events.preparation.view', new AccessContext('warehouse', $warehouse)));
        $this->getJson('/api/events/'.$event->id.'/preparation')->assertForbidden();
        DB::table('authorization_permission_assignments')->where('user_id', $person->id)->where('permission', 'events.preparation.view')->update(['revoked_at' => now()]);
        $updated = $this->getJson('/api/me/authorization')->assertOk()->json('data');
        $this->assertNotContains('event-operations', array_column(collect($updated['contexts'])->firstWhere('id', 'global')['modules'], 'id'));
    }

    public function test_only_real_customer_and_company_links_create_account_switches(): void
    {
        $customerRole = Role::where('name', 'website_customer')->firstOrFail();
        $other = User::factory()->create(['role_id' => $customerRole->id, 'phone' => '3125556102']);
        foreach ([[$this->admin, 'Empresa propia ficticia'], [$other, 'Empresa ajena ficticia']] as [$principal,$name]) {
            $accounts[] = $this->postJson('/api/commercial/accounts', ['name' => $name, 'type' => 'distributor', 'mode' => 'consignment', 'principal_id' => $principal->id, 'active' => true, 'authorization' => 'approved'])->assertCreated()->json('data.id');
        }
        DB::table('website_profiles')->insert(['user_id' => $this->admin->id, 'public_registration' => true, 'created_at' => now(), 'updated_at' => now()]);
        $profile = $this->getJson('/api/me/authorization')->assertOk()->json('data');
        $this->assertSame(['global', 'personal', 'commercial_account:'.$accounts[0]], array_column($profile['workspaces'], 'id'));
        $this->assertNotContains('commercial_account:'.$accounts[1], array_column($profile['workspaces'], 'id'));
        $this->withHeader('X-Access-Context', 'commercial_account:'.$accounts[0])->getJson('/api/commercial/accounts/'.$accounts[1])->assertNotFound();
        $this->withHeader('X-Access-Context', 'personal')->getJson('/api/events')->assertForbidden();
    }

    public function test_resource_filter_stays_in_the_module_and_rejects_external_return_paths(): void
    {
        $warehouse = $this->warehouse('UNIFIED-E');
        $this->actingAs($this->admin, 'web');
        foreach (['https://example.com', 'https:/inventory', '//example.com/inventory', '/\\example.com/inventory', '/%2f%2fexample.com', '/inventory/%5cexample.com'] as $destination) {
            $this->withSession(['access_context.'.$this->admin->id => 'global'])->post('/workspace/context', ['context' => 'warehouse:'.$warehouse, 'return_to' => $destination])->assertStatus(422)->assertSessionHas('access_context.'.$this->admin->id, 'global');
        }
        $destination = '/panel/events/operations';
        $this->post('/workspace/context', ['context' => 'warehouse:'.$warehouse, 'return_to' => $destination])->assertRedirect($destination);
        $this->get($destination)->assertOk()->assertSee('id="module-scope"', false)->assertSee('Aplicar filtro')->assertDontSee('Contexto activo');
        $this->get('/workspace')->assertOk()->assertSee('Punto de venta')->assertDontSee('id="module-scope"',false);
        $this->post('/workspace/context',['context' => 'global', 'return_to' => $destination])->assertRedirect($destination);
    }
}
