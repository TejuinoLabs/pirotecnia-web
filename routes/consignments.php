<?php

use App\Http\Controllers\API\ConsignmentController as C;
use Illuminate\Support\Facades\Route;

return function (string $auth, string $prefix = '') {
    Route::post($prefix.'/cashier/drafts/{uuid}/consignment-intent', [C::class, 'intent'])->middleware($auth)->whereUuid('uuid');
    Route::middleware([$auth, 'throttle:90,1'])->prefix($prefix.'/cashier/consignment-accounts')->group(function () {
        Route::get('/report.csv', [C::class, 'report']);
        Route::get('/', [C::class, 'index']);
        Route::post('/', [C::class, 'store']);
        Route::post('/{season}/preview', [C::class, 'preview'])->whereNumber('season');
        Route::get('/{season}/scan', [C::class, 'scan'])->whereNumber('season');
        Route::post('/{season}/documents', [C::class, 'document'])->whereNumber('season');
        Route::get('/{season}/receipts/{operation}', [C::class, 'receipt'])->whereNumber(['season', 'operation']);
        Route::get('/{season}', [C::class, 'show'])->whereNumber('season');
        Route::post('/{season}/{action}', [C::class, 'command'])->whereNumber('season')->whereIn('action', ['delivery', 'payment', 'return', 'approve', 'reject', 'refund', 'refund_execute', 'price', 'partial_cut', 'final_cut', 'reopen', 'reverse']);
    });
};
