<?php

namespace Tests\Feature\Authorization;

use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\Authorization\AuthorizationService;
use App\Services\Inventory\InventoryData as Data;
use App\Services\Inventory\InventoryMovementService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Tests\TestCase;

class AuthorizationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    protected function setUp(): void
    {
        parent::setUp();
        Role::create(['name' => 'admin']);
        $this->admin = User::factory()->create(['role_id' => 1, 'phone' => '3120000001']);
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        $this->actingAs($this->admin, 'api');
    }

    private function user(string $role): User
    {
        return User::factory()->create(['role_id' => Role::where('name', $role)->value('id'), 'phone' => '312'.random_int(1000000, 9999999)]);
    }

    private function payload(User $user, array $extra = []): array
    {
        return array_replace(['name' => $user->name, 'email' => $user->email, 'phone' => $user->phone, 'status' => 'active', 'reason' => 'Revisión de facultades autorizada'], $extra);
    }

    private function auth(): AuthorizationService
    {
        return app(AuthorizationService::class);
    }

    public function test_web_design_keeps_original_shell_and_isolates_pos_styles(): void
    {
        $this->actingAs($this->admin, 'web');
        $this->get('/cashier')->assertOk()->assertSee('id="app-sidebar"', false)->assertSee('bg-primary-900', false)->assertSee('cashier-pos', false)->assertSee('class="pos"', false);
        $this->get('/home')->assertOk()->assertSee('id="app-sidebar"', false)->assertSee('bg-primary-900', false)->assertDontSee('cashier-pos', false);
        \Illuminate\Support\Facades\Auth::guard('web')->logout();
        $this->get('/login')->assertOk()->assertSee('md:w-1/2', false)->assertSee('login-accessible', false)->assertSee('data-password-toggle', false)->assertDontSee('cashier-pos', false);
    }

    public function test_profiles_and_seeder_preserve_ids_assignments_and_explicit_customizations(): void
    {
        $u = $this->user('technician');
        $id = $u->role_id;
        $before = Role::count();
        DB::table('role_permissions')->where('role_id', $id)->where('permission', 'mobile.close')->delete();
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        $this->assertSame($before, Role::count());
        $this->assertSame($id, $u->fresh()->role_id);
        $this->assertFalse($this->auth()->allows($u, 'mobile.close'));
        $this->assertTrue($this->auth()->allows($u, 'events.view_assigned'));
        foreach (['admin', 'operations_manager', 'warehouse_manager', 'technician', 'cashier', 'finance_manager', 'commercial_partner', 'maintenance_manager', 'compliance_manager'] as $name) {
            $this->assertDatabaseHas('roles', ['name' => $name]);
        }
    }

    public function test_union_direct_grants_denials_and_revocation_are_current(): void
    {
        $u = $this->user('operations_manager');
        $u->roles()->attach(Role::where('name', 'warehouse_manager')->value('id'));
        $this->assertTrue($this->auth()->allows($u, 'events.manage'));
        $this->assertTrue($this->auth()->allows($u, 'inventory.dispatch'));
        $this->assertFalse($this->auth()->allows($u, 'commercial.finance'));
        DB::table('inventory_permissions')->insert(['user_id' => $u->id, 'permission' => 'commercial.finance']);
        $this->assertTrue($this->auth()->allows($u, 'commercial.finance'));
        DB::table('user_permission_denials')->insert(['user_id' => $u->id, 'permission' => 'events.manage']);
        $this->assertFalse($this->auth()->allows($u, 'events.manage'));
        DB::table('roles')->where('name', 'warehouse_manager')->update(['active' => false]);
        $this->assertFalse($this->auth()->allows($u, 'inventory.dispatch'));
    }

    public function test_current_contract_and_revocation_with_active_session(): void
    {
        $u = $this->user('operations_manager');
        $this->actingAs($u, 'api')->getJson('/api/me/authorization')->assertOk()->assertJsonPath('data.roles.0.name', 'operations_manager');
        $this->getJson('/api/events')->assertOk();
        DB::table('user_permission_denials')->insert(['user_id' => $u->id, 'permission' => 'events.view']);
        $this->getJson('/api/events')->assertForbidden();
        DB::table('users')->where('id', $u->id)->update(['status' => 'inactive']);
        $this->getJson('/api/profile')->assertForbidden();
    }

    public function test_last_admin_cannot_be_disabled_or_denied_authorization(): void
    {
        $url = '/api/authorization/users/'.$this->admin->id;
        $this->putJson($url, $this->payload($this->admin, ['status' => 'inactive']))->assertUnprocessable();
        $this->putJson($url, $this->payload($this->admin, ['denials' => ['permissions.assign']]))->assertUnprocessable();
        $this->assertSame('active', $this->admin->fresh()->status);
        $this->assertDatabaseCount('user_permission_denials', 0);
    }

    public function test_admin_user_changes_multi_roles_scopes_and_audit_hide_password(): void
    {
        $u = $this->user('technician');
        $roles = Role::whereIn('name', ['technician', 'operations_manager'])->pluck('id')->all();
        $this->putJson('/api/authorization/users/'.$u->id, $this->payload($u, ['roles' => $roles, 'permissions' => ['audit.view'], 'denials' => ['events.manage'], 'password' => 'SafeNewPassword123']))->assertOk();
        $this->assertCount(2, $this->auth()->roles($u));
        $this->assertTrue($this->auth()->allows($u, 'audit.view'));
        $this->assertFalse($this->auth()->allows($u, 'events.manage'));
        $row = DB::table('inventory_audits')->where('action', 'authorization_user_saved')->first();
        $this->assertStringNotContainsString('SafeNewPassword', $row->new_values);
        $this->assertNotNull($row->request_id);
    }

    public function test_delegated_actor_cannot_grant_or_reset_superior_account(): void
    {
        $u = $this->user('technician');
        foreach (['users.update', 'roles.manage', 'permissions.assign'] as $p) {
            DB::table('inventory_permissions')->insert(['user_id' => $u->id, 'permission' => $p]);
        }
        $this->actingAs($u, 'api')->putJson('/api/authorization/users/'.$this->admin->id, $this->payload($this->admin, ['password' => 'EscalationPassword']))->assertForbidden();
        $this->postJson('/api/authorization/roles', ['name' => 'escalated', 'active' => true, 'permissions' => ['commercial.finance'], 'reason' => 'Intento sin facultades'])->assertForbidden();
    }

    public function test_direct_web_user_creation_and_settings_are_denied_to_partner(): void
    {
        $u = $this->user('commercial_partner');
        $this->actingAs($u)->post('/panel/users', ['name' => 'Escalado', 'email' => 'escape@example.com', 'password' => 'secret123'])->assertForbidden();
        $this->get('/settings/setup')->assertForbidden();
        $this->get('/authorization')->assertForbidden();
        $this->assertDatabaseMissing('users', ['email' => 'escape@example.com']);
    }

    public function test_public_event_document_now_requires_authentication(): void
    {
        $this->app['auth']->forgetGuards();
        $this->get('/eventDetails/999')->assertRedirect('/login');
    }

    private function stock(): array
    {
        Data::insert('product_roles', ['id' => 1, 'name' => 'Mercancía']);
        $p = new Product;
        $p->forceFill(['name' => 'Artículo autorizado', 'description' => '', 'product_role_id' => 1, 'unit' => 'pz', 'requires_document_review' => false, 'is_sellable' => true, 'sale_price' => '25.50'])->save();
        $l = Data::insert('inventory_locations', ['name' => 'Punto', 'code' => 'POINT', 'type' => 'stand']);
        app(InventoryMovementService::class)->record($p->id, 100, null, $l, 'adjustment_in', $this->admin->id, 'Existencias iniciales');

        return [$p->id, $l];
    }

    public function test_cashier_price_scope_history_and_independent_cancellation(): void
    {
        [$p,$l] = $this->stock();
        $u = $this->user('cashier');
        $other = $this->user('cashier');
        DB::table('authorization_scopes')->insert(['user_id' => $u->id, 'kind' => 'sale_location', 'resource_id' => $l]);
        $body = ['request_id' => (string) Str::uuid(), 'date' => now(config('mobile.event_timezone'))->toDateString(), 'client_name' => 'Cliente real', 'warehouse_location_id' => $l, 'method' => 'cash', 'physical_stock_confirmed' => true, 'items' => [['product_id' => $p, 'quantity' => '2']]];
        $this->actingAs($u, 'api');
        $catalog = $this->getJson('/api/cashier/context')->assertOk()->assertJsonPath('data.products.data.0.id', $p)->assertJsonPath('data.products.data.0.image_url', null)->assertJsonPath('data.products.data.0.unit_price', '25.50')->json('data.products.data.0');
        $this->assertArrayHasKey('variant', $catalog);
        $this->assertArrayHasKey('status_label', $catalog);
        $this->assertArrayNotHasKey('cost_price', $catalog);
        $changedPrice = $body + ['expected_total_cents' => 5000];
        $this->postJson('/api/cashier/sales', $changedPrice)->assertUnprocessable();
        $this->assertDatabaseCount('cashier_receipts', 0);
        $body['expected_total_cents'] = 5100;
        $r = $this->postJson('/api/cashier/sales', $body)->assertCreated()->assertJsonPath('data.receipt.amount_cents', 5100)->json('data');
        $this->postJson('/api/cashier/sales', $body)->assertCreated()->assertJsonPath('data.sale.id', $r['sale']['id']);
        $bad = $body;
        $bad['request_id'] = (string) Str::uuid();
        $bad['items'][0]['unit_price'] = '0.01';
        $this->postJson('/api/cashier/sales', $bad)->assertUnprocessable();
        $this->getJson('/api/sales')->assertForbidden();
        $this->getJson('/api/products')->assertForbidden();
        $this->actingAs($other, 'api')->getJson('/api/cashier/sales/'.$r['sale']['id'])->assertNotFound();
        $this->actingAs($u, 'api');
        $req = $this->postJson('/api/cashier/sales/'.$r['sale']['id'].'/cancellation-requests', ['request_id' => (string) Str::uuid(), 'reason' => 'Error de operación documentado'])->assertOk()->json('data');
        DB::table('inventory_permissions')->insert(['user_id' => $u->id, 'permission' => 'sales.cancel.approve']);
        $this->postJson('/api/cashier/cancellation-requests/'.$req['id'].'/approve', ['reason' => 'No puede autorizar su operación'])->assertForbidden();
        $this->actingAs($this->admin, 'api')->postJson('/api/cashier/cancellation-requests/'.$req['id'].'/approve', ['reason' => 'Evidencia revisada por otra persona'])->assertOk();
        $this->assertDatabaseHas('sales', ['id' => $r['sale']['id'], 'status' => 'cancelled']);
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $p, 'location_id' => $l, 'quantity' => 100]);
    }

    public function test_adjustment_draft_and_approval_are_separated_and_warehouse_scoped(): void
    {
        [$p,$l] = $this->stock();
        $u = $this->user('warehouse_manager');
        DB::table('authorization_scopes')->insert(['user_id' => $u->id, 'kind' => 'warehouse', 'resource_id' => $l]);
        $this->actingAs($u, 'api');
        $r = $this->postJson('/api/inventory/adjustment-requests', ['request_id' => (string) Str::uuid(), 'product_id' => $p, 'location_id' => $l, 'quantity' => '98', 'expected_quantity' => '100', 'purpose' => 'correction', 'notes' => 'Conteo físico con diferencia'])->assertCreated()->json('data');
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $p, 'location_id' => $l, 'quantity' => 100]);
        $this->postJson('/api/inventory/counts', ['product_id' => $p, 'location_id' => $l])->assertForbidden();
        DB::table('inventory_permissions')->insert(['user_id' => $u->id, 'permission' => 'inventory.adjustments.approve']);
        $this->postJson('/api/inventory/adjustment-requests/'.$r['id'].'/approve', ['version' => $r['version'], 'reason' => 'Intento de aprobación propia'])->assertUnprocessable();
        $this->actingAs($this->admin, 'api')->postJson('/api/inventory/adjustment-requests/'.$r['id'].'/approve', ['version' => $r['version'], 'reason' => 'Diferencia física revisada'])->assertOk();
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $p, 'location_id' => $l, 'quantity' => 98]);
        $outside = Data::insert('inventory_locations', ['name' => 'Ajeno', 'code' => 'OTHER', 'type' => 'warehouse']);
        $this->actingAs($u, 'api')->getJson('/api/inventory?location_id='.$outside)->assertNotFound();
    }

    public function test_technician_legacy_v2_and_dashboard_all_enforce_assignment(): void
    {
        $u = $this->user('technician');
        $p = \App\Models\Package::create(['name' => 'Servicio', 'description' => '', 'price' => 9999]);
        $events = [];
        foreach (['Propio', 'Ajeno'] as $name) {
            $events[] = \App\Models\Event::create(['package_id' => $p->id, 'date' => now()->toDateString(), 'phone' => '3121000000', 'client_name' => $name, 'event_address' => 'Lugar', 'event_date' => now()->addDay(), 'price' => 9999, 'advance' => 1000]);
        }
        $e = Data::insert('employees', ['user_id' => $u->id, 'name' => 'Técnico', 'email' => $u->email, 'phone' => $u->phone, 'salary' => '800']);
        $events[0]->employees()->attach($e, ['salary' => '900']);
        $this->actingAs($u, 'api')->getJson('/api/event/'.$events[1]->id)->assertForbidden();
        $this->getJson('/api/v2/event/'.$events[1]->id)->assertForbidden();
        $this->getJson('/api/event/'.$events[0]->id)->assertOk()->assertJsonMissingPath('data.price')->assertJsonStructure(['data'=>['pdf_url']])->assertJsonMissingPath('data.advance');
        $this->getJson('/api/v2/event/'.$events[0]->id)->assertOk()->assertJsonMissingPath('price');
        $this->getJson('/api/v2/dashboard')->assertOk()->assertJsonCount(1, 'data')->assertJsonPath('data.0.id', $events[0]->id);
        $this->getJson('/api/events/'.$events[0]->id.'/pdf')->assertForbidden();
    }

    public function test_coordinator_can_create_event_but_not_validate_advance_or_permissions(): void
    {
        [$product,$location] = $this->stock();
        $u = $this->user('operations_manager');
        $this->actingAs($u, 'api')->getJson('/api/products/'.$product)->assertOk()->assertJsonMissingPath('purchase_cost');
        $package = \App\Models\Package::create(['name' => 'Servicio coordinado', 'description' => '', 'price' => 1000]);
        $event = $this->postJson('/api/events', ['date' => now()->toDateString(), 'event_date' => now()->addDay()->toDateTimeString(), 'client_name' => 'Cliente coordinado', 'phone' => '3121000000', 'event_address' => 'Salón', 'package_id' => $package->id])->assertCreated()->json('event.id');
        $technician = $this->user('technician');
        $employee = Data::insert('employees', ['user_id' => $technician->id, 'name' => $technician->name, 'email' => $technician->email, 'phone' => $technician->phone, 'salary' => '100']);
        $this->putJson('/api/admin/events/'.$event.'/employees', ['employee_ids' => [$employee]])->assertOk()->assertJsonPath('employees.0.id', $employee);
        $this->assertDatabaseHas('employee_event', ['event_id' => $event, 'employee_id' => $employee]);
        $this->actingAs($u, 'api')->postJson('/api/event', [])->assertUnprocessable();
        $this->postJson('/api/event', ['advance' => '1000.00'])->assertForbidden();
        $this->getJson('/api/authorization')->assertForbidden();
        $this->postJson('/api/inventory/adjustments', [])->assertForbidden();
        $this->actingAs($this->user('finance_manager'), 'api')->postJson('/api/inventory/counts', [])->assertForbidden();
    }

    public function test_roles_change_immediately_and_essential_roles_are_protected(): void
    {
        $r = $this->postJson('/api/authorization/roles', ['name' => 'custom_reader', 'active' => true, 'permissions' => ['products.view'], 'reason' => 'Lector autorizado de catálogo'])->assertOk()->json('data');
        $u = $this->user('technician');
        $this->putJson('/api/authorization/users/'.$u->id, $this->payload($u, ['roles' => [$r['id']]]))->assertOk();
        $this->assertTrue($this->auth()->allows($u, 'products.view'));
        $this->assertFalse($this->auth()->allows($u, 'mobile.record'));
        $this->putJson('/api/authorization/roles/'.$r['id'], ['name' => 'custom_reader', 'active' => false, 'permissions' => [], 'reason' => 'Acceso terminado por revisión'])->assertOk();
        $this->assertSame([], $this->auth()->effective($u));
        $this->putJson('/api/authorization/roles/1', ['name' => 'admin', 'active' => false, 'permissions' => [], 'reason' => 'No puede desactivarse el perfil esencial'])->assertUnprocessable();
    }

    public function test_catalog_media_signed_capability_is_invalidated_on_revocation(): void
    {
        \Illuminate\Support\Facades\Storage::fake('local');
        $r = $this->post('/api/admin/media', ['kind' => 'image', 'file' => \Illuminate\Http\UploadedFile::fake()->image('foto.jpg')], ['Accept' => 'application/json'])->assertCreated()->json();
        $this->get($r['url'])->assertOk();
        DB::table('user_permission_denials')->insert(['user_id' => $this->admin->id, 'permission' => 'events.view']);
        $this->get($r['url'])->assertForbidden();
    }

    public function test_livewire_mutation_cannot_bypass_read_permission(): void
    {
        $u = $this->user('operations_manager');
        $this->actingAs($u);
        \Livewire\Livewire::test(\App\Livewire\Panel\Settings\Packages\PackageForm::class)->assertForbidden();
    }

    public function test_legacy_public_pdf_cleanup_is_dry_run_and_preserves_private_copy(): void
    {
        \Illuminate\Support\Facades\Storage::fake('public');
        \Illuminate\Support\Facades\Storage::fake('local');
        \Illuminate\Support\Facades\Storage::disk('public')->put('pdf/event_10.pdf', 'private-test-proof');
        $this->artisan('authorization:quarantine-event-pdfs')->assertSuccessful();
        \Illuminate\Support\Facades\Storage::disk('public')->assertExists('pdf/event_10.pdf');
        $this->artisan('authorization:quarantine-event-pdfs', ['--apply' => true])->assertSuccessful();
        \Illuminate\Support\Facades\Storage::disk('public')->assertMissing('pdf/event_10.pdf');
        $paths = \Illuminate\Support\Facades\Storage::disk('local')->files('quarantined-event-pdfs');
        $this->assertCount(1, $paths);
        $this->assertSame('private-test-proof', \Illuminate\Support\Facades\Storage::disk('local')->get($paths[0]));
    }

    public function test_warehouse_catalog_management_does_not_remove_regulated_controls(): void
    {
        [$product,$location] = $this->stock();
        Product::whereKey($product)->update(['requires_document_review' => true]);
        $this->actingAs($this->user('warehouse_manager'), 'api')->putJson('/api/products/'.$product, ['requires_document_review' => false])->assertForbidden();
        $this->assertDatabaseHas('products', ['id' => $product, 'requires_document_review' => true]);
    }

    public function test_user_creation_uses_selected_real_role_and_is_audited(): void
    {
        $role = Role::where('name', 'commercial_partner')->value('id');
        $response = $this->postJson('/api/authorization/users', ['name' => 'Responsable autorizado', 'email' => 'authorized@example.com', 'phone' => '3121000000', 'status' => 'active', 'password' => 'NewAccountPassword123', 'roles' => [$role], 'permissions' => [], 'denials' => [], 'scopes' => [], 'reason' => 'Alta administrativa autorizada'])->assertOk();
        $user = User::findOrFail($response->json('data.id'));
        $this->assertSame($role, $user->role_id);
        $this->assertTrue(\Illuminate\Support\Facades\Hash::check('NewAccountPassword123', $user->password));
        $this->assertDatabaseHas('inventory_audits', ['action' => 'authorization_user_saved', 'entity_id' => $user->id]);
        $response->assertJsonMissingPath('data.password');
    }

    public function test_public_registration_cannot_create_an_unmanaged_user_or_choose_a_role(): void
    {
        $before = User::count();
        $this->app['auth']->forgetGuards();
        $this->post('/register', ['name' => 'Unmanaged', 'email' => 'outside@example.com', 'phone' => '3121000000', 'role_id' => 1, 'password' => 'UnsafeChoice123', 'password_confirmation' => 'UnsafeChoice123'])->assertRedirect('/login');
        $this->assertSame($before, User::count());
    }

    public function test_inactive_privileged_account_cannot_be_reactivated_by_lesser_actor(): void
    {
        $inactive = $this->user('admin');
        $inactive->status = 'inactive';
        $inactive->save();
        $delegate = $this->user('technician');
        foreach (['users.update', 'permissions.assign', 'roles.manage'] as $p) {
            DB::table('inventory_permissions')->insert(['user_id' => $delegate->id, 'permission' => $p]);
        }
        $this->actingAs($delegate, 'api')->putJson('/api/authorization/users/'.$inactive->id, $this->payload($inactive, ['status' => 'active', 'password' => 'PrivilegeReset123']))->assertForbidden();
        $this->assertSame('inactive', $inactive->fresh()->status);
        $dormant = $this->user('finance_manager');
        DB::table('roles')->where('name', 'finance_manager')->update(['active' => false]);
        $this->putJson('/api/authorization/users/'.$dormant->id, $this->payload($dormant, ['password' => 'DormantRoleAttack123']))->assertForbidden();
    }

    public function test_denied_admin_cannot_remove_own_denial_to_escalate(): void
    {
        $other = $this->user('admin');
        DB::table('user_permission_denials')->insert(['user_id' => $this->admin->id, 'permission' => 'inventory.adjust']);
        $this->putJson('/api/authorization/users/'.$this->admin->id, $this->payload($this->admin, ['denials' => []]))->assertForbidden();
        $this->assertDatabaseHas('user_permission_denials', ['user_id' => $this->admin->id, 'permission' => 'inventory.adjust']);
    }

    public function test_stocked_products_are_visible_with_actionable_blockers_and_sale_groups(): void
    {
        [$id, $location] = $this->stock();
        $cashier = $this->user('cashier');
        DB::table('authorization_scopes')->insert(['user_id' => $cashier->id, 'kind' => 'sale_location', 'resource_id' => $location]);
        Product::whereKey($id)->update(['requires_document_review' => true, 'sales_group' => 'event']);
        $toy = new Product;
        $toy->forceFill(['name' => 'Z Juguetería', 'description' => '', 'product_role_id' => 1, 'unit' => 'pz', 'requires_document_review' => false, 'is_sellable' => true, 'sale_price' => 10, 'sales_group' => 'toy'])->save();
        app(InventoryMovementService::class)->record($toy->id, 5, null, $location, 'adjustment_in', $this->admin->id, 'Conteo de prueba');
        $this->actingAs($cashier, 'api');
        $this->getJson('/api/cashier/context')->assertOk()->assertJsonPath('data.products.data.0.id', $toy->id)->assertJsonPath('data.products.data.0.can_sell', true)->assertJsonPath('data.products.data.1.id', $id)->assertJsonPath('data.products.data.1.can_sell', true)->assertJsonPath('data.products.data.1.physical_stock', 100);
        $event = $this->getJson('/api/cashier/context?group=event')->assertOk()->assertJsonCount(1, 'data.products.data')->json('data.products.data.0');
        $this->assertSame([], $event['sale_blockers']);
        $body = ['request_id' => (string) Str::uuid(), 'date' => now()->toDateString(), 'client_name' => 'Cliente', 'warehouse_location_id' => $location, 'method' => 'cash', 'physical_stock_confirmed' => true, 'items' => [['product_id' => $id, 'quantity' => '1']]];
        $this->postJson('/api/cashier/sales', $body)->assertCreated();
        $this->assertDatabaseHas('products', ['id' => $id, 'requires_document_review' => true]);
        Product::whereKey($id)->update(['is_sellable' => false]);
        $this->getJson('/api/cashier/context?group=event')->assertOk()->assertJsonPath('data.products.data.0.can_sell', false);
        $body['request_id'] = (string) Str::uuid();
        $this->postJson('/api/cashier/sales', $body)->assertUnprocessable();
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $id, 'location_id' => $location, 'quantity' => 99]);
        $this->getJson('/api/cashier/context?group=invalid')->assertUnprocessable();
    }

    public function test_product_group_is_editable_without_changing_event_usage_or_document_classification(): void
    {
        [$id] = $this->stock();
        $this->actingAs($this->admin, 'api')->putJson('/api/products/'.$id, ['sales_group' => 'toy'])->assertOk()->assertJsonPath('sales_group', 'toy');
        $this->assertDatabaseHas('products', ['id' => $id, 'sales_group' => 'toy', 'is_event_usable' => true, 'requires_document_review' => false]);
        $this->putJson('/api/products/'.$id, ['sales_group' => 'other'])->assertUnprocessable();
        $this->actingAs($this->user('cashier'), 'api')->putJson('/api/products/'.$id, ['sales_group' => 'event'])->assertForbidden();
    }

    public function test_administrators_see_all_four_active_sale_locations_while_cashiers_remain_scoped(): void
    {
        [$product,$location] = $this->stock();
        foreach (range(1, 3) as $n) {
            Data::insert('inventory_locations', ['name' => 'Punto '.$n, 'code' => 'POS-'.$n, 'type' => 'stand']);
        }
        Data::insert('inventory_locations', ['name' => 'Inactivo', 'code' => 'POS-INACTIVE', 'type' => 'stand', 'active' => false]);
        Data::insert('inventory_locations', ['name' => 'Técnico', 'code' => 'TECH', 'type' => 'technician']);
        $this->getJson('/api/cashier/context')->assertOk()->assertJsonCount(4, 'data.locations')->assertJsonPath('data.selected_location_id', null)->assertJsonPath('data.products.data.0.id', $product)->assertJsonPath('data.products.data.0.can_sell', false)->assertJsonPath('data.products.data.0.physical_stock', null);
        $this->getJson('/api/cashier/context?location_id='.$location)->assertOk()->assertJsonPath('data.products.data.0.id', $product);
        $cashier = $this->user('cashier');
        $this->actingAs($cashier, 'api')->getJson('/api/cashier/context')->assertOk()->assertJsonCount(0, 'data.locations');
        $this->getJson('/api/cashier/context?location_id='.$location)->assertNotFound();
    }

    private function unrecordedSale(int $quantity = 5, int $recorded = 0): array
    {
        [$unused,$location] = $this->stock();
        $product = new Product;
        $product->forceFill(['name' => 'Inventario por actualizar', 'description' => '', 'product_role_id' => 1, 'unit' => 'pz', 'sale_price' => 12.50, 'is_sellable' => true, 'requires_document_review' => false])->save();
        if ($recorded > 0) {
            app(InventoryMovementService::class)->record($product->id, $recorded, null, $location, 'adjustment_in', $this->admin->id, 'Entrada de prueba');
        }
        $cashier = $this->user('cashier');
        DB::table('authorization_scopes')->insert(['user_id' => $cashier->id, 'kind' => 'sale_location', 'resource_id' => $location]);
        $body = ['request_id' => (string) Str::uuid(), 'date' => now()->toDateString(), 'client_name' => 'Cliente', 'warehouse_location_id' => $location, 'method' => 'cash', 'physical_stock_confirmed' => true, 'items' => [['product_id' => $product->id, 'quantity' => (string) $quantity]]];
        $this->actingAs($cashier, 'api');

        return [$product, $location, $cashier, $body];
    }

    public function test_zero_stock_product_is_visible_and_sale_is_confirmed_once_with_pending_inventory(): void
    {
        [$p,$location,$cashier,$body] = $this->unrecordedSale();
        $rows = $this->getJson('/api/cashier/context')->assertOk()->json('data.products.data');
        $row = collect($rows)->firstWhere('id', $p->id);
        $this->assertTrue($row['can_sell']);
        $this->assertTrue($row['allows_unrecorded_stock']);
        $this->assertEquals(0, $row['physical_stock']);
        $sale = $this->postJson('/api/cashier/sales', $body)->assertCreated()->assertJsonPath('data.receipt.amount_cents', 6250)->assertJsonPath('data.stock_reconciliation.0.status', 'pending')->json('data.sale.id');
        $this->postJson('/api/cashier/sales', $body)->assertCreated()->assertJsonPath('data.sale.id', $sale);
        $this->assertDatabaseCount('cashier_receipts', 1);
        $this->assertDatabaseCount('sale_stock_reconciliations', 1);
        $this->assertDatabaseMissing('inventory_balances', ['product_id' => $p->id]);
        $this->assertDatabaseMissing('inventory_movements', ['product_id' => $p->id]);
        $this->actingAs($this->admin, 'api')->getJson('/api/inventory?location_id='.$location)->assertOk()->assertJsonFragment(['pending_sale_stock' => 5]);
    }

    public function test_physical_count_reconciles_pending_sales_without_subtracting_them_twice_and_cancellation_returns_all_goods(): void
    {
        [$p,$location,$cashier,$body] = $this->unrecordedSale(5, 2);
        $sale = $this->postJson('/api/cashier/sales', $body)->assertCreated()->assertJsonPath('data.stock_reconciliation.0.quantity', 3)->json('data.sale.id');
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $p->id, 'location_id' => $location, 'quantity' => 0]);
        $result = app(InventoryMovementService::class)->count(['product_id' => $p->id, 'location_id' => $location, 'quantity' => 7, 'expected_quantity' => 0, 'purpose' => 'correction', 'notes' => 'Conteo real después de ventas'], $this->admin->id);
        $this->assertSame(1, $result['reconciled_sale_lines']);
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $p->id, 'location_id' => $location, 'quantity' => 7]);
        $request = $this->postJson('/api/cashier/sales/'.$sale.'/cancellation-requests', ['request_id' => (string) Str::uuid(), 'reason' => 'Devolución completa de mercancía'])->assertOk()->json('data.id');
        $this->actingAs($this->admin, 'api')->postJson('/api/cashier/cancellation-requests/'.$request.'/approve', ['reason' => 'Mercancía devuelta y verificada'])->assertOk();
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $p->id, 'location_id' => $location, 'quantity' => 12]);
        $this->assertDatabaseHas('sale_stock_reconciliations', ['product_id' => $p->id, 'status' => 'cancelled']);
    }

    public function test_cancelling_before_count_does_not_invent_stock_and_zero_count_can_reconcile(): void
    {
        [$p,$location,$cashier,$body] = $this->unrecordedSale();
        $sale = $this->postJson('/api/cashier/sales', $body)->assertCreated()->json('data.sale.id');
        $request = $this->postJson('/api/cashier/sales/'.$sale.'/cancellation-requests', ['request_id' => (string) Str::uuid(), 'reason' => 'Error de captura sin entrega'])->assertOk()->json('data.id');
        $this->actingAs($this->admin, 'api')->postJson('/api/cashier/cancellation-requests/'.$request.'/approve', ['reason' => 'Error confirmado sin entrega'])->assertOk();
        $this->assertDatabaseMissing('inventory_balances', ['product_id' => $p->id]);
        $this->assertDatabaseHas('sale_stock_reconciliations', ['product_id' => $p->id, 'status' => 'cancelled']);
        $body['request_id'] = (string) Str::uuid();
        $this->actingAs($cashier, 'api')->postJson('/api/cashier/sales', $body)->assertCreated();
        $result = app(InventoryMovementService::class)->count(['product_id' => $p->id, 'location_id' => $location, 'quantity' => 0, 'expected_quantity' => 0, 'purpose' => 'initial', 'notes' => 'Conteo físico cero después de ventas'], $this->admin->id);
        $this->assertSame(1, $result['reconciled_sale_lines']);
        $this->assertNull($result['movement_id']);
        $this->assertDatabaseHas('sale_stock_reconciliations', ['product_id' => $p->id, 'status' => 'reconciled']);
    }

    public function test_non_inventory_products_can_be_sold_without_creating_pending_stock(): void
    {
        [$p,$location,$cashier,$body] = $this->unrecordedSale();
        Product::whereKey($p->id)->update(['tracks_inventory' => false]);
        $this->postJson('/api/cashier/sales', $body)->assertCreated()->assertJsonCount(0, 'data.stock_reconciliation');
        $this->assertDatabaseMissing('inventory_balances', ['product_id' => $p->id]);
    }

    public function test_inventory_control_can_be_disabled_with_pending_sales_without_changing_their_history(): void
    {
        [$product, $location, $cashier, $body] = $this->unrecordedSale(5, 2);
        $sale = $this->postJson('/api/cashier/sales', $body)->assertCreated()->json('data.sale.id');
        $pending = (array) DB::table('sale_stock_reconciliations')->where('product_id', $product->id)->first();
        $receipt = (array) DB::table('cashier_receipts')->where('sale_id', $sale)->first();
        $movements = DB::table('inventory_movements')->where('product_id', $product->id)->count();
        $this->assertNotEmpty($receipt);
        $this->assertSame('pending', $pending['status']);

        $this->putJson('/api/products/'.$product->id, ['tracks_inventory' => false])->assertForbidden();
        $this->actingAs($this->admin, 'api')->putJson('/api/products/'.$product->id, ['tracks_inventory' => false])->assertOk();
        $this->assertDatabaseHas('products', ['id' => $product->id, 'tracks_inventory' => false]);
        $audit = DB::table('inventory_audits')->where('entity_type', 'product')->where('entity_id', $product->id)->where('action', 'product_updated')->orderByDesc('id')->first();
        $this->assertTrue((bool) json_decode($audit->old_values, true)['tracks_inventory']);
        $this->assertFalse(json_decode($audit->new_values, true)['tracks_inventory']);
        $this->assertSame($pending, (array) DB::table('sale_stock_reconciliations')->where('id', $pending['id'])->first());
        $this->assertSame($receipt, (array) DB::table('cashier_receipts')->where('sale_id', $sale)->first());
        $this->assertSame($movements, DB::table('inventory_movements')->where('product_id', $product->id)->count());
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $product->id, 'location_id' => $location, 'quantity' => 0]);

        $body['request_id'] = (string) Str::uuid();
        $this->actingAs($cashier, 'api')->postJson('/api/cashier/sales', $body)->assertCreated()
            ->assertJsonPath('data.receipt.amount_cents', 6250)->assertJsonCount(0, 'data.stock_reconciliation');
        $this->assertSame($movements, DB::table('inventory_movements')->where('product_id', $product->id)->count());
        $this->assertDatabaseCount('sale_stock_reconciliations', 1);

        $this->actingAs($this->admin, 'api')->putJson('/api/products/'.$product->id, ['tracks_inventory' => true])->assertOk();
        $this->assertDatabaseHas('sale_stock_reconciliations', ['id' => $pending['id'], 'status' => 'pending']);
        $count = app(InventoryMovementService::class)->count(['product_id' => $product->id, 'location_id' => $location, 'quantity' => 0, 'expected_quantity' => 0, 'purpose' => 'correction', 'notes' => 'Conciliación voluntaria después de reactivar el control'], $this->admin->id);
        $this->assertSame(1, $count['reconciled_sale_lines']);
    }

    public function test_presentation_inventory_control_can_be_disabled_without_reconciling_pending_sales(): void
    {
        [$product, , $cashier, $body] = $this->unrecordedSale();
        $fields = ['name' => 'Unidad base', 'sku' => 'PENDING-TRACKING', 'unit' => 'pz', 'is_active' => true, 'price' => '12.50', 'use_base_reference' => true];
        $this->actingAs($this->admin, 'api')->postJson('/api/products/'.$product->id.'/presentations', $fields)->assertOk();
        $presentation = DB::table('product_presentations')->where('inventory_product_id', $product->id)->first();
        $this->actingAs($cashier, 'api')->postJson('/api/cashier/sales', $body)->assertCreated();

        $this->actingAs($this->admin, 'api')->putJson('/api/products/'.$product->id.'/presentations/'.$presentation->id, $fields + ['tracks_inventory' => false])->assertOk();
        $this->assertDatabaseHas('products', ['id' => $product->id, 'tracks_inventory' => false]);
        $this->assertDatabaseHas('sale_stock_reconciliations', ['product_id' => $product->id, 'status' => 'pending', 'quantity' => 5]);
        $this->assertDatabaseCount('cashier_receipts', 1);
    }

    private function splitProduct(int $recorded = 2): array
    {
        [$p,$location,$cashier,$body] = $this->unrecordedSale(1, $recorded);
        $this->actingAs($this->admin, 'api')->putJson('/api/products/'.$p->id, ['unit' => 'millar', 'inventory_pack_size' => 10, 'open_unit_name' => 'bolcitas', 'sale_price' => 10, 'price_package' => 95, 'price_wholesale_package' => 90, 'price_distributor' => 80])->assertOk();
        $this->actingAs($cashier, 'api');

        return [$p, $location, $cashier, $body];
    }

    public function test_opening_a_millar_deducts_once_and_next_bags_use_the_remaining_open_package(): void
    {
        [$p,$location,$cashier,$body] = $this->splitProduct();
        $response = $this->postJson('/api/cashier/sales', $body)->assertCreated()->assertJsonPath('data.receipt.amount_cents', 1000)->assertJsonPath('data.items.0.opens_package', 1)->json('data');
        $this->postJson('/api/cashier/sales', $body)->assertCreated()->assertJsonPath('data.sale.id', $response['sale']['id']);
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $p->id, 'location_id' => $location, 'quantity' => 1]);
        $this->assertDatabaseHas('pos_open_stock', ['product_id' => $p->id, 'location_id' => $location, 'quantity' => 9]);
        $body['request_id'] = (string) Str::uuid();
        $body['items'][0]['quantity'] = '9';
        $this->postJson('/api/cashier/sales', $body)->assertCreated();
        $this->assertDatabaseHas('pos_open_stock', ['product_id' => $p->id, 'location_id' => $location, 'quantity' => 0]);
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $p->id, 'location_id' => $location, 'quantity' => 1]);
        $body['request_id'] = (string) Str::uuid();
        $body['items'][0]['quantity'] = '1';
        $this->postJson('/api/cashier/sales', $body)->assertCreated();
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $p->id, 'location_id' => $location, 'quantity' => 0]);
        $this->assertEquals(2, DB::table('inventory_movements')->where('product_id', $p->id)->where('source_type', 'sale_open_package')->sum('quantity'));
    }

    public function test_four_prices_can_coexist_in_one_sale_and_the_server_authorizes_each_price(): void
    {
        [$p,$location,$cashier,$body] = $this->splitProduct(5);
        $offers = collect($this->getJson('/api/cashier/context?location_id='.$location)->assertOk()->json('data.products.data'))->firstWhere('id', $p->id)['price_options'];
        $this->assertCount(4, $offers);
        $body['items'] = array_map(fn ($tier) => ['product_id' => $p->id, 'quantity' => '1', 'price_tier' => $tier], ['unit', 'package', 'wholesale_package', 'distributor']);
        $this->postJson('/api/cashier/sales', $body)->assertCreated()->assertJsonPath('data.receipt.amount_cents', 27500)->assertJsonCount(4, 'data.items');
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $p->id, 'location_id' => $location, 'quantity' => 1]);
        $this->assertDatabaseHas('pos_open_stock', ['product_id' => $p->id, 'location_id' => $location, 'quantity' => 9]);
        $body['request_id'] = (string) Str::uuid();
        $body['items'][] = $body['items'][0];
        $this->postJson('/api/cashier/sales', $body)->assertUnprocessable();
    }

    public function test_cancelled_loose_sale_returns_a_bag_without_restoring_a_sealed_millar_used_by_other_sales(): void
    {
        [$p,$location,$cashier,$body] = $this->splitProduct();
        $sale = $this->postJson('/api/cashier/sales', $body)->assertCreated()->json('data.sale.id');
        $body['request_id'] = (string) Str::uuid();
        $this->postJson('/api/cashier/sales', $body)->assertCreated();
        $request = $this->postJson('/api/cashier/sales/'.$sale.'/cancellation-requests', ['request_id' => (string) Str::uuid(), 'reason' => 'Regreso de una bolsita'])->assertOk()->json('data.id');
        $this->actingAs($this->admin, 'api')->postJson('/api/cashier/cancellation-requests/'.$request.'/approve', ['reason' => 'Bolsita devuelta físicamente'])->assertOk();
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $p->id, 'location_id' => $location, 'quantity' => 1]);
        $this->assertDatabaseHas('pos_open_stock', ['product_id' => $p->id, 'location_id' => $location, 'quantity' => 9]);
        $this->putJson('/api/products/'.$p->id, ['inventory_pack_size' => 20])->assertUnprocessable();
    }

    public function test_split_sales_with_unrecorded_stock_keep_one_pending_package_and_count_loose_units_separately(): void
    {
        [$p,$location,$cashier,$body] = $this->splitProduct(0);
        $this->postJson('/api/cashier/sales', $body)->assertCreated()->assertJsonPath('data.stock_reconciliation.0.quantity', 1);
        $body['request_id'] = (string) Str::uuid();
        $this->postJson('/api/cashier/sales', $body)->assertCreated()->assertJsonCount(0, 'data.stock_reconciliation');
        $this->assertDatabaseCount('sale_stock_reconciliations', 1);
        $count = app(InventoryMovementService::class)->count(['product_id' => $p->id, 'location_id' => $location, 'quantity' => 0, 'loose_quantity' => 8, 'expected_quantity' => 0, 'purpose' => 'initial', 'notes' => 'Cero millares cerrados y ocho bolsitas reales'], $this->admin->id);
        $this->assertSame(1, $count['reconciled_sale_lines']);
        $this->assertDatabaseHas('pos_open_stock', ['product_id' => $p->id, 'location_id' => $location, 'quantity' => 8]);
        $this->assertDatabaseMissing('inventory_balances', ['product_id' => $p->id, 'quantity' => 1]);
    }

    public function test_pos_keeps_selling_with_one_price_while_presentation_migration_is_pending(): void
    {
        [$p,$location,$cashier,$body] = $this->unrecordedSale();
        \Illuminate\Support\Facades\Schema::drop('pos_open_stock');
        $this->getJson('/api/cashier/context?location_id='.$location)->assertOk();
        $sale = $this->postJson('/api/cashier/sales', $body)->assertCreated()->json('data.sale.id');
        $request = $this->postJson('/api/cashier/sales/'.$sale.'/cancellation-requests', ['request_id' => (string) Str::uuid(), 'reason' => 'Prueba de compatibilidad previa'])->assertOk()->json('data.id');
        $this->actingAs($this->admin, 'api')->postJson('/api/cashier/cancellation-requests/'.$request.'/approve', ['reason' => 'Cancelación comprobada'])->assertOk();
        $this->putJson('/api/products/'.$p->id, ['price_package' => 95])->assertUnprocessable();
    }

    public function test_missing_prices_require_a_manual_sale_price_without_changing_the_catalog(): void
    {
        [$p,$location,$cashier,$body] = $this->unrecordedSale(3);
        Product::whereKey($p->id)->update(['sale_price' => 0]);
        $row = collect($this->getJson('/api/cashier/context')->assertOk()->json('data.products.data'))->firstWhere('id', $p->id);
        $this->assertTrue($row['can_sell']);
        $this->assertCount(4, $row['price_options']);
        $this->assertTrue($row['price_options'][0]['requires_price']);
        $this->postJson('/api/cashier/sales', $body)->assertUnprocessable();
        $body['items'][0]['entered_price'] = '12.50';
        $body['expected_total_cents'] = 3750;
        $sale = $this->postJson('/api/cashier/sales', $body)->assertCreated()->assertJsonPath('data.receipt.amount_cents', 3750)->assertJsonPath('data.items.0.unit_price', 12.5)->json('data.sale.id');
        $this->postJson('/api/cashier/sales', $body)->assertCreated()->assertJsonPath('data.sale.id', $sale);
        $this->assertDatabaseHas('products', ['id' => $p->id, 'sale_price' => 0]);
        $this->assertSame(1, DB::table('inventory_audits')->where('action', 'pos_price_entered')->count());
        $body['request_id'] = (string) Str::uuid();
        $body['items'][0]['entered_price'] = '0';
        $this->postJson('/api/cashier/sales', $body)->assertUnprocessable();
        $body['items'][0]['entered_price'] = '1.234';
        $this->postJson('/api/cashier/sales', $body)->assertUnprocessable();
    }

    public function test_a_presentation_without_a_price_accepts_an_entered_price_and_quantity_but_configured_prices_cannot_be_overridden(): void
    {
        [$p,$location,$cashier,$body] = $this->splitProduct(2);
        Product::whereKey($p->id)->update(['price_package' => null]);
        $body['items'][0]['price_tier'] = 'package';
        $body['items'][0]['entered_price'] = '99.90';
        $body['items'][0]['quantity'] = '2';
        $this->postJson('/api/cashier/sales', $body)->assertCreated()->assertJsonPath('data.receipt.amount_cents', 19980);
        $this->assertDatabaseHas('inventory_balances', ['product_id' => $p->id, 'location_id' => $location, 'quantity' => 0]);
        $body['request_id'] = (string) Str::uuid();
        $body['items'][0]['price_tier'] = 'unit';
        $this->postJson('/api/cashier/sales', $body)->assertUnprocessable();
        $this->assertDatabaseCount('cashier_receipts',1);
    }
}
