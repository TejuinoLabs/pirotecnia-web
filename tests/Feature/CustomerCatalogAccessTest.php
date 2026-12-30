<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\Cashier\PosPriceService;
use App\Services\Inventory\InventoryData as Data;
use App\Services\PublicCatalog\CustomerCatalogAccess;
use App\Services\PublicCatalog\PublicCatalogService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class CustomerCatalogAccessTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $customer;

    private int $publicType;

    private int $wholesaleType;

    private int $presentation;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $role = Role::firstOrCreate(['name' => 'admin']);
        $this->admin = User::factory()->create(['role_id' => $role->id, 'phone' => '3125550001']);
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        $role = Role::firstOrCreate(['name' => 'website_customer']);
        $this->customer = User::factory()->create(['role_id' => $role->id, 'email' => 'mayoreo@example.test', 'phone' => '3125552222', 'email_verified_at' => now()]);
        DB::table('product_roles')->insert(['id' => 1, 'name' => 'Mercancía']);
        $product = new Product;
        $product->forceFill(['name' => 'Artículo de catálogo', 'description' => 'Prueba', 'sku' => 'WHOLESALE-1', 'unit' => 'pz', 'product_role_id' => 1, 'sale_price' => '100.00', 'is_sellable' => true, 'requires_document_review' => false])->save();
        $this->presentation = app(PosPriceService::class)->presentation($product);
        $list = Data::insert('price_lists', ['name' => 'Tarifas', 'description' => 'Precios de prueba', 'currency' => 'MXN', 'is_active' => true, 'default_markup_percent' => 0]);
        $this->publicType = Data::insert('client_types', ['name' => 'Público', 'description' => 'Público', 'price_list_id' => $list]);
        $this->wholesaleType = Data::insert('client_types', ['name' => 'Mayoreo', 'description' => 'Mayoreo', 'price_list_id' => $list]);
        foreach ([$this->publicType => 10000, $this->wholesaleType => 8000] as $type => $price) {
            Data::insert('price_list_items', ['price_list_id' => $list, 'product_presentetion_id' => $this->presentation, 'client_type_id' => $type, 'price' => $price, 'currency' => 'MXN']);
        }
        $service = app(PublicCatalogService::class);
        $service->configure($this->admin, ['revision' => 0, 'enabled' => true, 'delivery_enabled' => false, 'authorization_reference' => 'Prueba autorizada', 'distance_method' => 'radius', 'minimum_fee' => '0.00', 'ranges' => []]);
        $service->approveProduct($this->admin, $product->id, ['active' => true, 'image_approved' => false, 'publication_state' => 'published', 'non_regulated_offering' => true, 'non_regulated_confirmed' => true, 'authorization_reference' => 'Producto revisado']);
    }

    private function registration(array $extra = []): array
    {
        return array_replace(['request_id' => (string) Str::uuid(), 'name' => 'Cliente mayoreo', 'email' => 'mayoreo@example.test', 'phone' => '3125552222', 'address' => 'Domicilio', 'active' => true, 'client_type_id' => $this->wholesaleType, 'catalog_enabled' => true], $extra);
    }

    private function grant(): int
    {
        return app(CustomerCatalogAccess::class)->save($this->admin, $this->registration())['id'];
    }

    private function order(): array
    {
        return ['request_id' => (string) Str::uuid(), 'name' => 'Cliente mayoreo', 'email' => $this->customer->email, 'phone' => '3125552222', 'privacy_consent' => true, 'delivery' => false, 'items' => [['presentation_id' => $this->presentation, 'quantity' => 2, 'unit_price' => '0.01']]];
    }

    public function test_admin_registers_edits_and_revokes_catalog_access_without_financial_access(): void
    {
        $body = $this->registration(['email' => 'MAYOREO@EXAMPLE.TEST']);
        $this->actingAs($this->admin)->get('/panel/clientes')->assertOk()->assertSee('Clientes y mayoreo');
        $this->post('/panel/clientes', $body)->assertRedirect('/panel/clientes');
        $this->post('/panel/clientes', $body)->assertRedirect('/panel/clientes');
        $this->assertDatabaseCount('clients', 1);
        $this->assertDatabaseCount('public_customer_catalog_access', 1);
        $this->assertDatabaseCount('website_customer_links', 0);
        $client = DB::table('clients')->first();
        $this->assertSame('mayoreo@example.test', $client->email);
        $this->get('/panel/clientes?edit='.$client->id)->assertOk()->assertSee('Cliente mayoreo');
        $edit = $this->registration(['catalog_enabled' => false, 'expected_version' => app(CustomerCatalogAccess::class)->version($client)]);
        $this->put('/panel/clientes/'.$client->id, $edit)->assertRedirect();
        $this->assertDatabaseCount('public_customer_catalog_access', 0);
        $this->actingAs($this->customer)->getJson('/catalogo/datos')->assertOk()->assertJsonPath('data.products.data.0.presentations.0.price', '100.00');
    }

    public function test_only_verified_enabled_account_sees_its_configured_prices_and_filters(): void
    {
        $this->grant();
        $this->getJson('/catalogo/datos?client_type_id='.$this->wholesaleType)->assertOk()->assertJsonPath('data.products.data.0.presentations.0.price', '100.00')->assertHeader('Cache-Control', 'no-store, private');
        $this->actingAs($this->customer)->getJson('/catalogo/datos')->assertOk()->assertJsonPath('data.products.data.0.presentations.0.price', '80.00')->assertJsonPath('data.pricing.personalized', true);
        $this->get('/catalogo')->assertOk()->assertSee('Precios de Mayoreo')->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->getJson('/catalogo/datos?min_price=80&max_price=80')->assertOk()->assertJsonPath('data.products.total', 1);
        $this->getJson('/catalogo/datos?min_price=100')->assertOk()->assertJsonPath('data.products.total', 0);
        $this->customer->forceFill(['email_verified_at' => null])->save();
        $this->getJson('/catalogo/datos')->assertOk()->assertJsonPath('data.products.data.0.presentations.0.price', '100.00');
        $this->customer->forceFill(['email_verified_at' => now(), 'email' => 'other@example.test'])->save();
        $this->getJson('/catalogo/datos')->assertOk()->assertJsonPath('data.products.data.0.presentations.0.price', '100.00');
    }

    public function test_customer_cannot_grant_access_or_spoof_a_customer_type(): void
    {
        $this->actingAs($this->customer)->get('/panel/clientes')->assertForbidden();
        $this->postJson('/panel/clientes', $this->registration())->assertForbidden();
        $this->getJson('/catalogo/datos?client_type_id='.$this->wholesaleType)->assertOk()->assertJsonPath('data.products.data.0.presentations.0.price', '100.00');
        $this->postJson('/catalogo/solicitudes', $this->order() + ['catalog_client_type_id' => $this->wholesaleType])->assertCreated();
        $order = DB::table('public_catalog_requests')->first();
        $this->assertNull($order->catalog_client_id);
        $this->assertSame('100.00', Data::json($order->items)[0]['unit_price']);
    }

    public function test_cart_and_request_use_server_prices_and_request_retry_preserves_customer(): void
    {
        $client = $this->grant();
        $this->actingAs($this->customer)->withHeader('X-Public-Cart-Owner', (string) $this->customer->id)
            ->postJson('/catalogo/carrito', ['operation_id' => (string) Str::uuid(), 'action' => 'adjust', 'presentation_id' => $this->presentation, 'delta' => 2])
            ->assertOk()->assertJsonPath('data.items.0.unit_price', '80.00');
        $body = $this->order();
        $result = $this->postJson('/catalogo/solicitudes', $body)->assertCreated()->json('data');
        $this->postJson('/catalogo/solicitudes', $body)->assertCreated()->assertJsonPath('data.reference', $result['reference']);
        $this->assertDatabaseCount('public_catalog_requests', 1);
        $record = DB::table('public_catalog_requests')->first();
        $this->assertSame($client, (int) $record->catalog_client_id);
        $this->assertSame($this->wholesaleType, (int) $record->catalog_client_type_id);
        $this->assertSame('80.00', Data::json($record->items)[0]['unit_price']);
        $token = basename(parse_url($result['tracking_url'], PHP_URL_PATH));
        $this->get('/catalogo?solicitud='.$token)->assertOk()->assertSee('Precios de Mayoreo');
        $this->actingAs($this->admin)->get('/catalogo?solicitud='.$token)->assertForbidden();
        $this->getJson('/catalogo/datos?solicitud='.$token)->assertForbidden();
        $this->postJson('/catalogo/solicitudes', $body)->assertUnprocessable();
        $staffQuote = app(PublicCatalogService::class)->quoteStaffItems($this->admin, $body['items'], $record);
        $this->assertSame('80.00', $staffQuote[0]['unit_price']);
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_external_customer_changes_invalidate_grant_and_missing_price_never_falls_back(): void
    {
        $client = $this->grant();
        $this->actingAs($this->customer);
        DB::table('price_list_items')->where('client_type_id', $this->wholesaleType)->delete();
        $this->getJson('/catalogo/datos')->assertOk()->assertJsonPath('data.products.data.0.presentations.0.price', null);
        $this->postJson('/catalogo/solicitudes', $this->order())->assertCreated();
        $this->assertNull(Data::json(DB::table('public_catalog_requests')->value('items'))[0]['unit_price']);
        foreach ([['active' => false], ['active' => true, 'client_type_id' => $this->publicType], ['client_type_id' => $this->wholesaleType, 'email' => 'new@example.test']] as $change) {
            DB::table('clients')->where('id', $client)->update($change);
            $this->getJson('/catalogo/datos')->assertOk()->assertJsonPath('data.pricing.personalized', false)->assertJsonPath('data.products.data.0.presentations.0.price', '100.00');
        }
    }

    public function test_admin_edit_detects_conflicts_and_enabling_requires_an_email(): void
    {
        $this->actingAs($this->admin)->postJson('/panel/clientes', $this->registration(['email' => '']))->assertUnprocessable();
        $client = $this->grant();
        $version = app(CustomerCatalogAccess::class)->version(DB::table('clients')->find($client));
        DB::table('clients')->where('id', $client)->update(['name' => 'Edición concurrente']);
        $this->putJson('/panel/clientes/'.$client, $this->registration(['expected_version' => $version]))->assertConflict();
        $this->assertDatabaseHas('clients', ['id' => $client, 'name' => 'Edición concurrente']);
        $this->assertDatabaseCount('public_customer_catalog_access', 1);
    }

    public function test_order_preparation_retains_customer_and_wholesale_prices(): void
    {
        $client = $this->grant();
        $this->actingAs($this->customer)->postJson('/catalogo/solicitudes', $this->order())->assertCreated();
        $id = DB::table('public_catalog_requests')->value('id');
        $location = Data::insert('inventory_locations', ['name' => 'Almacén', 'code' => 'WHOLESALE', 'type' => 'warehouse']);
        $url = '/api/cashier/public-requests/'.$id;
        $this->actingAs($this->admin, 'api')->withHeader('X-POS-Device', (string) Str::uuid());
        $this->postJson($url.'/review', ['revision' => 0, 'status' => 'under_review'])->assertOk();
        $this->postJson($url.'/review', ['revision' => 1, 'status' => 'confirmed', 'regulatory_reviewed' => true])->assertOk();
        DB::table('price_list_items')->where('client_type_id', $this->wholesaleType)->update(['price' => 8500]);
        $uuid = $this->postJson($url.'/prepare', ['location_id' => $location])->assertOk()->json('data.draft_uuid');
        $this->postJson($url.'/prepare', ['location_id' => $location])->assertOk()->assertJsonPath('data.draft_uuid', $uuid);
        $draft = DB::table('pos_drafts')->where('uuid', $uuid)->first();
        $this->assertSame($client, (int) $draft->customer_id);
        $this->assertSame($this->wholesaleType, (int) $draft->client_type_id);
        $this->assertEquals('80.00', DB::table('pos_draft_items')->where('draft_id', $draft->id)->value('unit_price'));
        $this->assertDatabaseCount('pos_drafts', 1);
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_personalized_order_note_requires_the_same_active_customer_access(): void
    {
        $client = $this->grant();
        $result = $this->actingAs($this->customer)->postJson('/catalogo/solicitudes', $this->order())->assertCreated()->json('data');
        $receiptUrl = $result['tracking_url'].'/nota';
        $this->get($receiptUrl)->assertNotFound();
        $location = Data::insert('inventory_locations', ['name' => 'Caja mayoreo', 'code' => 'NOTE-WHOLESALE', 'type' => 'warehouse']);
        $id = DB::table('public_catalog_requests')->value('id');
        $url = '/api/cashier/public-requests/'.$id;
        $this->actingAs($this->admin, 'api')->withHeader('X-POS-Device', (string) Str::uuid());
        $this->postJson($url.'/review', ['revision' => 0, 'status' => 'under_review'])->assertOk();
        $this->postJson($url.'/review', ['revision' => 1, 'status' => 'confirmed', 'regulatory_reviewed' => true])->assertOk();
        $uuid = $this->postJson($url.'/prepare', ['location_id' => $location])->assertOk()->json('data.draft_uuid');
        $draft = $this->postJson('/api/cashier/drafts/'.$uuid.'/resume')->assertOk()->json('data');
        $sale = $this->postJson('/api/cashier/drafts/'.$uuid.'/confirm', ['revision' => $draft['revision'], 'date' => now()->toDateString(), 'cash_received_cents' => 16000, 'expected_total_cents' => 16000, 'physical_stock_confirmed' => true])->assertOk()->json('data');
        $this->actingAs($this->customer)->get($receiptUrl)->assertOk()->assertSee($sale['receipt']['folio'])->assertSee('80.00');
        $this->get($result['tracking_url'])->assertOk()->assertSee('Ver nota de venta');
        $other = User::factory()->create(['role_id' => $this->customer->role_id, 'email_verified_at' => now(), 'phone' => '3125556789']);
        $this->actingAs($other)->get($receiptUrl)->assertForbidden();
        $this->get($result['tracking_url'])->assertOk()->assertDontSee('Ver nota de venta');
        $this->actingAs($this->customer);
        DB::table('public_customer_catalog_access')->where('client_id', $client)->delete();
        $this->get($receiptUrl)->assertForbidden();
        $this->get($result['tracking_url'])->assertOk()->assertDontSee('Ver nota de venta');
        $this->assertDatabaseCount('sales', 1);
    }

    public function test_grant_does_not_publish_hidden_products_and_revocation_reprices_saved_cart(): void
    {
        $client = $this->grant();
        $this->actingAs($this->customer)->withHeader('X-Public-Cart-Owner', (string) $this->customer->id);
        $this->postJson('/catalogo/carrito', ['operation_id' => (string) Str::uuid(), 'action' => 'adjust', 'presentation_id' => $this->presentation, 'delta' => 1])->assertOk()->assertJsonPath('data.items.0.unit_price', '80.00');
        DB::table('public_catalog_entries')->update(['publication_state' => 'unpublished']);
        $this->getJson('/catalogo/datos')->assertOk()->assertJsonPath('data.products.total', 0);
        DB::table('public_catalog_entries')->update(['publication_state' => 'published']);
        $result = $this->postJson('/catalogo/solicitudes', $this->order())->assertCreated()->json('data');
        $token = basename(parse_url($result['tracking_url'], PHP_URL_PATH));
        $body = $this->registration(['catalog_enabled' => false, 'expected_version' => app(CustomerCatalogAccess::class)->version(DB::table('clients')->find($client))]);
        app(CustomerCatalogAccess::class)->save($this->admin, $body, $client);
        $this->getJson('/catalogo/carrito')->assertOk()->assertJsonPath('data.items.0.unit_price', '100.00');
        $this->getJson('/catalogo/datos?solicitud='.$token)->assertForbidden();
        $order = DB::table('public_catalog_requests')->first();
        $this->assertSame('80.00', Data::json($order->items)[0]['unit_price']);
        DB::table('public_catalog_entries')->update(['publication_state' => 'unpublished']);
        $this->getJson('/catalogo/datos')->assertOk()->assertJsonPath('data.products.total', 0);
        $this->assertDatabaseCount('website_customer_links', 0);
    }

    public function test_customer_management_permission_alone_cannot_enable_catalog_access(): void
    {
        $role = Role::create(['name' => 'customer-clerk', 'active' => true, 'permissions_configured' => true]);
        DB::table('role_permissions')->insert(['role_id' => $role->id, 'permission' => 'customers.manage']);
        $clerk = User::factory()->create(['role_id' => $role->id, 'phone' => '3125554444']);
        $this->actingAs($clerk)->postJson('/panel/clientes', $this->registration())->assertForbidden();
        $this->assertDatabaseCount('clients', 0);
        $this->assertDatabaseCount('public_customer_catalog_access', 0);
    }
}
