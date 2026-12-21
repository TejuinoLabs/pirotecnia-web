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
        $exceptions->shouldRenderJsonWhen(fn ($request, $e) => $request->is('api/*') || $request->expectsJson());
    })->create();
