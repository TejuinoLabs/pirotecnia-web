<?php

namespace Tests\Feature\Inventory;

use App\Models\Role;
use App\Models\User;
use App\Services\Inventory\InventoryDashboardService;
use App\Services\Inventory\InventoryData;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class InventoryWorkspaceTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $role = Role::create(['name' => 'admin']);
        $this->admin = User::factory()->create(['role_id' => $role->id, 'phone' => '3120000001']);
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        $this->actingAs($this->admin);
    }

    public function test_stock_focuses_on_existing_routes_without_calculating_the_global_overview(): void
    {
        $this->mock(InventoryDashboardService::class)->shouldNotReceive('summary');
        $this->get('/panel/inventories')->assertOk()->assertViewHas('summary', null)->assertViewHas('criticalProducts', null)
            ->assertSee('Existencias')->assertSee('Movimientos y Kardex')->assertSee('Necesidades de inventario')->assertSee('Transferencias')->assertSee('Conciliación')->assertSee('Auditoría')->assertSee('Resumen')
            ->assertDontSee('Indicadores generales de todas las áreas')->assertDontSee('Movimientos recientes');
        $this->get('/panel/inventories?stock_state=reconciliation')->assertOk()->assertViewHas('inventoryOverview', false);
        foreach (['/inventory/kardex', '/inventory/needs', '/inventory/transfers', '/inventory/audit'] as $url) {
            $this->get($url)->assertOk();
        }
    }

    public function test_overview_retains_global_indicators_and_the_original_critical_page_url(): void
    {
        $this->get('/panel/inventories?view=summary')->assertOk()->assertViewHas('inventoryOverview', true)->assertViewHas('summary', fn ($s) => array_key_exists('in_transit_stock', $s))
            ->assertSee('Productos críticos')->assertSee('Eventos con riesgo')->assertSee('Movimientos recientes')->assertSee('En consignación');
        $this->get('/panel/inventories?critical_page=1')->assertOk()->assertViewHas('inventoryOverview', true);
    }

    public function test_scoped_warehouse_has_no_global_overview_and_keeps_location_authorization(): void
    {
        $user = User::factory()->create(['role_id' => Role::where('name', 'warehouse_manager')->value('id'), 'phone' => '3120000002']);
        $one = InventoryData::insert('inventory_locations', ['name' => 'Autorizado', 'code' => 'SCOPE-ONE', 'type' => 'warehouse']);
        $two = InventoryData::insert('inventory_locations', ['name' => 'Ajeno', 'code' => 'SCOPE-TWO', 'type' => 'warehouse']);
        DB::table('authorization_scopes')->insert(['user_id' => $user->id, 'kind' => 'warehouse', 'resource_id' => $one]);
        $this->actingAs($user)->get('/panel/inventories?view=summary')->assertOk()->assertViewHas('summary', null)->assertViewHas('inventoryOverview', false)->assertViewHas('inventoryRestricted', true)
            ->assertViewHas('catalogs', fn ($c) => collect($c['inventory_locations'])->pluck('id')->all() === [$one])
            ->assertDontSee('Vista general · todas las áreas')->assertDontSee('Resumen</a>', false);
        $this->getJson('/inventory/operations/inventory?location_id='.$two)->assertNotFound();
    }

    public function test_read_only_and_audit_users_keep_server_side_operation_boundaries(): void
    {
        $role = Role::create(['name' => 'inventory_reader', 'permissions_configured' => true]);
        $reader = User::factory()->create(['role_id' => $role->id, 'phone' => '3120000003']);
        DB::table('inventory_permissions')->insert(['user_id' => $reader->id, 'permission' => 'inventory.view']);
        $this->actingAs($reader)->get('/panel/inventories')->assertOk()->assertViewHas('permissions', fn ($p) => ! in_array('inventory.adjust', $p) && ! in_array('products.manage', $p));
        $this->postJson('/inventory/operations/inventory/counts', [])->assertForbidden();
        $this->putJson('/inventory/operations/inventory/minimums', [])->assertForbidden();
        $audit = User::factory()->create(['role_id' => Role::where('name', 'compliance_manager')->value('id'), 'phone' => '3120000004']);
        $this->actingAs($audit)->get('/inventory/audit')->assertOk()->assertViewHas('inventorySummaryAllowed', false);
        $this->get('/panel/inventories')->assertForbidden();
    }
}
