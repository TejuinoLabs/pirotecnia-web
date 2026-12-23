<?php

namespace Tests\Feature\UiUx;

use Tests\TestCase;

class LoginAccessibilityTest extends TestCase
{
    public function test_login_has_a_visible_heading_and_public_exit(): void
    {
        $this->get('/login')->assertOk()
            ->assertSee('<h1 class="mt-2 font-headline text-2xl font-bold">Iniciar sesión</h1>', false)
            ->assertSee('href="/">Volver al inicio</a>', false)
            ->assertSee('autocomplete="current-password"', false);
    }

    public function test_validation_errors_are_associated_with_preserved_inputs(): void
    {
        $response = $this->withSession([
            '_old_input' => ['email' => 'persona@example.test'],
            'errors' => (new \Illuminate\Support\ViewErrorBag)->put('default', new \Illuminate\Support\MessageBag([
                'email' => ['Revisa tu correo.'], 'password' => ['Escribe tu contraseña.'],
            ])),
        ])->get('/login')->assertOk();

        $response->assertSee('value="persona@example.test"', false)
            ->assertSee('aria-describedby="email-error"', false)
            ->assertSee('id="email-error"', false)
            ->assertSee('aria-describedby="password-error"', false)
            ->assertSee('id="password-error"', false)
            ->assertSee('aria-invalid="true"', false);
    }
}
