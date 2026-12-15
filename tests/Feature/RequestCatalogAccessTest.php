<?php

namespace Tests\Feature;

use App\Models\Product;
use App\Models\Role;
use App\Models\User;
use App\Services\PublicCatalog\PublicCatalogService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Mail;
use Illuminate\Support\Str;
use Tests\TestCase;

class RequestCatalogAccessTest extends TestCase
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

    private function privateProduct(string $name = 'Accesorio privado'): array
    {
        $family = DB::table('product_families')->insertGetId(['name' => $name, 'normalized' => Str::slug($name), 'aliases' => '[]', 'active' => true, 'created_by' => $this->admin->id, 'updated_by' => $this->admin->id]);
        $product = new Product;
        $product->forceFill(['name' => $name, 'sku' => 'PRIVATE-'.Str::random(8), 'description' => 'Accesorio de prueba', 'unit' => 'pz', 'product_role_id' => 1, 'sale_price' => '95.00', 'is_sellable' => true, 'requires_document_review' => false])->save();
        DB::table('product_family_product')->insert(['product_id' => $product->id, 'family_id' => $family, 'created_by' => $this->admin->id]);

        return ['family' => $family, 'product' => $product->id, 'presentation' => app(\App\Services\Cashier\PosPriceService::class)->presentation($product)];
    }

    private function familyUrl(): string
    {
        return '/api/cashier/public-requests/'.$this->id.'/catalog-families';
    }

    private function grant(array $families): void
    {
        app(\App\Services\PublicCatalog\RequestCatalogAccess::class)->save($this->admin, $this->id, ['revision' => (int) DB::table('public_catalog_requests')->where('id', $this->id)->value('revision'), 'family_ids' => $families]);
    }

    public function test_admin_can_grant_and_revoke_without_changing_global_publication_or_operations(): void
    {
        $private = $this->privateProduct();
        $this->actingAs($this->admin, 'api')->getJson($this->familyUrl())->assertOk()->assertJsonPath('data.family_ids', []);
        $body = ['revision' => 0, 'family_ids' => [$private['family']]];
        $this->putJson($this->familyUrl(), $body)->assertOk()->assertJsonPath('data.family_ids.0', $private['family'])->assertJsonPath('data.revision', 1);
        $this->putJson($this->familyUrl(), $body)->assertConflict();
        $this->assertDatabaseMissing('public_catalog_entries', ['product_id' => $private['product']]);
        $this->getJson('/api/cashier/public-requests/'.$this->id)->assertJsonPath('data.can_manage_catalog_families', true);
        $this->putJson($this->familyUrl(), ['revision' => 1, 'family_ids' => []])->assertOk();
        $this->assertDatabaseCount('public_request_family_access', 0);
        foreach (['sales', 'inventory_movements', 'pos_drafts', 'public_request_activities'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
    }

    public function test_grants_require_admin_permission_active_families_and_an_editable_request(): void
    {
        $private = $this->privateProduct();
        $role = Role::firstOrCreate(['name' => 'customer']);
        $customer = User::factory()->create(['role_id' => $role->id, 'phone' => '3120000009']);
        $this->actingAs($customer, 'api')->getJson($this->familyUrl())->assertForbidden();
        $this->putJson($this->familyUrl(), ['revision' => 0, 'family_ids' => [$private['family']]])->assertForbidden();
        DB::table('product_families')->where('id', $private['family'])->update(['active' => false]);
        $this->actingAs($this->admin, 'api')->putJson($this->familyUrl(), ['revision' => 0, 'family_ids' => [$private['family']]])->assertUnprocessable();
        $this->putJson($this->familyUrl(), ['revision' => 0, 'family_ids' => [999999]])->assertUnprocessable();
        $this->putJson($this->familyUrl(), ['revision' => 0])->assertUnprocessable();
        DB::table('public_catalog_requests')->where('id', $this->id)->update(['status' => 'completed']);
        $this->putJson($this->familyUrl(), ['revision' => 0, 'family_ids' => []])->assertConflict();
    }

    public function test_private_link_unlocks_only_granted_families_and_revalidates_customer_proposals(): void
    {
        $private = $this->privateProduct();
        $other = $this->privateProduct('Otra familia privada');
        $this->grant([$private['family']]);
        $this->getJson('/catalogo/datos')->assertOk()->assertJsonMissing(['name' => 'Accesorio privado']);
        $url = '/catalogo/datos?'.http_build_query(['solicitud' => $this->token]);
        $this->getJson($url)->assertOk()->assertJsonFragment(['name' => 'Accesorio privado', 'can_request' => true])->assertJsonMissing(['name' => 'Otra familia privada']);
        $this->get('/catalogo?'.http_build_query(['solicitud' => $this->token]))->assertOk()->assertHeader('X-Robots-Tag', 'noindex, nofollow');
        $this->getJson('/catalogo/datos?solicitud=invalid')->assertNotFound();
        $this->getJson('/catalogo/datos?solicitud[]=invalid')->assertNotFound();
        $this->postJson($this->customerUrl(), $this->operation('propose', 0, ['items' => [['presentation_id' => $other['presentation'], 'quantity' => 1]]]))->assertUnprocessable();
        $this->postJson($this->customerUrl(), $this->operation('propose', 0, ['items' => [['presentation_id' => $private['presentation'], 'quantity' => 3]]]))->assertOk();
        $this->grant([]);
        $this->getJson($url)->assertOk()->assertJsonMissing(['name' => 'Accesorio privado']);
        $this->postJson($this->customerUrl(), $this->operation('propose', 1, ['items' => [['presentation_id' => $private['presentation'], 'quantity' => 1]]]))->assertUnprocessable();
    }

    public function test_account_access_requires_verified_matching_email_and_survives_other_devices(): void
    {
        $private = $this->privateProduct();
        $this->grant([$private['family']]);
        $url = '/catalogo?pedido='.$this->id;
        $this->get($url)->assertNotFound();
        $role = Role::firstOrCreate(['name' => 'customer']);
        $customer = User::factory()->create(['role_id' => $role->id, 'phone' => '3120000009', 'email' => 'customer@example.test', 'email_verified_at' => null]);
        $this->actingAs($customer)->get($url)->assertNotFound();
        $customer->forceFill(['email_verified_at' => now(), 'status' => 'active'])->save();
        $this->get('/catalogo')->assertOk()->assertSee('Abrir catálogo de');
        $this->get($url)->assertOk()->assertSee('Volver a enviar solicitud');
        $this->getJson('/catalogo/datos?pedido='.$this->id)->assertOk()->assertJsonFragment(['name' => 'Accesorio privado']);
        $customer->forceFill(['email' => 'someone@example.test'])->save();
        $this->get($url)->assertNotFound();
        $this->getJson('/catalogo/datos?pedido='.$this->id)->assertNotFound();
        $customer->forceFill(['email' => 'customer@example.test'])->save();
        $this->flushSession();
        $this->actingAs($customer)->get($url)->assertOk();
        $this->grant([]);
        $this->get($url)->assertNotFound();
    }

    public function test_customer_draft_and_promotion_estimate_use_request_scope_and_public_receive_cannot_bypass_it(): void
    {
        $private = $this->privateProduct();
        $this->grant([$private['family']]);
        $draft = $this->openDraft();
        $items = [['presentation_id' => $private['presentation'], 'quantity' => 2]];
        $this->postJson('/promociones/estimar', ['items' => $items])->assertUnprocessable();
        $this->postJson('/promociones/estimar', ['items' => $items, 'request_token' => $this->token])->assertOk();
        $selection = [...$draft['payload']['customer'], 'items' => $items, 'delivery' => false];
        $save = ['draft_token' => $draft['draft_token'], 'version' => 0, 'base_revision' => 0, 'operation_id' => (string) Str::uuid(), 'payload' => ['items' => $items, 'customer' => $draft['payload']['customer']]];
        $this->postJson($this->draftUrl(), $save)->assertOk();
        $this->getJson($this->draftUrl())->assertJsonPath('data.payload.items.0.presentation_id', $private['presentation']);
        $this->postJson('/catalogo/solicitudes', [...$selection, 'privacy_consent' => true, 'request_id' => (string) Str::uuid(), 'request_token' => $this->token])->assertUnprocessable();
        $this->grant([]);
        $this->getJson($this->draftUrl())->assertOk()->assertJsonPath('data.payload.items', []);
        $this->postJson($this->customerUrl(), ['action' => 'resubmit', 'operation_id' => (string) Str::uuid(), 'revision' => 0, 'draft_token' => $draft['draft_token'], 'draft_version' => 1, 'selection' => $selection])->assertUnprocessable();
    }

    public function test_inactive_products_and_families_stop_private_access(): void
    {
        $private = $this->privateProduct();
        $this->grant([$private['family']]);
        $url = '/catalogo/datos?'.http_build_query(['solicitud' => $this->token]);
        DB::table('products')->where('id', $private['product'])->update(['active' => false]);
        $this->getJson($url)->assertJsonMissing(['name' => 'Accesorio privado']);
        DB::table('products')->where('id', $private['product'])->update(['active' => true]);
        DB::table('product_families')->where('id', $private['family'])->update(['active' => false]);
        $this->getJson($url)->assertJsonMissing(['name' => 'Accesorio privado']);
    }

    public function test_grants_do_not_transfer_when_customer_changes_contact_email(): void
    {
        $private = $this->privateProduct();
        $this->grant([$private['family']]);
        $role = Role::firstOrCreate(['name' => 'customer']);
        $customer = User::factory()->create(['role_id' => $role->id, 'phone' => '3120000099', 'email' => 'changed@example.test', 'email_verified_at' => now(), 'status' => 'active']);
        $request = DB::table('public_catalog_requests')->find($this->id);
        $contact = json_decode(\Illuminate\Support\Facades\Crypt::decryptString($request->customer), true);
        $contact['email'] = $customer->email;
        DB::table('public_catalog_requests')->where('id', $this->id)->update(['customer' => \Illuminate\Support\Facades\Crypt::encryptString(json_encode($contact))]);
        $this->actingAs($customer)->get('/catalogo?pedido='.$this->id)->assertNotFound();
        $this->grant([$private['family']]);
        $this->get('/catalogo?pedido='.$this->id)->assertOk();
        DB::table('public_catalog_requests')->where('id', $this->id)->update(['status' => 'cancelled']);
        $this->get('/catalogo?pedido='.$this->id)->assertNotFound();
        $this->assertDatabaseCount('public_request_family_access', 1);
    }

    public function test_granted_hidden_family_is_private_and_ungranted_sibling_presentations_remain_hidden(): void
    {
        $private = $this->privateProduct();
        $other = $this->privateProduct('Accesorio excluido');
        $settings = app(\App\Services\Website\WebsiteSettings::class);
        $settings->save($this->admin, ['revision' => 0, ...$settings->read()['configuration'], 'hidden_family_ids' => [$private['family'], $other['family']]]);
        // The root has two inventory variants; only one variant belongs to the granted family.
        $root = new Product;
        $root->forceFill(['name' => 'Paquete privado', 'description' => 'Prueba', 'sku' => 'PRIVATE-ROOT', 'unit' => 'pz', 'product_role_id' => 1, 'is_sellable' => true])->save();
        DB::table('products')->whereIn('id', [$private['product'], $other['product']])->update(['catalog_parent_id' => $root->id]);
        DB::table('product_presentations')->whereIn('id', [$private['presentation'], $other['presentation']])->update(['product_id' => $root->id]);
        $this->grant([$private['family']]);
        $url = '/catalogo/datos?'.http_build_query(['solicitud' => $this->token]);
        $catalog = $this->getJson($url)->assertOk()->json('data');
        $row = collect($catalog['products']['data'])->firstWhere('id', $root->id);
        $this->assertNotNull($row);
        $this->assertSame([$private['presentation']], array_column($row['presentations'], 'id'));
        $this->assertNotContains($other['presentation'], $catalog['requestable_presentations']);
        $this->getJson('/catalogo/datos')->assertJsonMissing(['name' => 'Paquete privado']);
        $this->postJson($this->customerUrl(), $this->operation('propose', 0, ['items' => [['presentation_id' => $other['presentation'], 'quantity' => 1]]]))->assertUnprocessable();
        $this->postJson($this->customerUrl(), $this->operation('propose', 0, ['items' => [['presentation_id' => $private['presentation'], 'quantity' => 1]]]))->assertOk();
    }

    public function test_private_items_can_be_resubmitted_but_another_request_link_does_not_inherit_grants(): void
    {
        $private = $this->privateProduct();
        $this->grant([$private['family']]);
        $draft = $this->openDraft();
        $this->postJson($this->customerUrl(), ['action' => 'resubmit', 'operation_id' => (string) Str::uuid(), 'revision' => 0, 'draft_token' => $draft['draft_token'], 'draft_version' => 0, 'selection' => [...$draft['payload']['customer'], 'delivery' => false, 'items' => [['presentation_id' => $private['presentation'], 'quantity' => 2]]]])->assertOk()->assertJsonPath('data.draft.items.0.presentation_id', $private['presentation']);
        $other = app(PublicCatalogService::class)->receive(['request_id' => (string) Str::uuid(), 'name' => 'Otro cliente', 'phone' => '3120000011', 'privacy_consent' => true, 'delivery' => false, 'items' => [['presentation_id' => $this->presentation, 'quantity' => 1]]]);
        $otherToken = basename(parse_url($other['tracking_url'], PHP_URL_PATH));
        $this->getJson('/catalogo/datos?'.http_build_query(['solicitud' => $otherToken]))->assertOk()->assertJsonMissing(['name' => 'Accesorio privado']);
        foreach (['sales', 'inventory_movements', 'pos_drafts'] as $table) {
            $this->assertDatabaseCount($table, 0);
        }
    }
}
