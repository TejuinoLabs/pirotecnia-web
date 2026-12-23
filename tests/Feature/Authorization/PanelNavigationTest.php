<?php

namespace Tests\Feature\Authorization;

use App\Models\Role;
use App\Models\User;
use App\Services\Authorization\AuthorizationService;
use App\Services\Panel\PanelNavigation;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Tests\TestCase;

class PanelNavigationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        $role = Role::create(['name' => 'admin']);
        $this->admin = User::factory()->create(['phone' => (string) random_int(3120000000, 3129999999), 'role_id' => $role->id]);
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
    }

    private function navigation(User $user, string $uri = '/home'): array
    {
        return app(PanelNavigation::class)->build($user, Request::create($uri));
    }

    private function items(array $navigation)
    {
        return collect($navigation['groups'])->flatMap(fn ($g) => $g['items']);
    }

    public function test_every_existing_web_module_is_reachable_once_and_mobile_contract_stays_flat(): void
    {
        $nav = $this->navigation($this->admin);
        $items = $this->items($nav);
        $this->assertCount($items->count(), $items->pluck('href')->unique());
        // Assigned work and earnings intentionally share the existing /workspace web destination.
        foreach (app(AuthorizationService::class)->modules($this->admin) as $module) {
            $this->assertTrue($items->contains('id', in_array($module['id'], ['assigned', 'earnings'], true) ? 'workspace' : $module['id']), $module['id']);
            $this->assertArrayHasKey('web_path', $module);
            $this->assertArrayNotHasKey('items', $module);
        }
        $this->actingAs($this->admin);
        foreach ($items as $item) {
            $response = $this->get($item['href']);
            $this->assertTrue($response->isSuccessful(), $item['id'].' '.$response->status());
        }
    }

    public function test_shell_identifies_the_module_and_exposes_an_accessible_content_shortcut(): void
    {
        $this->actingAs($this->admin)->get('/settings')->assertOk()
            ->assertSee('<title>Configuración · Pirotecnia San Rafael</title>', false)
            ->assertSee('href="#main-content"', false)
            ->assertSee('id="main-content" tabindex="-1"', false)
            ->assertSee('type="submit" aria-label="Buscar"', false);
    }

    public function test_active_route_uses_specific_catalog_query_and_legacy_alias(): void
    {
        foreach (['/settings/products?catalog_section=families' => 'families', '/settings/products?catalog_section=terms' => 'terms', '/settings/products?catalog_section[]=terms' => 'products', '/settings/products/import' => 'transfer', '/settings/products/42/edit' => 'products', '/settings/packages/42/edit' => 'packages', '/settings/product-price-matrix' => 'prices', '/panel/events/preparations' => 'preparations'] as $url => $id) {
            $items = $this->items($this->navigation($this->admin, $url))->where('active', true);
            $this->assertSame([$id], $items->pluck('id')->values()->all(), $url);
        }
    }

    public function test_effective_denials_and_custom_grants_filter_groups_without_changing_server_authorization(): void
    {
        $cashier = User::factory()->create(['phone' => (string) random_int(3120000000, 3129999999), 'role_id' => Role::where('name', 'cashier')->value('id')]);
        $this->assertSame(['workspace', 'cashier'], $this->items($this->navigation($cashier))->pluck('id')->all());
        $this->assertSame([], $this->navigation($cashier)['settings']);
        $this->actingAs($cashier)->get('/settings')->assertForbidden();
        $this->get('/settings/products')->assertForbidden();
        DB::table('user_permission_denials')->insert(['user_id' => $cashier->id, 'permission' => 'sales.view_own']);
        $this->assertSame(['general'], array_column($this->navigation($cashier)['groups'], 'id'));
        DB::table('inventory_permissions')->insert(['user_id' => $cashier->id, 'permission' => 'equipment.view']);
        $this->assertTrue($this->items($this->navigation($cashier))->contains('id', 'equipment'));
        $this->get('/settings/equipments')->assertOk();
        DB::table('inventory_permissions')->insert(['user_id' => $cashier->id, 'permission' => 'employees.manage']);
        $this->assertFalse(app(AuthorizationService::class)->allows($cashier, 'employees.view'));
        $this->assertTrue($this->items($this->navigation($cashier))->contains('id', 'employees'));
        $this->get('/panel/employees')->assertOk();
    }

    public function test_settings_has_only_support_options_and_preserves_all_routes(): void
    {
        $nav = $this->navigation($this->admin, '/settings');
        $this->assertSame(['general', 'commercial', 'catalogue', 'inventory', 'events', 'staff'], array_column($nav['settings'], 'id'));
        $settings = collect($nav['settings'])->flatMap(fn ($g) => $g['items']);
        $this->assertEmpty($settings->whereIn('id', ['products', 'packages', 'equipment']));
        $this->actingAs($this->admin)->get('/settings')->assertOk()->assertSee('Catálogo')->assertSee('Opciones heredadas')->assertDontSee('registros');
        foreach ($settings as $item) {
            $response = $this->get($item['href']);
            $this->assertTrue($response->isSuccessful(), $item['id'].' '.$response->status());
        }
    }

    public function test_commercial_membership_retains_scoped_access_without_granting_global_modules(): void
    {
        $partner = User::factory()->create(['phone' => '3121000111', 'role_id' => Role::where('name', 'commercial_partner')->value('id')]);
        $account = DB::table('commercial_accounts')->insertGetId(['name' => 'Puesto de prueba', 'type' => 'stand', 'principal_id' => $this->admin->id, 'created_by' => $this->admin->id]);
        DB::table('commercial_members')->insert(['account_id' => $account, 'user_id' => $partner->id]);
        $this->assertSame(['workspace', 'commercial'], $this->items($this->navigation($partner))->pluck('id')->all());
        $this->actingAs($partner)->get('/commercial')->assertOk();
        $this->get('/settings')->assertForbidden();
        DB::table('commercial_members')->where('user_id', $partner->id)->update(['active' => false]);
        $this->assertSame(['workspace'], $this->items($this->navigation($partner))->pluck('id')->all());
    }

    public function test_each_default_role_has_only_reachable_links_and_no_empty_groups(): void
    {
        foreach (Role::all() as $role) {
            $user = User::factory()->create(['phone' => (string) random_int(3120000000, 3129999999), 'role_id' => $role->id]);
            $nav = $this->navigation($user);
            $this->actingAs($user);
            foreach ($nav['groups'] as $group) {
                $this->assertNotEmpty($group['items'], $role->name);
                foreach ($group['items'] as $item) {
                    $response = $this->get($item['href']);
                    $this->assertTrue($response->isSuccessful(), $item['id'].' '.$response->status());
                }
            }
        }
    }
}
