<?php

namespace Tests\Feature\Events;

use App\Models\Event;
use App\Models\Role;
use App\Models\User;
use App\Services\Events\MobileEventPdfLink;
use App\Services\Inventory\InventoryData;
use Barryvdh\DomPDF\Facade\Pdf;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Support\Facades\Auth;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Storage;
use Smalot\PdfParser\Parser;
use Tests\TestCase;

class MobileEventPdfTest extends TestCase
{
    use RefreshDatabase;

    private User $admin;

    private User $technician;

    private Event $event;

    private int $employee;

    protected function setUp(): void
    {
        parent::setUp();
        Storage::fake('local');
        Role::firstOrCreate(['name' => 'admin']);
        $this->seed(\Database\Seeders\AuthorizationSeeder::class);
        $this->admin = User::factory()->create(['role_id' => Role::where('name', 'admin')->value('id'), 'phone' => '3121000000']);
        $this->technician = User::factory()->create(['role_id' => Role::where('name', 'technician')->value('id'), 'phone' => '3121000001']);
        $this->employee = InventoryData::insert('employees', ['user_id' => $this->technician->id, 'name' => 'Técnico asignado', 'email' => $this->technician->email, 'phone' => $this->technician->phone, 'salary' => '333221']);
        $this->event = Event::create(['date' => now()->toDateString(), 'event_date' => now()->addDay(), 'client_name' => 'Cliente de prueba', 'client_address' => 'SECRETO-FISCAL', 'phone' => '3122000000', 'event_address' => 'Salón para instalar', 'price' => 888777, 'advance' => 123456, 'notes' => 'Montaje de prueba']);
        $this->event->employees()->attach($this->employee, ['salary' => 333221]);
    }

    private function technicianUrl(string $version = ''): string
    {
        $response = $this->actingAs($this->technician, 'api')->getJson('/api/'.$version.'event/'.$this->event->id)->assertOk();
        if ($version === '') {
            $response->assertJsonMissingPath('data.price')->assertJsonMissingPath('data.advance')->assertJsonMissingPath('data.contract_url')
                ->assertJsonPath('data.collection_summary', ['total' => '888777.00', 'advance' => '123456.00', 'balance' => '765321.00']);
        }

        return $version === '' ? $response->json('data.pdf_url') : $response->json('pdfUrl');
    }

    public function test_old_app_receives_a_pdf_url_and_external_browser_opens_without_auth_headers(): void
    {
        $pdf = \Mockery::mock(\Barryvdh\DomPDF\PDF::class);
        $pdf->shouldReceive('output')->once()->andReturn('%PDF-operational');
        Pdf::shouldReceive('loadHTML')->once()->withArgs(fn ($html) => str_contains($html, 'Montaje de prueba') && ! str_contains($html, 'SECRETO-FISCAL') && ! str_contains($html, '888777'))->andReturn($pdf);
        $url = $this->technicianUrl();
        $this->assertMatchesRegularExpression('~/documentos/eventos/[A-Za-z0-9_-]+\.pdf$~', $url);
        Auth::forgetGuards();
        $this->get($url)->assertOk()->assertHeader('Content-Type', 'application/pdf')->assertHeader('Content-Disposition', 'inline; filename="evento.pdf"')->assertStreamedContent('%PDF-operational');
        $this->assertGuest('web');
    }

    public function test_v2_keeps_camel_case_and_snake_case_pdf_fields_for_deployed_clients(): void
    {
        $response = $this->actingAs($this->technician, 'api')->getJson('/api/v2/event/'.$this->event->id)->assertOk()->assertJsonMissingPath('price')->assertJsonMissingPath('advance')
            ->assertJsonPath('collection_summary', ['total' => '888777.00', 'advance' => '123456.00', 'balance' => '765321.00']);
        $this->assertNotEmpty($response->json('pdfUrl'));
        $this->assertSame($response->json('pdfUrl'), $response->json('pdf_url'));
    }

    public function test_real_operational_pdf_does_not_reuse_financial_cache_or_expose_private_fields(): void
    {
        $role = InventoryData::insert('product_roles', ['name' => 'Producto']);
        $product = \App\Models\Product::create(['product_role_id' => $role, 'name' => 'Cometa operativa', 'description' => '', 'unit' => 'bolsa']);
        $this->event->products()->attach($product->id, ['quantity' => 7, 'price' => 666777]);
        Storage::disk('local')->put('event-pdfs/event_'.$this->event->id.'.pdf', '%PDF-FINANCIAL-PRIVATE');
        $url = $this->technicianUrl();
        Auth::forgetGuards();
        $response = $this->get($url)->assertOk();
        $bytes = $response->streamedContent();
        $this->assertStringStartsWith('%PDF-', $bytes);
        $text = (new Parser)->parseContent($bytes)->getText();
        $this->assertStringContainsString('Materiales del evento', $text);
        $this->assertStringContainsString('Montaje de prueba', $text);
        $this->assertStringContainsString('Cometa operativa', $text);
        foreach (['SECRETO-FISCAL', '333221', '666777', 'Precio del paquete:', 'Descuento:'] as $private) {
            $this->assertStringNotContainsString($private, $text);
        }
        foreach (['Precio total:', '888,777.00', 'Anticipo:', '123,456.00', 'Saldo por cobrar:', '765,321.00'] as $collection) {
            $this->assertStringContainsString($collection, $text);
        }
        $this->assertSame('%PDF-FINANCIAL-PRIVATE', Storage::disk('local')->get('event-pdfs/event_'.$this->event->id.'.pdf'));
        Storage::disk('local')->assertExists('event-pdfs/operational/event_'.$this->event->id.'.pdf');
        file_put_contents('/tmp/psr-mobile-operational-proof.pdf', $bytes);
    }

