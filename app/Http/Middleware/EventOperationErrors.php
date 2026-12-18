<?php

namespace App\Http\Middleware;

use App\Services\Inventory\InventoryException;
use Closure;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Str;
use Illuminate\Validation\ValidationException;
use Symfony\Component\HttpKernel\Exception\HttpExceptionInterface;
use Throwable;

class EventOperationErrors
{
    public function handle(Request $request, Closure $next)
    {
        try {
            $response = $next($request);
            if ($response->getStatusCode() < 500) {
                return $response;
            }
            // Laravel's routing pipeline may render the exception before unwinding middleware.
            $error = $response->exception ?? new \RuntimeException('Event operation returned a server error.');
        } catch (Throwable $error) {
            if ($error instanceof HttpExceptionInterface || $error instanceof ValidationException || $error instanceof InventoryException) {
                throw $error;
            }
        }
        $correlation = (string) Str::uuid();
        Log::error('Event operation unavailable', ['correlation_id' => $correlation, 'exception_class' => $error::class,
            'file' => $error->getFile(), 'line' => $error->getLine(),
            'trace' => array_map(fn ($frame) => array_intersect_key($frame, array_flip(['file', 'line', 'class', 'function'])), $error->getTrace())]);

        return response()->json(['message' => 'No se pudo cargar la preparación. Puedes reintentar.', 'code' => 'EVENT_OPERATION_UNAVAILABLE', 'correlation_id' => $correlation], 503);
    }
}
