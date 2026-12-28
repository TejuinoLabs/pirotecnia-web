<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\PublicCatalog\PublicCatalogService;
use App\Services\PublicCatalog\PublicRequestShipments;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Crypt;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class PublicRequestShipmentsTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private Product $product;

    private int $presentation;

    private int $id;

    private string $token;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $role = Role::firstOrCreate(['name' => 'admin']);
        $this->admin = User::factory()->create(['role_id' => $role->id, 'phone' => '3120000088']);
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        DB::table('product_roles')->insert(['id' => 1, 'name' => 'Decoración']);
        $this->product = new Product;
        $this->product->forceFill(['name' => 'Cinta decorativa', 'description' => 'Fixture no pirotécnico', 'sku' => 'SHIP-001', 'unit' => 'paquete', 'product_role_id' => 1, 'sale_price' => '10.00', 'is_sellable' => true, 'is_decoration' => true, 'requires_document_review' => false])->save();
        $this->presentation = app(\App\Services\Cashier\PosPriceService::class)->presentation($this->product);
        $service = app(PublicCatalogService::class);
        $service->configure($this->admin, ['revision' => 0, 'enabled' => true, 'delivery_enabled' => false, 'authorization_reference' => 'Prueba autorizada', 'distance_method' => 'radius', 'minimum_fee' => '0.00', 'ranges' => []]);
        $service->approveProduct($this->admin, $this->product->id, ['active' => true, 'image_approved' => false, 'publication_state' => 'published', 'non_regulated_offering' => true, 'non_regulated_confirmed' => true, 'authorization_reference' => 'Decoración revisada']);
        $result = $service->receive(['request_id' => (string) Str::uuid(), 'name' => 'Cliente', 'phone' => '3120001188', 'email' => 'customer@example.test', 'privacy_consent' => true, 'delivery' => false, 'items' => [['presentation_id' => $this->presentation, 'quantity' => 2]]]);
        $this->id = DB::table('public_catalog_requests')->value('id');
        $this->token = basename(parse_url($result['tracking_url'], PHP_URL_PATH));
        DB::table('public_catalog_requests')->where('id', $this->id)->update(['status' => 'confirmed', 'assigned_to' => $this->admin->id]);
        $this->actingAs($this->admin, 'api');
    }

    private function url(?string $uuid = null): string
    {
        return '/api/cashier/public-requests/'.$this->id.'/shipments'.($uuid ? '/'.$uuid : '');
    }

    private function createShipment(int $quantity = 1, array $extra = []): array
    {
        $response = $this->postJson($this->url(), $extra + ['action' => 'create', 'operation_id' => (string) Str::uuid(), 'items' => [['presentation_id' => $this->presentation, 'quantity' => $quantity]]]);
        $this->assertSame(200, $response->status(), $response->getContent());

        return $response->assertOk()->json('data.shipments');
    }

    private function update(array $shipment, string $status, array $extra = [])
    {
        return $this->postJson($this->url($shipment['uuid']), $extra + ['action' => 'status', 'operation_id' => (string) Str::uuid(), 'revision' => $shipment['revision'], 'status' => $status]);
    }

    private function shipping(): void
    {
        $request = DB::table('public_catalog_requests')->find($this->id);
        $customer = json_decode(Crypt::decryptString($request->customer), true);
        $customer['delivery_method'] = 'shipping';
        DB::table('public_catalog_requests')->where('id', $this->id)->update(['customer' => Crypt::encryptString(json_encode($customer))]);
    }

    /** Represents the already completed POS contract; shipment operations never create it. */
    private function confirmedSale(): int
    {
        $sale = DB::table('sales')->insertGetId(['client_name' => 'Cliente', 'client_email' => '', 'client_phone' => '', 'status' => 'completed', 'uses_operational_inventory' => true, 'created_by' => $this->admin->id, 'created_at' => now(), 'updated_at' => now()]);
        $line = json_decode(DB::table('public_catalog_requests')->where('id', $this->id)->value('items'), true)[0];
        DB::table('operational_sale_items')->insert(['sale_id' => $sale, 'product_id' => $line['product_id'], 'presentation_id' => $this->presentation, 'product_name' => 'Cinta', 'unit' => 'paquete', 'quantity' => 2, 'unit_price' => 10, 'subtotal' => 20]);
        $draft = DB::table('pos_drafts')->insertGetId(['uuid' => (string) Str::uuid(), 'owner_id' => $this->admin->id, 'status' => 'confirmed', 'sale_id' => $sale, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('public_catalog_requests')->where('id', $this->id)->update(['draft_id' => $draft, 'status' => 'completed']);

        return $sale;
    }

    public function test_positive_non_pyrotechnic_classification_and_technical_attributes_are_required(): void
    {
        foreach ([['is_decoration' => false], ['is_decoration' => true, 'shots' => 10], ['shots' => null, 'requires_document_review' => true]] as $attributes) {
            $this->product->forceFill($attributes)->save();
            $this->postJson($this->url(), ['action' => 'create', 'operation_id' => (string) Str::uuid(), 'items' => [['presentation_id' => $this->presentation, 'quantity' => 1]]])->assertUnprocessable();
            $this->assertDatabaseCount('public_request_shipments', 0);
        }
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_partial_allocation_retries_conflicts_and_private_notes(): void
    {
        $body = ['action' => 'create', 'operation_id' => (string) Str::uuid(), 'internal_note' => 'Nota privada', 'customer_note' => 'Preparando tu paquete', 'items' => [['presentation_id' => $this->presentation, 'quantity' => 1]]];
        $first = $this->postJson($this->url(), $body)->assertOk()->assertJsonPath('data.items.0.unallocated', 1)->json('data.shipments.0');
        $this->postJson($this->url(), $body)->assertOk()->assertJsonCount(1, 'data.shipments');
        $this->postJson($this->url(), array_replace($body, ['customer_note' => 'Otra información']))->assertConflict();
        $this->createShipment();
        $this->postJson($this->url(), array_replace($body, ['operation_id' => (string) Str::uuid()]))->assertUnprocessable();
        $this->update($first, 'ready')->assertOk();
        $this->update($first, 'incident', ['customer_note' => 'Falta embalaje'])->assertConflict();
        $response = $this->getJson('/pedido/'.$this->token.'/shipments')->assertOk()->assertJsonPath('data.all_delivered', false);
        $this->assertStringNotContainsString('Nota privada', $response->getContent());
        $this->assertArrayNotHasKey('internal_note', $response->json('data.shipments.0'));
        $this->assertArrayNotHasKey('actor_id', $response->json('data.shipments.0.history.0'));
        $this->assertDatabaseCount('public_request_shipment_events', 3);
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_shipping_incident_resolution_real_dates_and_partial_delivery_do_not_change_payment_or_inventory(): void
    {
        $this->shipping();
        $shipment = $this->createShipment()[0];
        $shipment = $this->update($shipment, 'preparing')->assertOk()->json('data.shipments.0');
        $shipment = $this->update($shipment, 'ready')->assertOk()->json('data.shipments.0');
        $this->update($shipment, 'sent', ['occurred_at' => now()->toIso8601String()])->assertUnprocessable();
        $sale = $this->confirmedSale();
        $shipment = $this->update($shipment, 'sent', ['occurred_at' => now()->toIso8601String()])->assertOk()->json('data.shipments.0');
        $this->assertNotNull($shipment['sent_at']);
        $this->update($shipment, 'incident')->assertUnprocessable();
        $shipment = $this->update($shipment, 'incident', ['customer_note' => 'Acceso cerrado; coordinaremos otra visita.'])->assertOk()->json('data.shipments.0');
        $this->assertSame(['sent', 'returned'], $shipment['allowed_transitions']);
        $shipment = $this->update($shipment, 'sent')->assertOk()->json('data.shipments.0');
        $shipment = $this->update($shipment, 'delivered', ['occurred_at' => now()->toIso8601String()])->assertOk()->assertJsonPath('data.all_delivered', false)->assertJsonPath('data.items.0.pending', 1)->json('data.shipments.0');
        $this->assertSame($this->admin->id, $shipment['delivered_by']);
        $this->assertDatabaseHas('sales', ['id' => $sale, 'status' => 'completed']);
        $this->assertDatabaseHas('public_catalog_requests', ['id' => $this->id, 'status' => 'completed']);
        $this->assertDatabaseCount('inventory_movements', 0);
        $this->postJson($this->url($shipment['uuid']), ['action' => 'reprepare', 'revision' => $shipment['revision'], 'operation_id' => (string) Str::uuid(), 'reason' => 'Cambiar contenido', 'items' => [['presentation_id' => $this->presentation, 'quantity' => 2]]])->assertUnprocessable();
        try {
            app(PublicRequestShipments::class)->assertSaleMutable($sale);
            $this->fail('Una salida debe proteger el contenido de la venta.');
        } catch (\App\Services\Inventory\InventoryException $error) {
            $this->assertStringContainsString('ya salieron', $error->getMessage());
        }
    }

    public function test_pickup_has_no_transport_states_and_requires_confirmed_sale_to_collect(): void
    {
        $shipment = $this->createShipment(2)[0];
        $this->assertSame('preparing', $shipment['status']);
        $this->assertNotContains('sent', $shipment['allowed_transitions']);
        $this->update($shipment, 'in_transit')->assertUnprocessable();
        $this->postJson($this->url($shipment['uuid']), ['action' => 'details', 'revision' => 1, 'operation_id' => (string) Str::uuid(), 'carrier' => 'No aplica'])->assertUnprocessable();
        $shipment = $this->update($shipment, 'ready')->assertOk()->assertJsonPath('data.shipments.0.label', 'Listo para recoger')->json('data.shipments.0');
        $this->confirmedSale();
        $this->update($shipment, 'collected', ['occurred_at' => now()->toIso8601String()])->assertOk()->assertJsonPath('data.all_delivered', true);
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_preparation_changes_require_explicit_repreparation_and_keep_history(): void
    {
        $shipment = $this->createShipment()[0];
        $items = json_decode(DB::table('public_catalog_requests')->where('id', $this->id)->value('items'), true);
        $items[0]['quantity'] = '3';
        DB::table('public_catalog_requests')->where('id', $this->id)->update(['items' => json_encode($items)]);
        $this->getJson($this->url())->assertOk()->assertJsonPath('data.shipments.0.preparation_stale', true);
        $this->update($shipment, 'ready')->assertUnprocessable();
        $this->postJson($this->url($shipment['uuid']), ['action' => 'reprepare', 'revision' => 1, 'operation_id' => (string) Str::uuid(), 'reason' => 'Se actualizó el pedido', 'items' => [['presentation_id' => $this->presentation, 'quantity' => 3]]])->assertOk()->assertJsonPath('data.shipments.0.preparation_stale', false)->assertJsonCount(2, 'data.shipments.0.history');
    }

    public function test_unauthorized_operator_and_cross_request_shipment_cannot_mutate(): void
    {
        $shipment = $this->createShipment()[0];
        $role = Role::firstOrCreate(['name' => 'cajero']);
        $other = User::factory()->create(['role_id' => $role->id, 'phone' => '3120000088']);
        $this->actingAs($other, 'api')->update($shipment, 'ready')->assertForbidden();
        $this->actingAs($this->admin, 'api');
        $this->postJson('/pedido/'.$this->token.'/collaboration', ['action' => 'comment', 'revision' => 0, 'operation_id' => (string) Str::uuid(), 'message' => 'Consulta', 'shipment_uuid' => (string) Str::uuid()])->assertNotFound();
        $this->getJson('/pedido/token-invalido/shipments')->assertNotFound();
    }

    public function test_corrections_require_reason_keep_author_and_cannot_restore_overallocated_returns(): void
    {
        $shipment = $this->createShipment(2)[0];
        $shipment = $this->update($shipment, 'ready')->assertOk()->json('data.shipments.0');
        $this->confirmedSale();
        $shipment = $this->update($shipment, 'collected', ['occurred_at' => now()->toIso8601String()])->assertOk()->json('data.shipments.0');
        $shipment = $this->update($shipment, 'returned')->assertOk()->json('data.shipments.0');
        $this->createShipment(2);
        $correction = ['action' => 'correction', 'operation_id' => (string) Str::uuid(), 'revision' => $shipment['revision'], 'status' => 'collected', 'occurred_at' => now()->toIso8601String()];
        $this->postJson($this->url($shipment['uuid']), $correction)->assertUnprocessable();
        $this->postJson($this->url($shipment['uuid']), $correction + ['reason' => 'Error de captura administrativa'])->assertUnprocessable();
        $this->assertDatabaseHas('public_request_shipments', ['uuid' => $shipment['uuid'], 'status' => 'returned', 'revision' => $shipment['revision']]);
        $this->assertDatabaseCount('public_request_shipment_events', 5);
    }

    public function test_metadata_validation_and_administrative_history_preserve_private_fields(): void
    {
        $this->shipping();
        $shipment = $this->createShipment()[0];
        $body = ['action' => 'details', 'operation_id' => (string) Str::uuid(), 'revision' => 1];
        foreach (['javascript:alert(1)', 'http://tracking.example.test', 'https://user:password@tracking.example.test'] as $url) {
            $this->postJson($this->url($shipment['uuid']), $body + ['tracking_url' => $url])->assertUnprocessable();
        }
        $this->postJson($this->url($shipment['uuid']), ['action' => 'correction', 'operation_id' => (string) Str::uuid(), 'revision' => 1, 'status' => 'preparing', 'reason' => 'Corregimos la captura', 'internal_note' => 'No revelar'])->assertOk()
            ->assertJsonPath('data.shipments.0.history.0.reason', 'Corregimos la captura')->assertJsonPath('data.shipments.0.history.0.actor_id', $this->admin->id);
        $public = $this->getJson('/pedido/'.$this->token.'/shipments')->assertOk()->getContent();
        $this->assertStringNotContainsString('No revelar', $public);
        $this->assertStringNotContainsString('Corregimos la captura', $public);
        $this->assertStringNotContainsString('actor_id', $public);
    }

    public function test_notification_retries_do_not_duplicate_and_dates_cannot_fabricate_future_departures(): void
    {
        $this->shipping();
        $shipment = $this->createShipment()[0];
        $shipment = $this->update($shipment, 'preparing')->assertOk()->json('data.shipments.0');
        $shipment = $this->update($shipment, 'ready')->assertOk()->json('data.shipments.0');
        $this->confirmedSale();
        $before = DB::table('notifications')->count();
        $body = ['action' => 'status', 'status' => 'sent', 'operation_id' => (string) Str::uuid(), 'revision' => $shipment['revision'], 'occurred_at' => now()->addDay()->toIso8601String()];
        $this->postJson($this->url($shipment['uuid']), $body)->assertUnprocessable();
        $body['occurred_at'] = now()->toIso8601String();
        $this->postJson($this->url($shipment['uuid']), $body)->assertOk();
        $after = DB::table('notifications')->count();
        $this->assertGreaterThan($before, $after);
        $this->postJson($this->url($shipment['uuid']), $body)->assertOk();
        $this->assertDatabaseCount('notifications', $after);
        $this->assertDatabaseCount('public_request_shipment_events', 4);
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_pending_proposals_block_preparation_and_cancelled_requests_cannot_depart(): void
    {
        DB::table('public_request_collaborations')->where('request_id', $this->id)->update(['phase' => 'draft']);
        $body = ['action' => 'create', 'operation_id' => (string) Str::uuid(), 'items' => [['presentation_id' => $this->presentation, 'quantity' => 1]]];
        $this->postJson($this->url(), $body)->assertConflict();
        DB::table('public_request_collaborations')->where('request_id', $this->id)->update(['phase' => 'submitted']);
        $shipment = $this->createShipment()[0];
        DB::table('public_catalog_requests')->where('id', $this->id)->update(['status' => 'cancelled']);
        $this->update($shipment, 'ready')->assertUnprocessable();
        $this->assertDatabaseHas('public_request_shipments', ['uuid' => $shipment['uuid'], 'status' => 'preparing']);
    }

    public function test_customer_link_context_belongs_to_request_and_closure_keeps_conversation_without_content_edits(): void
    {
        $shipment = $this->createShipment()[0];
        $service = app(PublicCatalogService::class);
        $result = $service->receive(['request_id' => (string) Str::uuid(), 'name' => 'Otro cliente', 'phone' => '3120001199', 'privacy_consent' => true, 'delivery' => false, 'items' => [['presentation_id' => $this->presentation, 'quantity' => 1]]]);
        $otherToken = basename(parse_url($result['tracking_url'], PHP_URL_PATH));
        $this->getJson('/pedido/'.$otherToken.'/shipments')->assertOk()->assertJsonCount(0, 'data.shipments');
        $body = ['action' => 'comment', 'operation_id' => (string) Str::uuid(), 'revision' => 0, 'message' => 'Consulta sobre la entrega', 'shipment_uuid' => $shipment['uuid']];
        $this->postJson('/pedido/'.$otherToken.'/collaboration', $body)->assertNotFound();
        DB::table('public_catalog_requests')->where('id', $this->id)->update(['status' => 'completed']);
        $this->postJson('/pedido/'.$this->token.'/collaboration', $body)->assertOk()->assertJsonPath('data.history.0.shipment.uuid', $shipment['uuid'])->assertJsonPath('data.actions.can_edit', false);
        $this->assertDatabaseHas('public_catalog_requests', ['id' => $this->id, 'status' => 'completed']);
        $this->assertDatabaseCount('sales', 0);
    }

    public function test_long_history_is_paginated_and_additive_migration_can_rollback_without_deleting_parent_data(): void
    {
        $shipment = $this->createShipment()[0];
        $event = (array) DB::table('public_request_shipment_events')->first();
        unset($event['id']);
        $events = [];
        for ($revision = 2; $revision <= 104; $revision++) {
            $events[] = array_replace($event, ['operation_id' => (string) Str::uuid(), 'revision' => $revision]);
        }
        DB::table('public_request_shipment_events')->insert($events);
        $page = $this->getJson('/pedido/'.$this->token.'/shipments')->assertOk()->assertJsonCount(100, 'data.shipments.0.history')->json('data');
        $this->getJson('/pedido/'.$this->token.'/shipments?before_event_id='.$page['history_before'])->assertOk()->assertJsonCount(4, 'data.shipments.0.history')->assertJsonPath('data.history_before', null);
        $migration = require database_path('migrations/2027_01_13_000001_create_public_request_shipments.php');
        $migration->down();
        $this->assertDatabaseHas('public_catalog_requests', ['id' => $this->id]);
        $this->getJson('/pedido/'.$this->token.'/shipments')->assertOk()->assertJsonPath('data.enabled', false);
        $migration->up();
        $this->assertDatabaseCount('public_request_shipments', 0);
    }

    public function test_real_pos_sale_deducts_stock_once_and_delivery_updates_do_not_deduct_again(): void
    {
        $data = \App\Services\Inventory\InventoryData::class;
        $location = $data::insert('inventory_locations', ['name' => 'Almacén sintético', 'code' => 'SHIP-STOCK', 'type' => 'warehouse']);
        $this->product->forceFill(['tracks_inventory' => true])->save();
        app(\App\Services\Inventory\InventoryMovementService::class)->record($this->product->id, 10, null, $location, 'adjustment_in', $this->admin->id, 'Saldo sintético');
        $sale = $this->postJson('/api/cashier/sales', ['request_id' => (string) Str::uuid(), 'date' => now()->toDateString(), 'client_name' => 'Cliente', 'warehouse_location_id' => $location, 'cash_received_cents' => 2000, 'method' => 'cash', 'items' => [['product_id' => $this->product->id, 'presentation_id' => $this->presentation, 'quantity' => '2']]])->assertCreated()->json('data.sale.id');
        $draft = DB::table('pos_drafts')->insertGetId(['uuid' => (string) Str::uuid(), 'owner_id' => $this->admin->id, 'status' => 'confirmed', 'sale_id' => $sale, 'created_at' => now(), 'updated_at' => now()]);
        DB::table('public_catalog_requests')->where('id', $this->id)->update(['draft_id' => $draft, 'status' => 'completed']);
        $movements = DB::table('inventory_movements')->count();
        $balances = DB::table('inventory_balances')->orderBy('id')->get()->toJson();
        $this->assertSame(8.0, (float) DB::table('inventory_balances')->where('product_id', $this->product->id)->value('quantity'));
        $shipment = $this->createShipment(2)[0];
        $shipment = $this->update($shipment, 'ready')->assertOk()->json('data.shipments.0');
        $this->update($shipment, 'collected', ['occurred_at' => now()->toIso8601String()])->assertOk();
        $this->assertDatabaseCount('inventory_movements', $movements);
        $this->assertSame($balances, DB::table('inventory_balances')->orderBy('id')->get()->toJson());
        $this->withHeader('Idempotency-Key', (string) Str::uuid())->putJson('/api/sales/'.$sale.'/correction', ['expected_revision' => 0, 'client_name' => 'Cliente', 'reason' => 'Intentar cambiar la cantidad', 'items' => [['product_id' => $this->product->id, 'presentation_id' => $this->presentation, 'quantity' => '1', 'unit_price' => '10.00']]])->assertUnprocessable();
        $this->assertDatabaseCount('inventory_movements', $movements);
        $this->assertDatabaseCount('sale_revisions', 0);
    }

    public function test_assigned_operator_can_prepare_but_dispatch_and_admin_corrections_require_their_permissions(): void
    {
        $role = Role::create(['name' => 'shipment_operator', 'active' => true, 'permissions_configured' => true]);
        DB::table('role_permissions')->insert(['role_id' => $role->id, 'permission' => 'sales.record_own']);
        $cashier = User::factory()->create(['role_id' => $role->id, 'phone' => '3120000033']);
        DB::table('public_catalog_requests')->where('id', $this->id)->update(['assigned_to' => $cashier->id]);
        $this->assertTrue(app(\App\Services\Cashier\PosAccess::class)->allows($cashier, 'sales.record_own'));
        $this->actingAs($cashier, 'api');
        $shipment = $this->createShipment()[0];
        $shipment = $this->update($shipment, 'ready')->assertOk()->json('data.shipments.0');
        $this->assertNotContains('collected', $shipment['allowed_transitions']);
        $this->update($shipment, 'collected', ['occurred_at' => now()->toIso8601String()])->assertForbidden();
        $this->postJson($this->url($shipment['uuid']), ['action' => 'correction', 'operation_id' => (string) Str::uuid(), 'revision' => $shipment['revision'], 'status' => 'preparing', 'reason' => 'Corrección no autorizada'])->assertForbidden();
    }

    public function test_guest_customer_can_read_only_their_private_delivery_without_staff_session(): void
    {
        $this->createShipment();
        $this->app['auth']->forgetGuards();
        $this->getJson('/pedido/'.$this->token.'/shipments')->assertOk()->assertJsonCount(1, 'data.shipments')->assertJsonPath('data.can_manage', false);
        $this->getJson('/pedido/invalid-token/shipments')->assertNotFound();
        $this->postJson($this->url(), ['action' => 'create', 'operation_id' => (string) Str::uuid()])->assertUnauthorized();
    }
}
