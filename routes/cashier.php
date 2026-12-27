<?php

use App\Http\Controllers\API\CashierController as Cashier;
use Illuminate\Support\Facades\Route;

return function (string $auth, string $prefix = '') {
    (require __DIR__.'/pos_accounts.php')($auth, $prefix);
    (require __DIR__.'/consignments.php')($auth, $prefix);
    Route::middleware([$auth, \App\Http\Middleware\PosProjection::class, 'throttle:pos'])->prefix($prefix.'/cashier')->group(function () {
        Route::get('decoration-payments/state', [\App\Http\Controllers\API\PosPaymentController::class, 'decorationState']);
        Route::post('drafts/{uuid}/point-payment', [\App\Http\Controllers\API\PosPaymentController::class, 'createDecoration'])->whereUuid('uuid')->defaults('payment_channel', 'point');
        Route::post('drafts/{uuid}/decoration-payment', [\App\Http\Controllers\API\PosPaymentController::class, 'createDecoration'])->whereUuid('uuid')->defaults('payment_channel', 'oauth_online');
        Route::get('qr-payments/report', [\App\Http\Controllers\API\PosPaymentController::class,'report']);
        Route::get('qr-payments/{uuid}/events', [\App\Http\Controllers\API\PosPaymentController::class,'events'])->whereUuid('uuid');
        Route::post('qr-payments/state', [\App\Http\Controllers\API\PosPaymentController::class,'state']);
        Route::post('drafts/{uuid}/qr-payment', [\App\Http\Controllers\API\PosPaymentController::class,'create'])->whereUuid('uuid');
        Route::get('qr-payments/{uuid}', [\App\Http\Controllers\API\PosPaymentController::class,'show'])->whereUuid('uuid');
        Route::post('qr-payments/{uuid}/refresh', [\App\Http\Controllers\API\PosPaymentController::class,'refresh'])->whereUuid('uuid');
        Route::post('qr-payments/{uuid}/cancel', [\App\Http\Controllers\API\PosPaymentController::class,'cancel'])->whereUuid('uuid');
        Route::post('qr-payments/{uuid}/refund', [\App\Http\Controllers\API\PosPaymentController::class, 'refund'])->whereUuid('uuid');
        Route::post('qr-payments/{uuid}/finalize', [\App\Http\Controllers\API\PosPaymentController::class,'finalize'])->whereUuid('uuid');
        Route::get('session', [\App\Http\Controllers\API\PosContinuityController::class, 'session']);
        Route::get('recovery/bootstrap', [\App\Http\Controllers\API\PosContinuityController::class, 'bootstrap']);
        Route::get('recovery/requests/{uuid}', [\App\Http\Controllers\API\PosContinuityController::class, 'result'])->whereUuid('uuid');
        Route::post('incidents', [\App\Http\Controllers\API\PosContinuityController::class, 'incident']);
        Route::post('receipt-share', [Cashier::class, 'shareReceipt']);
        Route::get('payments/pending', [Cashier::class, 'pendingPayments']);
        Route::post('payments/{operation}/approve', [Cashier::class, 'approvePayment'])->whereNumber('operation');
        Route::get('operations', [Cashier::class, 'operationsState']);
        Route::post('registers', [Cashier::class, 'configureRegister']);
        Route::get('shifts', [Cashier::class, 'shifts']);
        Route::post('shifts', [Cashier::class, 'openShift']);
        Route::get('shifts/export', [Cashier::class, 'exportShifts']);
        Route::get('shifts/{shift}', [Cashier::class, 'shift'])->whereNumber('shift');
        Route::post('shifts/{shift}/close', [Cashier::class, 'closeShift'])->whereNumber('shift');
        Route::post('shifts/{shift}/review', [Cashier::class, 'reviewShift'])->whereNumber('shift');
        Route::get('authorizations', [Cashier::class, 'authorizationRequests']);
        Route::post('authorizations/{authorization}', [Cashier::class, 'decideAuthorization'])->whereNumber('authorization');
        Route::post('drafts/{uuid}/authorizations', [Cashier::class, 'requestAuthorization'])->whereUuid('uuid');
        Route::get('request-attention', [\App\Http\Controllers\PublicCatalog\CollaborationController::class, 'attention']);
        Route::post('request-attention/{notification}/read', [\App\Http\Controllers\PublicCatalog\CollaborationController::class, 'readNotification'])->whereUuid('notification');
        Route::get('public-requests/{id}/collaboration/events', [\App\Http\Controllers\PublicCatalog\CollaborationController::class, 'staffEvents'])->whereNumber('id');
        Route::match(['GET', 'POST'], 'public-requests/{id}/collaboration', [\App\Http\Controllers\PublicCatalog\CollaborationController::class, 'staff'])->whereNumber('id');
        Route::get('public-requests/products', [\App\Http\Controllers\API\PublicRequestController::class, 'products']);
        Route::match(['GET', 'PUT'], 'public-requests/{id}/catalog-families', [\App\Http\Controllers\API\PublicRequestController::class, 'catalogFamilies'])->whereNumber('id');
        Route::put('public-requests/{id}/items', [\App\Http\Controllers\API\PublicRequestController::class, 'items'])->whereNumber('id');
        Route::get('public-requests/employees', [\App\Http\Controllers\API\PublicRequestController::class, 'employees']);
        Route::post('public-requests/{id}/read', [\App\Http\Controllers\API\PublicRequestController::class, 'read'])->whereNumber('id');
        Route::get('public-requests', [\App\Http\Controllers\API\PublicRequestController::class, 'inbox']);
        Route::get('public-requests/configuration', [\App\Http\Controllers\API\PublicRequestController::class, 'configuration']);
        Route::put('public-requests/configuration', [\App\Http\Controllers\API\PublicRequestController::class, 'configure']);
        Route::put('public-products/{product}', [\App\Http\Controllers\API\PublicRequestController::class, 'approveProduct'])->whereNumber('product');
        Route::get('public-requests/{id}', [\App\Http\Controllers\API\PublicRequestController::class, 'detail'])->whereNumber('id');
        Route::post('public-requests/{id}/approve-transfer', [\App\Http\Controllers\API\PublicRequestController::class, 'approveTransfer'])->whereNumber('id');
        Route::post('public-requests/{id}/review', [\App\Http\Controllers\API\PublicRequestController::class, 'review'])->whereNumber('id');
        Route::post('public-requests/{id}/assign', [\App\Http\Controllers\API\PublicRequestController::class, 'assign'])->whereNumber('id');
        Route::post('public-requests/{id}/delivery', [\App\Http\Controllers\API\PublicRequestController::class, 'delivery'])->whereNumber('id');
        Route::post('public-requests/{id}/prepare', [\App\Http\Controllers\API\PublicRequestController::class, 'convert'])->whereNumber('id');
        Route::get('customers', [Cashier::class, 'customers']);
        Route::post('customers', [Cashier::class, 'saveCustomer']);
        Route::get('customers/{customer}', [Cashier::class, 'customer'])->whereNumber('customer');
        Route::get('customers/{customer}/edit', [Cashier::class, 'editCustomer'])->whereNumber('customer');
        Route::put('customers/{customer}', [Cashier::class, 'saveCustomer'])->whereNumber('customer');
        Route::get('season-payments/current', [Cashier::class, 'currentSeasonPayment']);
        Route::post('season-payments', [Cashier::class, 'seasonPayment']);
        Route::post('consignments/{operation}/prices', [Cashier::class, 'assignPrices'])->whereNumber('operation');
        Route::get('consignments/{operation}', [Cashier::class, 'consignment'])->whereNumber('operation');
        Route::get('checkouts', [Cashier::class, 'checkouts']);
        Route::get('checkouts/{uuid}', [Cashier::class, 'checkout'])->whereUuid('uuid');
        Route::get('checkouts/{uuid}/receipt.pdf', [Cashier::class, 'checkoutPdf'])->whereUuid('uuid');
        Route::get('drafts', [Cashier::class, 'drafts']);
        Route::get('drafts/legacy', [Cashier::class, 'legacyDrafts']);
        foreach (['suspend', 'resume', 'claim'] as $action) {
            Route::post('drafts/{uuid}/'.$action, [Cashier::class, 'transitionDraft'])->whereUuid('uuid')->defaults('action', $action);
        }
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
        Route::get('products/{product}/presentations', [Cashier::class, 'presentations'])->whereNumber('product');
        Route::get('barcode', [Cashier::class, 'resolveBarcode']);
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
