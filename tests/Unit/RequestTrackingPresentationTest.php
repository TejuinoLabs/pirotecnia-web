<?php

namespace Tests\Unit;

use App\Services\PublicCatalog\RequestTrackingPresentation;
use PHPUnit\Framework\TestCase;

class RequestTrackingPresentationTest extends TestCase
{
    public function test_utf8_names_are_preserved_and_only_exact_duplicate_presentation_suffix_is_removed(): void
    {
        $projection = new RequestTrackingPresentation;
        $items = $projection->items([
            ['name' => 'Diseño de cumpleaños · c/100', 'presentation_label' => 'c/100', 'quantity' => '2', 'unit_price' => '12.50'],
            ['name' => 'Piñata edición México', 'presentation_label' => 'Pieza', 'quantity' => '1', 'unit_price' => null],
            ['name' => "Nombre da\u{FFFD}ado", 'presentation_label' => 'Paquete', 'quantity' => '1'],
        ]);
        $this->assertSame('Diseño de cumpleaños', $items[0]['display_name']);
        $this->assertSame('Diseño de cumpleaños · c/100', $items[0]['name']);
        $this->assertSame('25.00', $items[0]['subtotal']);
        $this->assertSame('Piñata edición México', $items[1]['display_name']);
        $this->assertNull($items[1]['subtotal']);
        $this->assertFalse($items[1]['text_needs_review']);
        $this->assertTrue($items[2]['text_needs_review']);
        $this->assertSame("Nombre da\u{FFFD}ado", $items[2]['display_name']);
    }

    public function test_each_existing_request_state_has_customer_language_and_closure_does_not_claim_delivery(): void
    {
        $projection = new RequestTrackingPresentation;
        foreach (['received', 'under_review', 'pending_information', 'confirmed', 'preparing', 'ready', 'authorized_delivery', 'completed', 'cancelled', 'rejected'] as $status) {
            $view = $projection->status($status);
            $this->assertSame($status, $view['code']);
            $this->assertNotEmpty($view['title']);
            $this->assertNotEmpty($view['description']);
            $this->assertSame(in_array($status, ['completed', 'cancelled', 'rejected']), $view['closed']);
        }
        $this->assertStringNotContainsString('entregada', $projection->status('completed')['title']);
        $this->assertStringNotContainsString('propuesta', $projection->status('cancelled')['description']);
    }
}
