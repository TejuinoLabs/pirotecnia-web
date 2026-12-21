<?php

use App\Http\Controllers\API\PosAccountController as C;
use App\Http\Middleware\PosProjection;
use Illuminate\Support\Facades\Route;

return function (string $auth, string $prefix = '') {
    Route::middleware([$auth, PosProjection::class, 'throttle:pos'])->prefix($prefix.'/cashier/accounts')->group(function () {
        Route::get('tokens', [\App\Http\Controllers\API\PosAccountTokenController::class, 'index']);
        Route::post('tokens', [\App\Http\Controllers\API\PosAccountTokenController::class, 'store']);
        Route::get('tokens/pdf', [\App\Http\Controllers\API\PosAccountTokenController::class, 'pdf']);
        Route::post('tokens/scan', [\App\Http\Controllers\API\PosAccountTokenController::class, 'scan']);
        Route::post('tokens/{token}', [\App\Http\Controllers\API\PosAccountTokenController::class, 'change'])->whereNumber('token');
        Route::post('{uuid}/adopt', [C::class, 'adopt'])->whereUuid('uuid');
        Route::get('{uuid}/recipients', [C::class, 'recipients'])->whereUuid('uuid');
        Route::post('reorganize', [C::class, 'reorganize']);
        Route::get('bootstrap', [C::class, 'bootstrap']);
        Route::get('/', [C::class, 'index']);
        Route::post('/', [C::class, 'store']);
        Route::get('{uuid}', [C::class, 'show'])->whereUuid('uuid');
        Route::put('{uuid}', [C::class, 'save'])->whereUuid('uuid');
        Route::post('{uuid}/activate', [C::class, 'activate'])->whereUuid('uuid');
        Route::get('{uuid}/receipt.pdf', [C::class, 'receipt'])->whereUuid('uuid');
        Route::get('{uuid}/history', [C::class, 'history'])->whereUuid('uuid');
        Route::get('{uuid}/inventory', [C::class, 'inventory'])->whereUuid('uuid');
        Route::post('{uuid}/{action}', [C::class, 'change'])->whereUuid('uuid')->whereIn('action', ['alias', 'ready', 'open', 'cancel', 'transfer']);
    });
};
