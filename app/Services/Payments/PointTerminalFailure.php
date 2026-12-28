<?php

namespace App\Services\Payments;

use App\Services\Inventory\InventoryException;
use Illuminate\Http\Client\PendingRequest;
use Illuminate\Http\Client\Response;

/** Safe, bounded diagnostics for terminal administration; never expose response bodies or credentials. */
final class PointTerminalFailure extends InventoryException
{
    public static function response(Response $response, string $operation, PendingRequest $request): self
    {
        $status = $response->status();
        $data = $response->json();
        $data = is_array($data) ? $data : [];
        $authorization = $request->getOptions()['headers']['Authorization'] ?? '';
        $secrets = array_filter([
            $authorization, preg_replace('/^Bearer\s+/i', '', $authorization),
            config('mercadopago.access_token'), config('mercadopago.oauth_client_secret'),
            config('mercadopago.webhook_secret'), config('mercadopago.oauth_webhook_secret'),
        ], fn ($value) => is_string($value) && $value !== '');
        $code = self::text($data['error'] ?? $data['code'] ?? '', $secrets, 100);
        $message = self::text($data['message'] ?? '', $secrets);
        $causes = [];
        foreach (array_slice(array_merge(
            is_array($data['cause'] ?? null) ? $data['cause'] : [],
            is_array($data['errors'] ?? null) ? $data['errors'] : [],
        ), 0, 3) as $cause) {
            if (! is_array($cause)) {
                continue;
            }
            $detail = trim(self::text($cause['code'] ?? '', $secrets, 100).' '.self::text($cause['description'] ?? $cause['message'] ?? '', $secrets));
            if ($detail !== '') {
                $causes[] = $detail;
            }
        }
        $reference = self::text($response->header('X-Request-Id') ?? '', $secrets, 100);
        $description = match (true) {
            $status === 401 => 'El proveedor rechazó la autenticación de la cuenta.',
            $status === 403 => 'El proveedor no autorizó esta operación.',
            $status === 404 => 'El proveedor no encontró el recurso solicitado.',
            $status === 409 => 'El proveedor informó un conflicto con el estado del recurso.',
            $status === 429 => 'El proveedor limitó temporalmente las solicitudes.',
            $status >= 500 => 'El proveedor devolvió un error de servicio; no se confirmó el resultado.',
            default => 'El proveedor no aceptó la solicitud.',
        };
        $summary = $operation.' — Mercado Pago respondió HTTP '.$status.'. '.$description;
        $diagnostic = ['operation' => $operation, 'http_status' => $status, 'provider_code' => $code, 'provider_message' => $message, 'causes' => $causes, 'request_id' => $reference];
        $fullMessage = $summary.($code !== '' ? ' Código: '.$code.'.' : '').($message !== '' ? ' Detalle: '.$message : ' Sin explicación adicional del proveedor.');
        if ($causes) {
            $fullMessage .= ' Causas: '.implode('; ', $causes);
        }
        if ($reference !== '') {
            $fullMessage .= ' Referencia: '.$reference;
        }

        return new self($fullMessage, 'MP_TERMINAL_PROVIDER_REJECTED', ['provider' => $diagnostic, 'summary' => $summary], $status >= 500 || $status === 429 ? 503 : 422);
    }

    public static function connection(string $operation): self
    {
        $message = $operation.' — No se recibió una respuesta de Mercado Pago. Puede tratarse de un problema de conexión o tiempo de espera. El resultado no está confirmado.';

        return new self($message, 'MP_TERMINAL_CONNECTION_UNKNOWN', ['provider' => ['operation' => $operation, 'http_status' => null, 'provider_message' => 'No se recibió una respuesta HTTP. No es posible confirmar el resultado.']], 503);
    }

    public static function verification(InventoryException $error): self
    {
        $message = 'Mercado Pago recibió la solicitud de modo PDV, pero falló la verificación posterior. '.$error->getMessage();
        $diagnostic = $error->errors['provider'] ?? ['operation' => 'Verificar modo PDV', 'provider_message' => $error->getMessage()];
        $diagnostic['setup_accepted'] = true;

        return new self($message, 'MP_TERMINAL_VERIFICATION_FAILED', ['provider' => $diagnostic, 'summary' => 'Solicitud de modo PDV recibida; verificación posterior fallida.'], $error->status);
    }

    public function render($request)
    {
        if ($request->is('api/*') || $request->expectsJson()) {
            return parent::render($request);
        }

        return redirect()->back()->withInput()
            ->with('integration_error', $this->errors['summary'] ?? $this->getMessage())
            ->with('integration_diagnostic', $this->errors['provider'] ?? []);
    }

    private static function text(mixed $value, array $secrets, int $limit = 400): string
    {
        if (! is_string($value) && ! is_numeric($value)) {
            return '';
        }
        $value = str_replace($secrets, '[oculto]', (string) $value);
        $value = preg_replace('/Bearer\s+[^\s"\',;<>]+/i', 'Bearer [oculto]', $value);
        $value = preg_replace('/\b(access_token|refresh_token|client_secret|authorization|api_key|token)["\'\s]*[:=]\s*(?:"[^"]*"|\'[^\']*\'|[^\s,;]+)/i', '$1=[oculto]', $value);
        $value = preg_replace('/https?:\/\/[^\s<>]+/i', '[enlace omitido]', $value);
        $value = preg_replace('/[\p{C}\s]+/u', ' ', strip_tags($value));

        return mb_substr(trim($value ?? ''), 0, $limit);
    }
}
