<?php

use App\Http\Controllers\API\CashierController as Cashier;
use Illuminate\Support\Facades\Route;

return function (string $auth, string $prefix = '') {
    Route::middleware([$auth, 'throttle:90,1'])->prefix($prefix.'/cashier')->group(function () {
        Route::post('stock-requests', [Cashier::class, 'requestStock']);
        Route::post('prices', [Cashier::class, 'savePrice']);
        Route::get('context', [Cashier::class, 'context']);
        Route::get('sales', [Cashier::class, 'index']);
        Route::post('sales', [Cashier::class, 'store']);
        Route::get('sales/{sale}/receipt.pdf', [Cashier::class, 'pdf'])->whereNumber('sale');
        Route::get('sales/{sale}', [Cashier::class, 'show'])->whereNumber('sale');
        Route::post('sales/{sale}/cancellation-requests', [Cashier::class, 'requestCancellation'])->whereNumber('sale');
        Route::get('cancellation-requests', [Cashier::class, 'requests']);
        foreach (['approve', 'reject'] as $action) {
            Route::post('cancellation-requests/{cancellation}/'.$action, [Cashier::class, 'decide'])->whereNumber('cancellation')->defaults('action', $action);
        }
    });
};
