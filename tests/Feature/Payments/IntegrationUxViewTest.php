<?php

namespace Tests\Feature\Payments;

use Illuminate\Support\Facades\Blade;
use Tests\TestCase;

class IntegrationUxViewTest extends TestCase
{
    public function test_active_account_and_pdv_terminal_hide_redundant_actions(): void
    {
        $account = (object) ['id' => 1, 'external_user_id' => '123456789', 'environment' => 'test', 'auth_type' => 'oauth', 'status' => 'connected', 'last_error' => null, 'last_synced_at' => '2026-12-27 15:00:00'];
        $other = clone $account;
        $other->id = 2;
        $other->external_user_id = '987654321';
        $source = file_get_contents(resource_path('views/panel/integrations/mercadopago.blade.php'));
        $source = str_replace(["@extends('templates.adminlte')", "@section('main-content')", '@endsection'], '', $source);
        $data = [
            'errors' => new \Illuminate\Support\ViewErrorBag,
            'accounts' => collect([$account, $other]), 'active' => $account, 'activeId' => 1,
            'permissions' => ['payments.accounts.link', 'payments.accounts.switch', 'payments.accounts.disconnect', 'payments.terminals.manage', 'payments.terminals.assign', 'payments.reconcile'],
            'terminals' => collect([(object) ['id' => 10, 'account_id' => 1, 'register_id' => 3, 'active' => true, 'configuring' => false, 'available' => true, 'operating_mode' => 'PDV', 'external_id' => 'TEST_TERMINAL_123456', 'model' => 'SYNTHETIC', 'store_id' => '11', 'pos_id' => '22']]),
            'registers' => collect([(object) ['id' => 3, 'name' => 'Mostrador']]),
            'transactions' => collect(), 'manualConfigured' => true, 'environment' => 'test',
        ];
        $html = Blade::render($source, $data);
        $this->assertStringNotContainsString('action="'.route('integrations.mercadopago.activate', 1).'"', $html);
        $this->assertStringContainsString('action="'.route('integrations.mercadopago.activate', 2).'"', $html);
        $this->assertStringNotContainsString('action="'.route('integrations.mercadopago.pdv', 10).'"', $html);
        $this->assertStringNotContainsString('type="checkbox" name="confirm"', $html);
        $this->assertStringContainsString('type="hidden" name="confirm" value="1"', $html);
        $this->assertStringContainsString('mp-confirm-title', $html);
        $this->assertStringContainsString('Configurada en PDV', $html);
        $this->assertStringContainsString('Mostrador', $html);
        $this->assertStringContainsString('•••• 6789', $html);
        file_put_contents('/private/tmp/psr-mp-ux-render.html', $html);
        session()->flash('integration_error', 'Solicitar modo PDV — Mercado Pago respondió HTTP 403. El proveedor no autorizó esta operación.');
        session()->flash('integration_diagnostic', ['operation' => 'Solicitar modo PDV', 'http_status' => 403, 'provider_code' => 'operation_denied', 'provider_message' => 'Provider denied this operation.', 'causes' => ['terminal_denied Additional explanation from provider.'], 'request_id' => 'mp-request-fixture']);
        $errorHtml = Blade::render($source, $data);
        $this->assertStringContainsString('Respuesta HTTP', $errorHtml);
        $this->assertStringContainsString('operation_denied', $errorHtml);
        $this->assertStringContainsString('mp-request-fixture', $errorHtml);
        file_put_contents('/private/tmp/psr-mp-error-render.html', $errorHtml);

    }
}
