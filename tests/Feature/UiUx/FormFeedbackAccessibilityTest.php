<?php

namespace Tests\Feature\UiUx;

use Illuminate\Support\Facades\Blade;
use Illuminate\Support\MessageBag;
use Illuminate\Support\ViewErrorBag;
use Tests\TestCase;

class FormFeedbackAccessibilityTest extends TestCase
{
    public function test_package_validation_errors_are_associated_with_controls(): void
    {
        $source = file_get_contents(resource_path('views/livewire/panel/settings/packages/package-form.blade.php'));
        $template = explode('@script', $source)[0];
        $errors = (new ViewErrorBag)->put('default', new MessageBag([
            'name' => 'Indica el nombre.',
            'price' => 'Indica el precio.',
            'experience_id' => 'Selecciona una experiencia válida.',
        ]));
        $html = Blade::render($template, ['errors' => $errors, 'experienceLevels' => [], 'isTabs' => false]);

        foreach (['name', 'price', 'experience_id'] as $field) {
            $this->assertStringContainsString('aria-describedby="package-'.$field.'-error"', $html);
            $this->assertStringContainsString('id="package-'.$field.'-error" role="alert"', $html);
        }
        $this->assertStringContainsString('inputmode="decimal"', $html);
        $this->assertStringContainsString('wire:loading.attr="disabled"', $html);
        $this->assertStringContainsString('Guardando paquete…', $html);
    }
}
