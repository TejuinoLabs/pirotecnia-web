<?php

use App\Http\Controllers\API\CashierController as Cashier;
use Illuminate\Support\Facades\Route;

return function (string $auth, string $prefix = '') {
    Route::middleware([$auth, 'throttle:90,1'])->prefix($prefix.'/cashier')->group(function () {
        Route::get('customers', [Cashier::class, 'customers']);
        Route::post('customers', [Cashier::class, 'saveCustomer']);
        Route::get('customers/{customer}', [Cashier::class, 'customer'])->whereNumber('customer');
        Route::get('customers/{customer}/edit', [Cashier::class, 'editCustomer'])->whereNumber('customer');
        Route::put('customers/{customer}', [Cashier::class, 'saveCustomer'])->whereNumber('customer');
        Route::get('season-payments/current', [Cashier::class, 'currentSeasonPayment']);
        Route::post('season-payments', [Cashier::class, 'seasonPayment']);
        Route::get('checkouts', [Cashier::class, 'checkouts']);
        Route::get('checkouts/{uuid}', [Cashier::class, 'checkout'])->whereUuid('uuid');
        Route::get('checkouts/{uuid}/receipt.pdf', [Cashier::class, 'checkoutPdf'])->whereUuid('uuid');
        Route::get('drafts/current', [Cashier::class, 'currentDraft']);
        Route::post('drafts', [Cashier::class, 'openDraft']);
        Route::get('drafts/{uuid}', [Cashier::class, 'draft'])->whereUuid('uuid');
        Route::put('drafts/{uuid}', [Cashier::class, 'saveDraft'])->whereUuid('uuid');
        Route::post('drafts/{uuid}/confirm', [Cashier::class, 'confirmDraft'])->whereUuid('uuid');
        Route::delete('drafts/{uuid}', [Cashier::class, 'cancelDraft'])->whereUuid('uuid');
        Route::post('stock-requests', [Cashier::class, 'requestStock']);
        Route::get('catalog-candidates', [Cashier::class, 'catalogCandidates']);
        Route::post('catalog-capture', [Cashier::class, 'captureCatalog']);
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