    public function test_api_and_pdf_refresh_collection_totals_after_an_advance_changes(): void
    {
        $this->event->update(['price' => '1200.75', 'discount' => '100.00', 'travel_expenses' => '50.50', 'advance' => '200.25']);
        $response = $this->actingAs($this->technician, 'api')->getJson('/api/event/'.$this->event->id)->assertOk()
            ->assertJsonPath('data.collection_summary', ['total' => '1151.25', 'advance' => '200.25', 'balance' => '951.00'])
            ->assertJsonMissingPath('data.price')->assertJsonMissingPath('data.employees.0.salary');
        $url = $response->json('data.pdf_url');
        Auth::forgetGuards();
        $pdf = $this->get($url)->assertOk()->streamedContent();
        $this->assertStringContainsString('951.00', (new Parser)->parseContent($pdf)->getText());
        $this->event->update(['advance' => '500.50']);
        $updated = $this->get($url)->assertOk()->streamedContent();
        $this->assertNotSame($pdf, $updated);
        $this->assertStringContainsString('650.75', (new Parser)->parseContent($updated)->getText());
        $this->actingAs($this->admin, 'api')->getJson('/api/event/'.$this->event->id)->assertOk()
            ->assertJsonPath('data.collection_summary', ['total' => '1151.25', 'advance' => '500.50', 'balance' => '650.75']);
    }

    public function test_pdf_link_checks_assignment_and_active_account_again_at_download(): void
    {
        $url = $this->technicianUrl();
        $this->event->employees()->detach($this->employee);
        Auth::forgetGuards();
        $this->get($url)->assertForbidden();
        $this->event->employees()->attach($this->employee);
        $this->technician->forceFill(['status' => 'inactive'])->save();
        $this->get($url)->assertForbidden();
    }

    public function test_other_event_cannot_issue_link_and_invalid_or_wrong_purpose_tokens_are_rejected(): void
    {
        $other = Event::create(['date' => now()->toDateString(), 'event_date' => now()->addDay(), 'client_name' => 'Ajeno', 'phone' => '3123000000', 'event_address' => 'Otro salón']);
        $this->actingAs($this->technician, 'api')->getJson('/api/event/'.$other->id)->assertForbidden();
        Auth::forgetGuards();
        $this->get('/documentos/eventos/'.str_repeat('a', 100).'.pdf')->assertNotFound();
        $token = basename(app(\App\Services\Events\PublicContractLink::class)->url($this->event->id));
        $this->get('/documentos/eventos/'.$token.'.pdf')->assertNotFound();
    }

    public function test_global_viewers_can_open_and_download_without_supplying_bearer_headers(): void
    {
        $pdf = \Mockery::mock(\Barryvdh\DomPDF\PDF::class);
        $pdf->shouldReceive('output')->once()->andReturn('%PDF-full');
        Pdf::shouldReceive('loadHTML')->once()->withArgs(fn ($html) => str_contains($html, 'SECRETO-FISCAL') && str_contains($html, '888777'))->andReturn($pdf);
        $url = $this->actingAs($this->admin, 'api')->getJson('/api/event/'.$this->event->id)->assertOk()->json('data.pdf_url');
        Auth::forgetGuards();
        $this->get($url)->assertOk()->assertStreamedContent('%PDF-full');
        $this->get($url.'?download=1')->assertOk()->assertHeader('Content-Disposition', 'attachment; filename="evento.pdf"')->assertStreamedContent('%PDF-full');
        $this->get('/api/events/'.$this->event->id.'/pdf')->assertUnauthorized();
    }

    public function test_operational_link_never_upgrades_to_financial_content_after_role_change(): void
    {
        $url = $this->technicianUrl();
        DB::table('inventory_permissions')->insert(['user_id' => $this->technician->id, 'permission' => 'events.view']);
        $this->assertTrue(app(\App\Services\AuthorizationScopes\EventResourceAccess::class)->global($this->technician->fresh()));
        $pdf = \Mockery::mock(\Barryvdh\DomPDF\PDF::class);
        $pdf->shouldReceive('output')->once()->andReturn('%PDF-still-operational');
        Pdf::shouldReceive('loadHTML')->once()->withArgs(fn ($html) => ! str_contains($html, 'SECRETO-FISCAL') && ! str_contains($html, '888777'))->andReturn($pdf);
        Auth::forgetGuards();
        $this->get($url)->assertOk()->assertStreamedContent('%PDF-still-operational');
    }

    public function test_financial_link_stops_working_after_financial_access_is_revoked(): void
    {
        $url = app(MobileEventPdfLink::class)->url($this->admin, $this->event->id);
        $employee = InventoryData::insert('employees', ['user_id' => $this->admin->id, 'name' => 'Administrador asignado', 'email' => $this->admin->email, 'phone' => $this->admin->phone, 'salary' => 0]);
        $this->event->employees()->attach($employee);
        DB::table('user_permission_denials')->insert(['user_id' => $this->admin->id, 'permission' => 'events.view']);
        Pdf::shouldReceive('loadHTML')->never();
        $this->get($url)->assertForbidden();
    }
}
