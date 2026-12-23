<?php

namespace Tests\Feature\UiUx;

use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

class ModalAccessibilityTest extends TestCase
{
    public function test_dialog_has_a_name_and_a_close_action_even_with_custom_header(): void
    {
        $html = Blade::render('<x-modal id="review" title="Revisar"><x-slot:header>Resumen personalizado</x-slot:header><x-slot:body>Contenido</x-slot:body></x-modal>');

        $this->assertSame(1, substr_count($html, 'id="review"'));
        $this->assertStringContainsString('aria-labelledby="review-title"', $html);
        $this->assertStringContainsString('id="review-title"', $html);
        $this->assertStringContainsString('aria-modal="true"', $html);
        $this->assertStringContainsString('aria-label="Cerrar diálogo"', $html);
        $this->assertStringContainsString('Resumen personalizado', $html);
        $this->assertStringContainsString('data-app-modal', $html);
    }
}
