<?php

namespace App\Http\Middleware;

use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;

/** Correlates transport failures without retaining bodies, query strings or authentication material. */
final class PosIncidentContext
{
    public function handle(Request $r, Closure $next)
    {
        if (! $r->is('api/cashier/*', 'inventory/operations/cashier/*')) {
            return $next($r);
        }
        $id = $r->header('X-POS-Correlation-ID');
        if (! is_string($id) || ! Str::isUuid($id)) {
            $id = (string) Str::uuid();
        }
        $operation = $r->input('request_id');
        if (is_string($operation) && Str::isUuid($operation)) {
            $r->attributes->set('pos_operation_id', $operation);
        }
        $r->attributes->set('pos_correlation_id', $id);
        $r->attributes->set('pos_started', hrtime(true));
        $response = $next($r);
        $response->headers->set('X-POS-Correlation-ID', $id);

        return $response;
    }

    public function terminate(Request $r, $response): void
    {
        if (! $r->attributes->has('pos_correlation_id') || $response->getStatusCode() < 400) {
            return;
        }
        try {
            Log::channel('pos_incidents')->warning('pos_http_failure', ['correlation_id' => $r->attributes->get('pos_correlation_id'), 'incident_id' => 'POS-'.strtoupper(substr(str_replace('-', '', $r->attributes->get('pos_correlation_id')), 0, 12)), 'user_id' => $r->user()?->id, 'operation_id' => $r->attributes->get('pos_operation_id'), 'endpoint' => $r->route()?->uri(), 'method' => $r->method(), 'status' => $response->getStatusCode(), 'duration_ms' => round((hrtime(true) - $r->attributes->get('pos_started')) / 1e6, 2), 'backend' => config('pos.continuity.version')]);
        } catch (\Throwable) {
            error_log('POS incident logging unavailable');
        }
    }
}
