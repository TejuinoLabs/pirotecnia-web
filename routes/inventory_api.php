<?php

use App\Http\Controllers\API\InventoryCatalogController as Catalog;
use App\Http\Controllers\API\OperationalInventoryController as Inventory;
use App\Http\Middleware\InventoryPermission;
use Illuminate\Support\Facades\Route;

return function (string $auth, string $prefix = '') {
    Route::middleware($auth)->prefix($prefix)->group(function () {
        Route::post('events/{event}/departure-passes', [\App\Http\Controllers\API\DeparturePassController::class, 'issue'])->whereNumber('event');
        Route::post('events/{event}/departure-passes/{pass}/revoke', [\App\Http\Controllers\API\DeparturePassController::class, 'revoke'])->whereNumber(['event', 'pass']);
        Route::get('sales/checkouts', [\App\Http\Controllers\API\SaleController::class, 'checkouts']);
        Route::get('sales/checkouts/{uuid}/receipt.pdf', [\App\Http\Controllers\API\SaleController::class, 'checkoutPdf'])->whereUuid('uuid');
        Route::get('sales/{id}/editor', [\App\Http\Controllers\API\SaleController::class, 'editor'])->whereNumber('id');
        Route::put('sales/{id}/correction', [\App\Http\Controllers\API\SaleController::class, 'correct'])->whereNumber('id');
        Route::put('sales/{id}/customer', [\App\Http\Controllers\API\SaleController::class, 'customer'])->whereNumber('id');
        Route::get('sales/{id}/receipt.pdf', [\App\Http\Controllers\API\SaleController::class, 'pdf'])->whereNumber('id');
        foreach ([['get', 'sales', 'index'], ['post', 'sales', 'store'], ['get', 'sales/{id}', 'show'], ['put', 'sales/{id}', 'update'], ['delete', 'sales/{id}', 'destroy']] as [$method, $uri, $action]) {
            Route::$method($uri, [\App\Http\Controllers\API\SaleController::class, $action]);
        }
        Route::get('products/identify', [\App\Http\Controllers\API\ProductIdentificationController::class, 'identify'])->middleware('throttle:90,1');
        $adminCatalog = \App\Http\Controllers\API\ProductAdminCatalogController::class;
        Route::get('products/admin-table', [$adminCatalog, 'index']);
        Route::get('products/admin-table/options', [$adminCatalog, 'options']);
        Route::post('products/admin-table/{product}/sku', [$adminCatalog, 'generateSku'])->whereNumber('product');
        Route::post('products/admin-table/{product}/basic-presentation', [$adminCatalog, 'createBasicPresentation'])->whereNumber('product');
        Route::post('products/admin-table/bulk', [$adminCatalog, 'bulk']);
        Route::post('products/admin-table/export', [$adminCatalog, 'export']);
        Route::post('products/admin-table/labels', [$adminCatalog, 'labels']);
        Route::get('products/admin-table/labels', [$adminCatalog, 'labels']);
        Route::get('products/admin-table/labels/search', [$adminCatalog, 'labelSearch']);
        Route::post('products/admin-table/labels/preview', [$adminCatalog, 'labelPreview']);
        Route::post('products/admin-table/labels/pdf', [$adminCatalog, 'labelPdf']);
        Route::post('products/admin-table/labels/print', [$adminCatalog, 'labelPrint']);
        Route::get('products/admin-table/labels/templates', [$adminCatalog, 'labelTemplates']);
        Route::post('products/admin-table/labels/templates', [$adminCatalog, 'saveLabelTemplate']);
        Route::put('products/admin-table/labels/templates/{template}', [$adminCatalog, 'saveLabelTemplate'])->whereUuid('template');
        Route::delete('products/admin-table/labels/templates/{template}', [$adminCatalog, 'deleteLabelTemplate'])->whereUuid('template');
        $author = \App\Http\Controllers\API\ProductAuthoringController::class;
        Route::get('products/authoring/context', [$author, 'context']);
        Route::post('products/authoring/media', [$author, 'media']);
        Route::get('products/authoring/drafts', [$author, 'drafts']);
        Route::get('products/authoring/drafts/{uuid}', [$author, 'draft'])->whereUuid('uuid');
        Route::put('products/authoring/drafts/{uuid}', [$author, 'saveDraft'])->whereUuid('uuid');
        Route::post('products/authoring/drafts/{uuid}/publish', [$author, 'publish'])->whereUuid('uuid');
        Route::post('products/authoring/validate/{section}', [$author, 'validateSection']);
        Route::get('products/authoring/{id}', [$author, 'show'])->whereNumber('id');
        Route::get('products/authoring/{id}/history', [$author, 'history'])->whereNumber('id');
        Route::put('products/authoring/{id}/{section}', [$author, 'save'])->whereNumber('id');
        Route::put('products/attribute-applicability/{definition}', [$author, 'attributeRoles'])->whereNumber('definition');
        $matrix = \App\Http\Controllers\API\PresentationPriceMatrixController::class;
        Route::get('products/price-matrix', [$matrix, 'index']);
        Route::put('products/price-matrix', [$matrix, 'save']);
        Route::post('products/price-matrix/preview', [$matrix, 'preview']);
        Route::post('products/price-matrix/legacy-preview', [$matrix, 'legacyPreview']);
        Route::post('products/price-matrix/workbook-preview', [$matrix, 'workbookPreview']);
        Route::post('products/price-matrix/workbook-review', [$matrix, 'workbookReview']);
        Route::post('products/price-matrix/workbook-confirm', [$matrix, 'workbookConfirm']);
        $search = \App\Http\Controllers\API\ProductSearchController::class;
        Route::get('products/search/options', [$search, 'options']);
        Route::get('products/search/families', [$search, 'families']);
        Route::post('products/search/families', [$search, 'saveFamily']);
        Route::put('products/search/families/{family}', [$search, 'saveFamily'])->whereNumber('family');
        Route::post('products/search/assign', [$search, 'assign']);
        Route::get('products/search/misses', [$search, 'misses']);
        Route::post('products/search/misses/{miss}/resolve', [$search, 'resolve'])->whereNumber('miss');
        Route::post('products/search/misses/{miss}/discard', [$search, 'discard'])->whereNumber('miss');
        Route::get('products/search/export', [$search, 'export']);
        Route::post('products/search/import', [$search, 'import'])->middleware('throttle:20,1');
        Route::get('products/{product}/search-terms', [$search, 'terms'])->whereNumber('product');
        Route::put('products/{product}/search-terms', [$search, 'saveTerms'])->whereNumber('product');
        $presentations = \App\Http\Controllers\API\ProductPresentationController::class;
        Route::get('products/catalog', [$presentations, 'index']);
        Route::post('products/catalog', [$presentations, 'save']);
        Route::get('products/catalog/{product}', [$presentations, 'show'])->whereNumber('product');
        Route::put('products/catalog/{product}', [$presentations, 'save'])->whereNumber('product');
        Route::get('products/{product}/presentations', [$presentations, 'presentations'])->whereNumber('product');
        Route::post('products/{product}/presentations', [$presentations, 'savePresentation'])->whereNumber('product');
        Route::put('products/{product}/presentations/{presentation}', [$presentations, 'savePresentation'])->whereNumber(['product', 'presentation']);
        Route::get('products/{product}/presentations/{presentation}/history', [$presentations, 'history'])->whereNumber(['product', 'presentation']);
        $csv = \App\Http\Controllers\API\ProductCsvController::class;
        Route::get('products/csv/options', [$csv, 'options']);
        Route::get('products/csv/export', [$csv, 'export']);
        Route::post('products/csv/preview', [$csv, 'preview'])->middleware('throttle:20,1');
        Route::get('products/csv/imports/{import}', [$csv, 'show'])->whereUuid('import');
        Route::post('products/csv/imports/{import}/confirm', [$csv, 'confirm'])->whereUuid('import')->middleware('throttle:20,1');
        $ops = \App\Http\Controllers\API\InventoryOperationsController::class;
        foreach ([
            ['get', 'inventory/options', 'options'], ['get', 'inventory/events', 'events'], ['get', 'inventory/overview', 'overview'], ['get', 'inventory/needs', 'needs'], ['get', 'inventory/needs/export', 'exportNeeds'], ['get', 'inventory/movements/export', 'exportLedger'], ['get', 'inventory/health', 'health'],
            ['get', 'inventory/supply-policy', 'policy'], ['put', 'inventory/supply-policy', 'savePolicy'], ['put', 'inventory/minimums', 'minimum'], ['post', 'inventory/quick-movements', 'movement'],
            ['get', 'inventory/transfer-destinations', 'destinations'], ['get', 'inventory/transfers', 'transfers'], ['post', 'inventory/transfers', 'createTransfer'], ['get', 'inventory/transfers/{transfer}', 'transfer'], ['post', 'inventory/transfers/{transfer}/{action}', 'transitionTransfer'],
            ['post', 'events/{event}/inventory-requirements', 'addRequirement'], ['patch', 'events/{event}/inventory-requirements/{requirement}', 'changeRequirement'], ['get', 'events/{event}/inventory-team', 'team'], ['get', 'events/{event}/inventory-supply', 'supply'], ['post', 'events/{event}/inventory-sync', 'sync'],
        ] as [$verb,$uri,$method]) {
            Route::$verb($uri, [$ops, $method]);
        }
        $routes = [
            ['get', 'inventory/dashboard', 'dashboard', 'inventory.view'], ['get', 'inventory/audit', 'audits', 'audit.view'],
            ['get', 'products', 'products', 'products.view'], ['post', 'products', 'saveProduct', 'products.manage'],
            ['get', 'products/{product}', 'product', 'products.view'], ['put', 'products/{product}', 'saveProduct', 'products.manage'],
            ['get', 'inventory', 'inventory', 'inventory.view'], ['get', 'inventory/movements', 'movements', 'inventory.view'],
            ['get', 'inventory/balances/{product}', 'balance', 'inventory.view'], ['post', 'inventory/counts', 'count', 'inventory.adjust'],
            ['post', 'inventory/adjustments', 'adjustment', 'inventory.adjust'], ['post', 'inventory/movements/{movement}/reverse', 'correction', 'inventory.adjust'],
            ['post', 'inventory/locations/{location}/adopt', 'adopt', 'inventory.adjust'],
            ['get', 'purchases', 'purchases', 'purchases.view'], ['post', 'purchases', 'createPurchase', 'purchases.create'],
            ['post', 'purchases/documents/preview', 'previewPurchaseDocument', 'purchases.create'],
            ['post', 'purchases/documents/products', 'createPurchaseDocumentProduct', 'purchases.create'],
            ['post', 'purchases/documents/import', 'importPurchaseDocument', 'purchases.create'],
            ['get', 'purchases/{purchase}', 'purchase', 'purchases.view'], ['put', 'purchases/{purchase}', 'updatePurchase', 'purchases.create'],
            ['delete', 'purchases/{purchase}', 'cancelPurchase', 'purchases.create'],
            ['post', 'purchases/{purchase}/receive', 'receivePurchase', 'purchases.receive'], ['post', 'purchases/{purchase}/cancel', 'cancelPurchase', 'purchases.create'],
            ['get', 'packages', 'packages', 'events.view'], ['post', 'packages', 'savePackage', 'packages.manage'],
            ['get', 'packages/{package}', 'package', 'events.view'], ['put', 'packages/{package}', 'savePackage', 'packages.manage'],
            ['delete', 'packages/{package}', 'deletePackage', 'packages.manage'], ['post', 'packages/{package}/requirements', 'requirement', 'packages.manage'],
            ['post', 'events', 'createEvent', 'events.manage'], ['post', 'events/{event}/requirements/snapshot', 'snapshot', 'events.prepare'],
            ['get', 'events/{event}/inventory-coverage', 'coverage', 'inventory.view'],
            ['get', 'events/{event}/requirements/{requirement}/candidates', 'candidates', 'events.prepare'],
            ['post', 'events/{event}/requirements/{requirement}/allocations', 'allocate', 'events.prepare'],
            ['post', 'requirement-allocations/{allocation}/replace', 'replace', 'events.prepare'],
            ['get', 'event-preparations', 'preparations', 'events.prepare'], ['get', 'events/{event}/preparation', 'preparation', 'events.prepare'],
            ['post', 'events/{event}/preparation/items/{requirement}', 'savePhysicalPreparation', 'events.prepare'],
            ['post', 'events/{event}/preparation/confirm-items', 'confirmPreparationItems', 'events.prepare'],
            ['post', 'events/{event}/preparation/start', 'startPreparation', 'events.prepare'], ['post', 'events/{event}/preparation/complete', 'completePreparation', 'events.prepare'],
            ['post', 'events/{event}/pickings', 'createPicking', 'events.prepare'], ['get', 'events/{event}/pickings/{picking}', 'picking', 'events.prepare'],
            ['post', 'events/{event}/pickings/{picking}/items/{item}/confirm', 'confirmPickingItem', 'events.prepare'],
            ['post', 'events/{event}/pickings/{picking}/complete', 'completePicking', 'events.prepare'],
            ['get', 'events/{event}/dispatches', 'dispatches', 'inventory.view'], ['post', 'events/{event}/dispatches', 'createDispatch', 'inventory.dispatch'],
            ['get', 'event-dispatches/{dispatch}', 'dispatch', 'inventory.view'], ['post', 'event-dispatches/{dispatch}/confirm', 'confirmDispatch', 'inventory.dispatch'],
            ['put', 'event-dispatches/{dispatch}/identity', 'identifyDispatch', 'inventory.dispatch'],
            ['post', 'events/{event}/returns', 'createReturn', 'inventory.return'], ['post', 'event-returns/{return}/confirm', 'confirmReturn', 'inventory.return'],
        ];
        foreach ($routes as [$verb, $uri, $method, $permission]) {
            Route::$verb($uri, [Inventory::class, $method])->middleware(InventoryPermission::class.':'.$permission);
        }
        // Ownership checks are performed by the technician service; no warehouse access is needed.
        Route::get('technician/events/{event}/dispatch', [Inventory::class, 'technicianDispatch'])->middleware('throttle:120,1');
        Route::post('technician/dispatches/{dispatch}/receive', [Inventory::class, 'receiveTechnician'])->middleware('throttle:120,1');
        foreach (['categories', 'attributes', 'effects', 'colors', 'locations', 'profiles', 'inventory-protection-rules', 'allocation-rules'] as $catalog) {
            $uri = in_array($catalog, ['inventory-protection-rules', 'allocation-rules'], true) ? $catalog : 'inventory/catalogs/'.$catalog;
            foreach (['get' => 'index', 'post' => 'save'] as $verb => $method) {
                Route::$verb($uri, [Catalog::class, $method])->defaults('catalog', $catalog)->middleware(InventoryPermission::class.':'.($verb === 'get' ? 'inventory.view' : 'rules.manage'));
            }
            foreach (['get' => 'show', 'put' => 'save', 'delete' => 'destroy'] as $verb => $method) {
                Route::$verb($uri.'/{id}', [Catalog::class, $method])->defaults('catalog', $catalog)->middleware(InventoryPermission::class.':'.($verb === 'get' ? 'inventory.view' : 'rules.manage'));
            }
        }
    });
};
