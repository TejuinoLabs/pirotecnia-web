<?php

use App\Http\Controllers\API\CommercialController as C;
use Illuminate\Support\Facades\Route;

return function (string $auth, string $prefix = '') {
    Route::middleware([$auth, 'throttle:90,1'])->prefix($prefix.'/commercial/accounts')->group(function () {
        Route::get('/', [C::class, 'index']);
        Route::get('/context', [C::class, 'context']);
        Route::post('/', [C::class, 'saveAccount']);
        Route::post('/{account}/operations/{operation}/prices', [C::class, 'assignPrices'])->whereNumber(['account', 'operation']);
        Route::get('/{account}', [C::class, 'show'])->whereNumber('account');
        Route::put('/{account}', [C::class, 'saveAccount'])->whereNumber('account');
        Route::post('/{account}/members', [C::class, 'member'])->whereNumber('account');
        Route::get('/{account}/catalog', [C::class, 'catalog'])->whereNumber('account');
        Route::post('/{account}/seasons', [C::class, 'createSeason'])->whereNumber('account');
        Route::post('/{account}/seasons/{season}/close', [C::class, 'closeSeason'])->whereNumber(['account', 'season']);
        Route::get('/{account}/seasons/{season}', [C::class, 'seasonStatement'])->whereNumber(['account', 'season']);
        Route::post('/{account}/stock-reconciliation/{pending}/count', [C::class, 'countStock'])->whereNumber(['account', 'pending']);
        Route::post('/{account}/cuts', [C::class, 'cut'])->whereNumber('account');
        Route::get('/{account}/evidence/{evidence}', [C::class, 'evidence'])->whereNumber(['account', 'evidence']);
        Route::post('/{account}/operations', [C::class, 'create'])->whereNumber('account');
        Route::get('/{account}/operations/{operation}', [C::class, 'operation'])->whereNumber(['account', 'operation']);
        Route::put('/{account}/operations/{operation}', [C::class, 'save'])->whereNumber(['account', 'operation']);
        foreach (['process', 'submit', 'confirm', 'apply', 'reverse', 'upload'] as $action) {
            Route::post('/{account}/operations/{operation}/'.$action, [C::class, $action])->whereNumber(['account', 'operation'])->middleware($action === 'process' ? 'throttle:10,1' : 'throttle:90,1');
        }
        foreach (['cancel', 'reject', 'resolve', 'revise'] as $action) {
            Route::post('/{account}/operations/{operation}/'.$action, [C::class, 'decision'])->defaults('action', $action)->whereNumber(['account', 'operation']);
        }
    });
};
