<?php

use App\Http\Controllers\API\AdjustmentRequestController as C;
use Illuminate\Support\Facades\Route;

return function (string $auth, string $prefix = '') {
    Route::middleware([$auth, 'throttle:90,1'])->prefix($prefix.'/inventory/adjustment-requests')->group(function () {
        Route::get('/', [C::class, 'index']);
        Route::get('/context', [C::class, 'context']);
        Route::post('/', [C::class, 'store']);
        foreach (['approve', 'reject'] as $decision) {
            Route::post('/{adjustment}/'.$decision, [C::class, 'decide'])->whereNumber('adjustment')->defaults('decision', $decision);
        }
    });
};
