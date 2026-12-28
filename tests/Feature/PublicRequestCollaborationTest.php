<?php

namespace Tests\Feature;

use App\Mail\PublicRequestAccessCode;
use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\PublicCatalog\PublicCatalogService;
use App\Services\PublicCatalog\RequestAttention;
use App\Services\PublicCatalog\RequestCollaboration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class PublicRequestCollaborationTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private int $presentation;

    private int $id;

    private string $token;

    private string $uuid;

    protected function setUp(): void
    {
        parent::setUp();
        Mail::fake();
        $role = Role::firstOrCreate(['name' => 'admin']);
        $this->admin = User::factory()->create(['role_id' => $role->id, 'phone' => '3120000088']);
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        DB::table('product_roles')->insert(['id' => 1, 'name' => 'Decoración']);
        $p = new Product;
        $p->forceFill(['name' => 'Cinta decorativa', 'description' => 'Prueba', 'sku' => '0000000088', 'unit' => 'paquete', 'product_role_id' => 1, 'sale_price' => '10.00', 'is_sellable' => true, 'requires_document_review' => false])->save();
        $this->presentation = app(\App\Services\Cashier\PosPriceService::class)->presentation($p);
        $service = app(PublicCatalogService::class);
        $service->configure($this->admin, ['revision' => 0, 'enabled' => true, 'delivery_enabled' => false, 'authorization_reference' => 'Prueba autorizada', 'distance_method' => 'radius', 'minimum_fee' => '0.00', 'ranges' => []]);
        $service->approveProduct($this->admin, $p->id, ['active' => true, 'image_approved' => false, 'publication_state' => 'published', 'non_regulated_offering' => true, 'non_regulated_confirmed' => true, 'authorization_reference' => 'Decoración revisada']);
        $this->uuid = (string) Str::uuid();
        $result = $service->receive(['request_id' => $this->uuid, 'name' => 'Cliente de prueba', 'phone' => '3120001188', 'email' => 'customer@example.test', 'privacy_consent' => true, 'delivery' => false, 'items' => [['presentation_id' => $this->presentation, 'quantity' => 2]]]);
        $this->id = DB::table('public_catalog_requests')->value('id');
        $this->token = basename(parse_url($result['tracking_url'], PHP_URL_PATH));
    }

    private function operation(string $action, int $revision, array $extra = []): array
    {
        return ['revision' => $revision, 'operation_id' => (string) Str::uuid(), 'action' => $action, 'message' => 'Comentario de prueba'] + $extra;
    }

    private function staffUrl(): string
    {
        return '/api/cashier/public-requests/'.$this->id.'/collaboration';
    }

    private function customerUrl(): string
    {
        return '/pedido/'.$this->token.'/collaboration';
    }

    private function verified(): static
    {
        return $this->withSession(['request_access' => [$this->uuid => now()->addHour()->timestamp]]);
    }

    public function test_only_staff_can_propose_an_unpublished_internal_product(): void
    {
        $original = DB::table('product_presentations')->find($this->presentation);
        $product = Product::findOrFail($original->product_id)->replicate();
        $product->forceFill(['name' => 'Accesorio interno', 'catalog_name' => 'Accesorio interno', 'catalog_handle' => 'staff-internal', 'sku' => 'STAFF-PRIVATE'])->save();
        $presentation = app(\App\Services\Cashier\PosPriceService::class)->presentation($product);
        $items = [['presentation_id' => $presentation, 'quantity' => 1]];
        $this->verified()->postJson($this->customerUrl(), $this->operation('propose', 0, ['items' => $items]))->assertUnprocessable();
        $this->actingAs($this->admin, 'api')->postJson($this->staffUrl(), $this->operation('propose', 0, ['items' => $items]))->assertOk()
            ->assertJsonPath('data.draft.items.0.presentation_id', $presentation)->assertJsonPath('data.accepted_revision', null);
        $this->assertDatabaseCount('sales', 0);
        $this->assertDatabaseCount('inventory_movements', 0);
    }

    public function test_proposal_history_exact_acceptance_and_new_revision_invalidation_have_no_transaction_side_effects(): void
    {
        $this->actingAs($this->admin, 'api');
        $payload = $this->operation('propose', 0, ['items' => [['presentation_id' => $this->presentation, 'quantity' => 5]]]);
        $this->postJson($this->staffUrl(), $payload)->assertOk()->assertJsonPath('data.revision', 1)->assertJsonPath('data.original.items.0.quantity', '2')->assertJsonPath('data.draft.items.0.quantity', '5');
        $this->postJson($this->staffUrl(), $payload)->assertOk()->assertJsonCount(1, 'data.history');
        $this->verified()->postJson($this->customerUrl(), $this->operation('accept', 1, ['proposal_revision' => 99]))->assertConflict();
        $this->verified()->postJson($this->customerUrl(), $this->operation('accept', 1, ['proposal_revision' => 1]))->assertOk()->assertJsonPath('data.accepted_revision', 1)->assertJsonPath('data.original.items.0.quantity', '2');
        $this->postJson($this->staffUrl(), $this->operation('propose', 2, ['items' => [['presentation_id' => $this->presentation, 'quantity' => 6]]]))->assertOk()->assertJsonPath('data.accepted_revision', null)->assertJsonPath('data.proposal_revision', 3);
        foreach (['sales', 'inventory_movements', 'pos_drafts'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
        $this->assertDatabaseCount('public_request_activities', 3);
    }

    public function test_comments_are_bidirectional_conflicts_and_reused_operation_payloads_are_rejected(): void
    {
        $this->actingAs($this->admin, 'api');
        $first = $this->operation('information', 0);
        $this->postJson($this->staffUrl(), $first)->assertOk()->assertJsonPath('data.attention', 'customer');
        $this->verified()->postJson($this->customerUrl(), $this->operation('comment', 1))->assertOk()->assertJsonPath('data.attention', 'administrator');
        $this->postJson($this->staffUrl(), $this->operation('comment', 0))->assertConflict();
        $this->postJson($this->staffUrl(), array_replace($first, ['message' => 'Otro contenido']))->assertConflict();
        $this->assertDatabaseCount('public_request_activities', 2);
        $this->getJson($this->staffUrl())->assertOk()->assertJsonPath('data.history.0.kind', 'customer')->assertJsonPath('data.history.1.kind', 'staff');
    }

    public function test_private_link_grants_only_its_request_and_staff_permission_is_still_required(): void
    {
        Mail::fake();
        $this->getJson($this->customerUrl())->assertOk()->assertJsonMissingPath('data.customer.customer_id');
        $this->get('/pedido/'.$this->token.'/events')->assertOk()->assertHeader('Content-Type', 'text/event-stream; charset=UTF-8');
        $this->withSession(['request_access' => [$this->uuid => now()->subMinute()->timestamp]])->getJson($this->customerUrl())->assertOk();
        $this->getJson('/pedido/'.$this->uuid.'/collaboration')->assertNotFound();
        $this->getJson('/pedido/'.$this->token.'x/collaboration')->assertNotFound();
        $this->get('/pedido/'.$this->id.'/events')->assertNotFound();
        Mail::assertNothingSent();
        $this->actingAs($this->admin, 'api');
        DB::table('user_permission_denials')->insert(['user_id' => $this->admin->id, 'permission' => 'sales.record_own']);
        $this->getJson($this->staffUrl())->assertForbidden();
        $this->get('/api/cashier/public-requests/'.$this->id.'/collaboration/events')->assertForbidden();
    }

    public function test_guest_identity_code_is_scoped_single_use_and_limits_attempts(): void
    {
        $result = $this->postJson('/pedido/'.$this->token.'/challenge')->assertOk()->json('data');
        $this->withCredentials()->withCookie(config('session.cookie'), session()->getId());
        $code = null;
        Mail::assertSent(PublicRequestAccessCode::class, function ($mail) use (&$code) {
            $code = $mail->code;

            return true;
        });
        $this->postJson('/pedido/'.$this->token.'/verify', ['challenge_id' => $result['challenge_id'], 'code' => '000000'])->assertUnprocessable();
        $this->postJson('/pedido/'.$this->token.'/verify', ['challenge_id' => $result['challenge_id'], 'code' => $code])->assertOk();
        $this->getJson($this->customerUrl())->assertOk();
        $this->postJson('/pedido/'.$this->token.'/verify', ['challenge_id' => $result['challenge_id'], 'code' => $code])->assertUnprocessable();
    }

    public function test_notifications_reminders_and_read_state_are_persistent_and_do_not_resolve_requests(): void
    {
        $this->actingAs($this->admin, 'api');
        DB::table('public_catalog_requests')->where('id', $this->id)->update(['created_at' => now()->subHour()]);
        $service = app(RequestAttention::class);
        $service->reminders();
        $count = DB::table('notifications')->count();
        $service->reminders();
        $this->assertDatabaseCount('notifications', $count);
        $this->getJson('/api/cashier/request-attention')->assertOk()->assertJsonPath('data.unassigned', 1)->assertJsonPath('data.overdue', 1);
        $notification = DB::table('notifications')->value('id');
        $this->postJson('/api/cashier/request-attention/'.$notification.'/read')->assertOk();
        $this->getJson('/api/cashier/request-attention')->assertJsonPath('data.pending', 1);
        $this->assertDatabaseHas('public_catalog_requests', ['id' => $this->id, 'status' => 'received']);
    }

    public function test_collaboration_does_not_share_or_change_device_pos_carts_and_blocks_unaccepted_proposals(): void
    {
        $this->actingAs($this->admin, 'api');
        $this->postJson($this->staffUrl(), $this->operation('propose', 0, ['items' => [['presentation_id' => $this->presentation, 'quantity' => 4]]]))->assertOk();
        $this->postJson('/api/cashier/public-requests/'.$this->id.'/review', ['revision' => 1, 'status' => 'confirmed', 'regulatory_reviewed' => true])->assertConflict();
        $this->assertDatabaseCount('pos_drafts', 0);
        $this->verified()->postJson($this->customerUrl(), $this->operation('information', 1))->assertForbidden();
        $this->postJson($this->staffUrl(), $this->operation('accept', 1, ['proposal_revision' => 1]))->assertForbidden();
    }

    public function test_customer_read_state_and_sse_cursor_do_not_change_acceptance_or_request_status(): void
    {
        $this->actingAs($this->admin, 'api')->postJson($this->staffUrl(), $this->operation('comment', 0))->assertOk();
        $this->verified()->getJson($this->customerUrl())->assertOk()->assertJsonPath('data.customer_unread', 1);
        $this->verified()->postJson($this->customerUrl().'/read', ['revision' => 1])->assertOk();
        $this->verified()->getJson($this->customerUrl())->assertJsonPath('data.customer_unread', 0)->assertJsonPath('data.accepted_revision', null);
        $response = $this->withHeader('Last-Event-ID', '0-1')->get('/api/cashier/public-requests/'.$this->id.'/collaboration/events')->assertOk();
        $this->assertStringContainsString('conexión activa', $response->streamedContent());
        $this->assertDatabaseHas('public_catalog_requests', ['id' => $this->id, 'status' => 'received']);
    }

    public function test_explicit_assistance_draft_needs_customer_submission_and_does_not_create_a_pos_cart(): void
    {
        $uuid = (string) Str::uuid();
        $result = app(PublicCatalogService::class)->receive(['request_id' => $uuid, 'name' => 'Otro cliente', 'phone' => '3120001189', 'email' => 'other@example.test', 'privacy_consent' => true, 'delivery' => false, 'assistance' => true, 'items' => [['presentation_id' => $this->presentation, 'quantity' => 1]]]);
        $request = DB::table('public_catalog_requests')->where('uuid', $uuid)->first();
        $this->assertSame('draft', app(RequestCollaboration::class)->state($request->id, $this->admin)['phase']);
        $service = app(PublicCatalogService::class);
        $service->review($this->admin, $request->id, ['revision' => 0, 'status' => 'under_review']);
        $this->actingAs($this->admin, 'api')->postJson('/api/cashier/public-requests/'.$request->id.'/review', ['revision' => 1, 'status' => 'confirmed', 'regulatory_reviewed' => true])->assertConflict();
        $token = basename(parse_url($result['tracking_url'], PHP_URL_PATH));
        $this->withSession(['request_access' => [$uuid => now()->addHour()->timestamp]])->postJson('/pedido/'.$token.'/collaboration', $this->operation('submit', 1))->assertOk()->assertJsonPath('data.phase', 'submitted');
        $this->assertDatabaseCount('pos_drafts', 0);
        $this->assertDatabaseCount('sales', 0);
    }

    public function test_existing_item_editor_records_a_proposal_without_overwriting_original(): void
    {
        $this->actingAs($this->admin, 'api');
        $this->putJson('/api/cashier/public-requests/'.$this->id.'/items', ['revision' => 0, 'reason' => 'Cambio solicitado por el cliente', 'items' => [['presentation_id' => $this->presentation, 'quantity' => 7]]])->assertOk();
        $this->getJson($this->staffUrl())->assertOk()->assertJsonPath('data.original.items.0.quantity', '2')->assertJsonPath('data.draft.items.0.quantity', '7')->assertJsonPath('data.history.0.action', 'propose');
    }

    public function test_history_is_paginated_without_losing_older_revisions_or_exposing_another_request(): void
    {
        $service = app(RequestCollaboration::class);
        $service->mutate($this->id, $this->operation('comment', 0), $this->admin);
        $first = (array) DB::table('public_request_activities')->first();
        for ($revision = 2; $revision <= 102; $revision++) {
            $row = array_replace($first, ['revision' => $revision, 'operation_id' => (string) Str::uuid()]);
            unset($row['id']);
            DB::table('public_request_activities')->insert($row);
        }
        DB::table('public_request_collaborations')->where('request_id', $this->id)->update(['revision' => 102]);
        $this->actingAs($this->admin, 'api')->getJson($this->staffUrl())->assertOk()->assertJsonCount(100, 'data.history')->assertJsonPath('data.history_before', 3);
        $this->getJson($this->staffUrl().'?before_revision=3')->assertOk()->assertJsonCount(2, 'data.history')->assertJsonPath('data.history.1.revision', 1)->assertJsonPath('data.history_before', null);
    }

    public function test_feature_flag_preserves_normal_requests_but_rejects_unavailable_assistance(): void
    {
        app(RequestCollaboration::class)->mutate($this->id, $this->operation('propose', 0, ['items' => [['presentation_id' => $this->presentation, 'quantity' => 3]]]), $this->admin);
        config(['public_requests.collaboration_enabled' => false]);
        $this->actingAs($this->admin, 'api')->postJson('/api/cashier/public-requests/'.$this->id.'/review', ['revision' => 1, 'status' => 'confirmed', 'regulatory_reviewed' => true])->assertConflict();
        $this->getJson($this->customerUrl())->assertStatus(503);
        $body = ['request_id' => (string) Str::uuid(), 'name' => 'Cliente', 'phone' => '3120001190', 'email' => 'other@example.test', 'privacy_consent' => true, 'delivery' => false, 'items' => [['presentation_id' => $this->presentation, 'quantity' => 1]]];
        $this->postJson('/catalogo/solicitudes', $body + ['assistance' => true])->assertUnprocessable();
        $this->postJson('/catalogo/solicitudes', $body)->assertCreated();
        $this->assertDatabaseCount('public_request_collaborations', 1);
    }

    public function test_customer_history_hides_employee_names_without_changing_internal_attribution(): void
    {
        $this->admin->update(['name' => 'Encargado Nombre Privado']);
        app(RequestCollaboration::class)->mutate($this->id, $this->operation('comment', 0, ['message' => 'Actualización para el cliente.']), $this->admin);
        $public = app(RequestCollaboration::class)->state($this->id);
        $internal = app(RequestCollaboration::class)->state($this->id, $this->admin);
        $this->assertSame('Equipo San Rafael', $public['history'][0]['author']);
        $this->assertSame('Encargado Nombre Privado', $internal['history'][0]['author']);
        $this->assertStringNotContainsString('Encargado Nombre Privado', json_encode($public, JSON_THROW_ON_ERROR));
        $this->assertDatabaseHas('public_request_activities', ['request_id' => $this->id, 'actor_id' => $this->admin->id, 'actor_kind' => 'staff']);
        foreach (['sales', 'inventory_movements', 'pos_drafts'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
    }
}
