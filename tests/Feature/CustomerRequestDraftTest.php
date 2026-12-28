<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\PublicCatalog\PublicCatalogService;
use App\Services\PublicCatalog\RequestCollaboration;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class CustomerRequestDraftTest extends TestCase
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

    private function draftUrl(): string
    {
        return '/pedido/'.$this->token.'/borrador';
    }

    private function openDraft(): array
    {
        $this->verified()->get('/catalogo?'.http_build_query(['solicitud' => $this->token]))->assertOk()->assertSee('Volver a enviar solicitud')->assertDontSee('name="assistance"', false);

        return $this->getJson($this->draftUrl())->assertOk()->json('data');
    }

    private function selection(array $draft, int $quantity = 4): array
    {
        return [...$draft['payload']['customer'], 'delivery' => false, 'items' => [['presentation_id' => $this->presentation, 'quantity' => $quantity]]];
    }

    public function test_restore_latest_proposal_in_existing_catalog_without_changing_private_carts(): void
    {
        $this->actingAs($this->admin, 'api')->postJson($this->staffUrl(), $this->operation('propose', 0, ['items' => [['presentation_id' => $this->presentation, 'quantity' => 5]]]))->assertOk();
        $draft = $this->openDraft();
        $this->assertSame('5', $draft['payload']['items'][0]['quantity']);
        $this->assertSame('Cliente de prueba', $draft['payload']['customer']['name']);
        $this->assertSame(1, $draft['base_revision']);
        $this->assertDatabaseCount('public_catalog_requests', 1);
        $this->assertDatabaseCount('public_request_activities', 1);
        foreach (['pos_drafts', 'public_catalog_carts', 'inventory_movements', 'sales'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
    }

    public function test_autosave_persists_without_notifying_and_cancel_only_deletes_unsubmitted_draft(): void
    {
        $draft = $this->openDraft();
        $notifications = DB::table('notifications')->count();
        $payload = ['draft_token' => $draft['draft_token'], 'version' => 0, 'base_revision' => 0, 'operation_id' => (string) Str::uuid(), 'payload' => ['items' => [['presentation_id' => $this->presentation, 'quantity' => 7]], 'customer' => $draft['payload']['customer']]];
        $this->postJson($this->draftUrl(), $payload)->assertOk()->assertJsonPath('data.version', 1);
        $this->postJson($this->draftUrl(), $payload)->assertOk()->assertJsonPath('data.version', 1);
        $this->getJson($this->draftUrl())->assertJsonPath('data.payload.items.0.quantity', '7');
        $this->assertDatabaseCount('notifications', $notifications);
        $this->assertDatabaseCount('public_request_activities', 0);
        $this->deleteJson($this->draftUrl(), ['draft_token' => $draft['draft_token'], 'version' => 1])->assertOk();
        $this->assertDatabaseCount('public_request_customer_drafts', 0);
        $this->assertDatabaseCount('public_catalog_requests', 1);
        $this->assertSame('2', app(RequestCollaboration::class)->state($this->id)['draft']['items'][0]['quantity']);
    }

    public function test_resubmit_preserves_reference_history_and_identity_without_duplicate_requests(): void
    {
        $draft = $this->openDraft();
        $original = app(RequestCollaboration::class)->state($this->id)['original'];
        User::factory()->create(['role_id' => $this->admin->role_id, 'phone' => '3120002299']);
        DB::table('public_catalog_requests')->where('id', $this->id)->update(['assigned_to' => $this->admin->id]);
        $payload = ['operation_id' => (string) Str::uuid(), 'revision' => 0, 'draft_token' => $draft['draft_token'], 'draft_version' => 0, 'action' => 'resubmit', 'selection' => [...$this->selection($draft), 'name' => 'Cliente corregido', 'email' => 'contacto@example.test']];
        $first = $this->postJson($this->customerUrl(), $payload)->assertOk()->assertJsonPath('data.proposal_author', 'customer')->assertJsonPath('data.customer.name', 'Cliente corregido')->assertJsonPath('data.accepted_revision', null)->json('data');
        $this->postJson($this->customerUrl(), $payload)->assertOk()->assertJsonPath('data.reference', $first['reference']);
        $this->assertSame($original, app(RequestCollaboration::class)->state($this->id)['original']);
        $this->assertDatabaseCount('public_catalog_requests', 1);
        $this->assertDatabaseCount('public_request_activities', 1);
        $this->assertDatabaseCount('public_request_customer_drafts', 0);
        $this->assertDatabaseHas('public_catalog_requests', ['id' => $this->id, 'status' => 'under_review']);
        $request = DB::table('public_catalog_requests')->find($this->id);
        $this->assertSame('customer@example.test', app(RequestCollaboration::class)->verificationEmail($request));
        $this->actingAs($this->admin, 'api')->postJson('/api/cashier/public-requests/'.$this->id.'/review', ['revision' => 1, 'status' => 'confirmed', 'regulatory_reviewed' => true])->assertOk();
        $notification = DB::table('notifications')->where('data', 'like', '%El cliente actualiz%')->first();
        $data = json_decode($notification->data, true);
        $this->assertSame('Cliente corregido', $data['customer_name']);
        $this->assertSame($first['reference'], $data['reference']);
        $this->assertNotEmpty($data['summary']);
        $this->assertSame($this->admin->id, (int) $notification->notifiable_id);
        $this->assertSame(1, DB::table('notifications')->where('data', 'like', '%El cliente actualiz%')->count());
        $this->postJson('/pedido/'.$this->token.'/challenge')->assertOk();
        Mail::assertSent(\App\Mail\PublicRequestAccessCode::class, fn ($mail) => $mail->hasTo('customer@example.test'));
        $this->verified()->get('/pedido/'.$this->token)->assertOk()->assertSee('verified:true', false);
        foreach (['sales', 'inventory_movements', 'pos_drafts'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
    }

    public function test_stale_hub_and_draft_edits_are_rejected_and_explicit_rebase_is_required(): void
    {
        $draft = $this->openDraft();
        $this->actingAs($this->admin, 'api')->postJson($this->staffUrl(), $this->operation('propose', 0, ['items' => [['presentation_id' => $this->presentation, 'quantity' => 5]]]))->assertOk();
        $body = ['action' => 'resubmit', 'operation_id' => (string) Str::uuid(), 'revision' => 0, 'draft_token' => $draft['draft_token'], 'draft_version' => 0, 'selection' => $this->selection($draft)];
        $this->postJson($this->customerUrl(), $body)->assertConflict();
        $save = ['operation_id' => (string) Str::uuid(), 'draft_token' => $draft['draft_token'], 'version' => 0, 'base_revision' => 0, 'rebase_revision' => 1, 'payload' => $draft['payload']];
        $this->postJson($this->draftUrl(), $save)->assertOk()->assertJsonPath('data.base_revision', 1)->assertJsonPath('data.version', 1);
        $this->postJson($this->draftUrl(), array_replace($save, ['operation_id' => (string) Str::uuid()]))->assertConflict();
        $this->deleteJson($this->draftUrl(), ['draft_token' => $draft['draft_token'], 'version' => 0])->assertConflict();
        $this->postJson($this->customerUrl(), array_replace($body, ['operation_id' => (string) Str::uuid(), 'revision' => 1, 'draft_version' => 1]))->assertOk();
        $this->assertDatabaseCount('public_catalog_requests', 1);
    }

    public function test_private_link_restores_draft_without_email_code_but_invalid_links_are_rejected(): void
    {
        Mail::fake();
        $this->get('/catalogo?'.http_build_query(['solicitud' => $this->token]))->assertOk()->assertSee('Volver a enviar solicitud');
        $draft = $this->getJson($this->draftUrl())->assertOk()->json('data');
        $this->postJson($this->draftUrl(), ['draft_token' => $draft['draft_token'], 'version' => 0, 'base_revision' => 0, 'operation_id' => (string) Str::uuid(), 'payload' => $draft['payload']])->assertOk();
        $this->deleteJson($this->draftUrl(), ['draft_token' => $draft['draft_token'], 'version' => 1])->assertOk();
        $this->getJson('/pedido/'.$this->uuid.'/borrador')->assertNotFound();
        $this->postJson('/pedido/'.$this->token.'x/borrador', [])->assertNotFound();
        Mail::assertNothingSent();
        $this->assertDatabaseCount('public_request_customer_drafts', 0);
    }

    public function test_resubmission_revalidates_required_information_and_publication_and_preserves_capture(): void
    {
        $draft = $this->openDraft();
        $base = ['operation_id' => (string) Str::uuid(), 'revision' => 0, 'draft_token' => $draft['draft_token'], 'draft_version' => 0, 'action' => 'resubmit', 'selection' => $this->selection($draft)];
        $this->postJson($this->customerUrl(), array_replace($base, ['selection' => array_replace($base['selection'], ['name' => ''])]))->assertUnprocessable();
        DB::table('public_catalog_entries')->update(['active' => false]);
        $this->postJson($this->customerUrl(), $base)->assertUnprocessable();
        $this->assertDatabaseCount('public_request_customer_drafts', 1);
        $this->assertDatabaseCount('public_request_activities', 0);
    }

    public function test_resubmitting_a_previously_accepted_selection_invalidates_the_acknowledgment(): void
    {
        $this->actingAs($this->admin, 'api')->postJson($this->staffUrl(), $this->operation('propose', 0, ['items' => [['presentation_id' => $this->presentation, 'quantity' => 5]]]))->assertOk();
        $this->verified()->postJson($this->customerUrl(), $this->operation('accept', 1, ['proposal_revision' => 1]))->assertOk()->assertJsonPath('data.accepted_revision', 1);
        $draft = $this->openDraft();
        $this->postJson($this->customerUrl(), ['action' => 'resubmit', 'operation_id' => (string) Str::uuid(), 'revision' => 2, 'draft_token' => $draft['draft_token'], 'draft_version' => 0, 'selection' => $this->selection($draft, 6)])->assertOk()->assertJsonPath('data.accepted_revision', null)->assertJsonPath('data.accepted_at', null)->assertJsonPath('data.attention', 'administrator');
        $this->assertDatabaseCount('public_catalog_requests', 1);
        $this->assertDatabaseCount('public_request_activities', 3);
    }

    public function test_cancelled_draft_cannot_overwrite_or_delete_a_new_draft_with_the_same_version(): void
    {
        $old = $this->openDraft();
        $this->deleteJson($this->draftUrl(), ['version' => 0, 'draft_token' => $old['draft_token']])->assertOk();
        $new = $this->openDraft();
        $this->assertNotSame($old['draft_token'], $new['draft_token']);
        $this->postJson($this->draftUrl(), ['version' => 0, 'base_revision' => 0, 'draft_token' => $old['draft_token'], 'operation_id' => (string) Str::uuid(), 'payload' => $old['payload']])->assertConflict();
        $this->deleteJson($this->draftUrl(), ['version' => 0, 'draft_token' => $old['draft_token']])->assertConflict();
        $this->postJson($this->customerUrl(), ['action' => 'resubmit', 'operation_id' => (string) Str::uuid(), 'draft_token' => $old['draft_token'], 'revision' => 0, 'draft_version' => 0, 'selection' => $this->selection($old)])->assertConflict();
        $this->assertDatabaseCount('public_request_customer_drafts', 1);
        $this->assertDatabaseCount('public_request_activities', 0);
    }

    public function test_request_without_email_can_be_edited_and_resubmitted_with_its_private_link(): void
    {
        Mail::fake();
        $uuid = (string) Str::uuid();
        $created = app(PublicCatalogService::class)->receive(['request_id' => $uuid, 'name' => 'Sin correo', 'phone' => '3120001189', 'privacy_consent' => true, 'delivery' => false, 'items' => [['presentation_id' => $this->presentation, 'quantity' => 1]]]);
        $token = basename(parse_url($created['tracking_url'], PHP_URL_PATH));
        $this->get('/pedido/'.$token)->assertOk()->assertDontSee('Enviar código a mi correo');
        $this->get('/catalogo?'.http_build_query(['solicitud' => $token]))->assertOk();
        $draft = $this->getJson('/pedido/'.$token.'/borrador')->assertOk()->json('data');
        $this->postJson('/pedido/'.$token.'/collaboration', ['action' => 'resubmit', 'operation_id' => (string) Str::uuid(), 'revision' => 0, 'draft_version' => 0, 'draft_token' => $draft['draft_token'], 'selection' => ['name' => 'Sin correo', 'phone' => '3120001189', 'delivery' => false, 'privacy_consent' => true, 'items' => [['presentation_id' => $this->presentation, 'quantity' => 2]]]])->assertOk()->assertJsonPath('data.reference', $created['reference']);
        Mail::assertNothingSent();
        $this->assertDatabaseCount('public_catalog_requests', 2);
    }

    public function test_private_link_does_not_reopen_completed_requests_or_bypass_review(): void
    {
        DB::table('public_catalog_requests')->where('id', $this->id)->update(['status' => 'completed']);
        $this->getJson($this->customerUrl())->assertOk()->assertJsonPath('data.read_only', true);
        $this->postJson($this->customerUrl(), $this->operation('comment', 0))->assertOk();
        $this->assertDatabaseHas('public_catalog_requests', ['id' => $this->id, 'status' => 'completed']);
        $this->postJson($this->customerUrl(), $this->operation('propose', 1, ['items' => [['presentation_id' => $this->presentation, 'quantity' => 2]]]))->assertConflict();
        $this->get('/catalogo?'.http_build_query(['solicitud' => $this->token]))->assertConflict();
        $this->assertDatabaseCount('public_request_customer_drafts', 0);
    }
}
