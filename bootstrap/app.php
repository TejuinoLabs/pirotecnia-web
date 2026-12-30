<?php

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Configuration\Exceptions;
use Illuminate\Foundation\Configuration\Middleware;

return Application::configure(basePath: dirname(__DIR__))
    ->withRouting(
        web: __DIR__.'/../routes/web.php',
        api: __DIR__.'/../routes/api.php',
        commands: __DIR__.'/../routes/console.php',
        health: '/up',
    )
    ->withMiddleware(function (Middleware $middleware) {
        $middleware->append(\App\Http\Middleware\PosIncidentContext::class);
        $middleware->trimStrings(except: ['scan_code']);
        $middleware->appendToPriorityList(\Illuminate\Auth\Middleware\Authenticate::class, \App\Http\Middleware\AuthorizationBoundary::class);
        $middleware->appendToGroup('api', \App\Http\Middleware\AuthorizationBoundary::class);
        $middleware->appendToGroup('web', \App\Http\Middleware\AuthorizationBoundary::class);
        $middleware->prependToGroup('api', \App\Http\Middleware\MeasurePerformance::class);
        $middleware->prependToGroup('web', \App\Http\Middleware\MeasurePerformance::class);
        $middleware->validateCsrfTokens(except: [
            '/print-ticket',
            '/payments/mercadopago/webhook',
        ]);
    })
    ->withExceptions(function (Exceptions $exceptions) {
        $decryptionCause = static function (\Throwable $error): ?\Illuminate\Contracts\Encryption\DecryptException {
            for ($cause = $error; $cause; $cause = $cause->getPrevious()) {
                if ($cause instanceof \Illuminate\Contracts\Encryption\DecryptException) {
                    return $cause;
                }
            }

            return null;
        };
        $exceptions->dontReport([\App\Exceptions\EncryptedDataUnavailable::class]);
        $exceptions->report(function (\Throwable $error) use ($decryptionCause) {
            $e = $decryptionCause($error);
            if (! $e) {
                return null;
            }
            $reference = request()->attributes->get('encryption_incident_reference') ?? 'ENC-'.\Illuminate\Support\Str::uuid();
            request()->attributes->set('encryption_incident_reference', $reference);
            $source = collect($e->getTrace())->first(fn ($frame) => isset($frame['file']) && str_starts_with($frame['file'], app_path()));
            \Illuminate\Support\Facades\Log::error('encryption.decryption_failed', ['reference' => $reference, 'exception_type' => get_class($e), 'reason' => 'ciphertext_not_authenticated', 'source_file' => isset($source['file']) ? str_replace(base_path().'/', '', $source['file']) : null, 'source_line' => $source['line'] ?? null, 'route' => request()->route()?->getName()]);

            return false;
        });
        $exceptions->render(function (\App\Exceptions\EncryptedDataUnavailable $e, $request) {
            $data = ['message' => $e->getMessage(), 'code' => 'ENCRYPTED_DATA_UNAVAILABLE', 'reference' => $e->reference];

            return $request->expectsJson() || $request->is('api/*') ? response()->json($data, 409)->header('Cache-Control', 'private, no-store') : response()->view('errors.encrypted-data', $data, 409)->header('Cache-Control', 'private, no-store');
        });
        $exceptions->render(function (\Throwable $error, $request) use ($decryptionCause) {
            if (! $decryptionCause($error)) {
                return null;
            }
            $data = ['message' => 'No se puede verificar la integridad de la información cifrada. El incidente fue registrado. No se aplicó una recuperación automática.', 'code' => 'ENCRYPTION_UNAVAILABLE', 'reference' => $request->attributes->get('encryption_incident_reference') ?? 'ENC-'.\Illuminate\Support\Str::uuid()];

            return $request->expectsJson() || $request->is('api/*') ? response()->json($data, 503)->header('Cache-Control', 'private, no-store') : response()->view('errors.encrypted-data', $data, 503)->header('Cache-Control', 'private, no-store');
        });
        $exceptions->shouldRenderJsonWhen(fn ($request, $e) => $request->is('api/*') || $request->expectsJson());
    })->create();
