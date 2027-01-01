<?php

use App\Http\Controllers\API\InventoryCatalogController as Catalog;
use App\Http\Controllers\API\OperationalInventoryController as Inventory;
use App\Http\Middleware\InventoryPermission;
use Illuminate\Support\Facades\Route;

return function (string $auth, string $prefix = '') {
    Route::prefix($prefix)->group(function () {
        Route::get('sales/{id}/receipt.pdf', [\App\Http\Controllers\API\SaleController::class, 'pdf'])->whereNumber('id');
    });
    Route::middleware($auth)->prefix($prefix)->group(function () {
        Route::get('events/{event}/commercial-packages',[\App\Http\Controllers\API\EventPackageContractController::class,'show'])->whereNumber('event');
        Route::post('events/{event}/commercial-packages',[\App\Http\Controllers\API\EventPackageContractController::class,'store'])->whereNumber('event')->middleware(\App\Http\Middleware\EventOperationErrors::class);
        $catalogImports=\App\Http\Controllers\API\PackageCatalogImportController::class;
        Route::post('packages/catalog-imports',[$catalogImports,'upload'])->middleware('throttle:12,1');
        Route::get('packages/catalog-imports/{import}',[$catalogImports,'show'])->whereUuid('import');
        Route::get('packages/catalog-imports/{import}/cover',[$catalogImports,'cover'])->whereUuid('import');
        Route::post('packages/catalog-imports/{import}/confirm',[$catalogImports,'confirm'])->whereUuid('import')->middleware(\App\Http\Middleware\EventOperationErrors::class);
        Route::post('packages/catalog-imports/{import}/landing',[$catalogImports,'landing'])->whereUuid('import')->middleware(\App\Http\Middleware\EventOperationErrors::class);
        $editions=\App\Http\Controllers\API\PackageEditionController::class;
        Route::get('packages/configuration',[$editions,'index']);
        Route::post('packages/configuration',[$editions,'create'])->middleware(\App\Http\Middleware\EventOperationErrors::class);
        Route::get('packages/configuration/products',[$editions,'products']);
        Route::get('packages/{package}/configuration',[$editions,'show'])->whereNumber('package');
        Route::get('packages/{package}/configuration/preview',[$editions,'preview'])->whereNumber('package');
        Route::post('packages/{package}/configuration',[$editions,'save'])->whereNumber('package')->middleware(\App\Http\Middleware\EventOperationErrors::class);
        Route::post('packages/{package}/configuration/{action}',[$editions,'action'])->whereNumber('package')->whereIn('action',['publish','duplicate','archive','rebase'])->middleware(\App\Http\Middleware\EventOperationErrors::class);
        Route::get('packages/{package}/versions/{version}',[$editions,'version'])->whereNumber(['package','version']);
        Route::post('events/{event}/departure-passes', [\App\Http\Controllers\API\DeparturePassController::class, 'issue'])->whereNumber('event');
        Route::post('events/{event}/departure-passes/{pass}/revoke', [\App\Http\Controllers\API\DeparturePassController::class, 'revoke'])->whereNumber(['event', 'pass']);
        Route::get('sales/checkouts', [\App\Http\Controllers\API\SaleController::class, 'checkouts']);
        Route::get('sales/checkouts/{uuid}/receipt.pdf', [\App\Http\Controllers\API\SaleController::class, 'checkoutPdf'])->whereUuid('uuid');
        Route::get('sales/{id}/editor', [\App\Http\Controllers\API\SaleController::class, 'editor'])->whereNumber('id');
        Route::put('sales/{id}/correction', [\App\Http\Controllers\API\SaleController::class, 'correct'])->whereNumber('id');
        Route::put('sales/{id}/customer', [\App\Http\Controllers\API\SaleController::class, 'customer'])->whereNumber('id');

        foreach ([['get', 'sales', 'index'], ['post', 'sales', 'store'], ['get', 'sales/{id}', 'show'], ['put', 'sales/{id}', 'update'], ['delete', 'sales/{id}', 'destroy']] as [$method, $uri, $action]) {
            Route::$method($uri, [\App\Http\Controllers\API\SaleController::class, $action]);
        }
        Route::get('products/identify', [\App\Http\Controllers\API\ProductIdentificationController::class, 'identify'])->middleware('throttle:90,1');
        $adminCatalog = \App\Http\Controllers\API\ProductAdminCatalogController::class;
        Route::get('products/admin-table', [$adminCatalog, 'index']);
        Route::get('products/admin-table/options', [$adminCatalog, 'options']);
        Route::post('products/admin-table/{product}/sku', [$adminCatalog, 'generateSku'])->whereNumber('product');
        Route::post('products/admin-table/{product}/basic-presentation', [$adminCatalog, 'createBasicPresentation'])->whereNumber('product');
        Route::post('products/admin-table/stock/preview', [$adminCatalog, 'stockPreview']);
        Route::post('products/admin-table/stock/confirm', [$adminCatalog, 'stockConfirm']);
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
        Route::get('products/authoring/content-media/{media}', [$author, 'contentMedia'])->whereNumber('media');
        Route::get('products/authoring/primary-image/{product}', [$author, 'contentPrimary'])->whereNumber('product');
        Route::get('products/authoring/library', [$author, 'contentLibrary']);
        Route::post('products/authoring/video-preview', [$author, 'videoPreview']);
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
        Route::post('products/price-matrix/workbook-progress', [$matrix, 'workbookProgress']);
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
        $capture = \App\Http\Controllers\Panel\PurchaseCaptureController::class;
        Route::get('purchase-capture/purchases/{purchase}/document', [$capture, 'purchaseDocument'])->whereNumber('purchase');
        Route::post('purchase-capture/catalog/match', [$capture, 'matches'])->middleware('throttle:30,1');
        Route::post('purchase-capture/catalog', [$capture, 'createProduct']);
        Route::get('purchase-capture/catalog', [$capture, 'catalog'])->middleware('throttle:90,1');
        Route::get('purchase-capture/suppliers', [$capture, 'suppliers'])->middleware('throttle:90,1');
        Route::get('purchase-capture/drafts', [$capture, 'handle']);
        Route::match(['GET', 'PUT'], 'purchase-capture/drafts/{draft}', [$capture, 'handle'])->whereUuid('draft');
        Route::get('purchase-capture/drafts/{draft}/document', [$capture, 'document'])->whereUuid('draft');
        Route::post('purchase-capture/drafts/{draft}/{action}', [$capture, 'handle'])->whereUuid('draft')->whereIn('action', ['confirm', 'attach', 'extract'])->middleware('throttle:12,1');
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
            ['get', 'event-preparations', 'preparations', 'events.preparation.view'], ['get', 'events/{event}/preparation', 'preparation', 'events.preparation.view'],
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
            $route = Route::$verb($uri, [Inventory::class, $method])->middleware(InventoryPermission::class.':'.$permission);
            $cap = ['preparations' => 'view', 'preparation' => 'view', 'savePhysicalPreparation' => 'edit', 'startPreparation' => 'start', 'completePreparation' => 'finalize', 'confirmPreparationItems' => 'finalize', 'createPicking' => 'edit', 'confirmPickingItem' => 'edit', 'completePicking' => 'finalize'][$method] ?? null;
            if ($cap) {
                $route->middleware(InventoryPermission::class.':events.preparation.'.$cap);
            }
            if (in_array($method, ['preparations', 'preparation', 'savePhysicalPreparation', 'confirmPreparationItems', 'startPreparation', 'completePreparation'], true)) {
                $route->middleware(\App\Http\Middleware\EventOperationErrors::class);
            }
        }
        Route::get('events/{event}/change-requests', [\App\Http\Controllers\API\EventChangeController::class, 'show'])->whereNumber('event');
        Route::post('events/{event}/change-requests', [\App\Http\Controllers\API\EventChangeController::class, 'store'])->whereNumber('event');
        Route::post('events/{event}/change-requests/{change}/review', [\App\Http\Controllers\API\EventChangeController::class, 'review'])->whereNumber(['event', 'change']);
        $sheet = \App\Http\Controllers\API\EventTechnicianSheetController::class;
        foreach (['preparation', 'handoff_item'] as $kind) {
            $uri = 'events/{event}/technician-sheet/'.($kind === 'preparation' ? 'preparation' : 'handoff-items').'/{origin}/attachments';
            Route::post($uri, [\App\Http\Controllers\API\EventOperationEvidenceController::class, 'sheetUpload'])->defaults('kind', $kind)->whereNumber('event')->whereNumber('origin');
            Route::get($uri.'/{attachment}', [\App\Http\Controllers\API\EventOperationEvidenceController::class, 'sheetDownload'])->defaults('kind', $kind)->whereNumber('event')->whereNumber('origin')->whereNumber('attachment');
        }
        Route::get('events/{event}/technician-sheet', [$sheet, 'show'])->whereNumber('event')->middleware(\App\Http\Middleware\EventOperationErrors::class);
        Route::get('events/{event}/technician-sheet/history', [$sheet, 'history'])->whereNumber('event')->middleware(\App\Http\Middleware\EventOperationErrors::class);
        Route::post('events/{event}/preparation/items/{requirement}/capture', [$sheet, 'capture'])->whereNumber('event')->whereNumber('requirement')->middleware(\App\Http\Middleware\EventOperationErrors::class);
        $departure = \App\Http\Controllers\API\EventDepartureController::class;
        Route::middleware(\App\Http\Middleware\EventOperationErrors::class)->group(function () {
            $documents = \App\Http\Controllers\API\EventOperationDocumentController::class;
            Route::get('event-operation-documents/preview', [$documents, 'preview']);
            Route::post('event-operation-documents', [$documents, 'generate']);
            $control = \App\Http\Controllers\API\EventOperationControlController::class;
            $evidence = \App\Http\Controllers\API\EventOperationEvidenceController::class;
            Route::post('event-operation-control/incidents/{incident}/attachments', [$evidence, 'upload'])->whereNumber('incident');
            Route::get('event-operation-control/incidents/{incident}/attachments/{attachment}', [$evidence, 'download'])->whereNumber('incident')->whereNumber('attachment');
            Route::get('event-operation-control/notices', [$control, 'notices']);
            Route::get('event-operation-control/incidents', [$control, 'incidents']);
            Route::post('event-operation-control/incidents', [$control, 'report']);
            Route::get('event-operation-control/incidents/{incident}', [$control, 'incident'])->whereNumber('incident');
            Route::post('event-operation-control/incidents/{incident}/review', [$control, 'review'])->whereNumber('incident');
            Route::get('event-operation-control/files/{person}', [$control, 'file'])->whereNumber('person');
            Route::get('event-operation-control/cut', [$control, 'cut']);
            Route::post('event-operation-control/cut', [$control, 'freeze']);
            Route::get('event-operation-control/settings', [$control, 'settings']);
            Route::post('event-operation-control/settings', [$control, 'updateSettings']);
            $equipment = \App\Http\Controllers\API\EventEquipmentController::class;
            Route::get('event-operation-options', [$equipment, 'options']);
            Route::get('event-kit-templates', [$equipment, 'templates']);
            Route::post('event-kit-templates', [$equipment, 'template']);
            Route::post('event-kit-templates/{template}', [$equipment, 'template'])->whereNumber('template');
            Route::get('event-kits', [$equipment, 'kits']);
            Route::post('event-kits', [$equipment, 'create']);
            Route::get('event-kits/{kit}', [$equipment, 'kit'])->whereNumber('kit');
            Route::post('event-kits/{kit}/review', [$equipment, 'review'])->whereNumber('kit');
            Route::get('event-assets', [$equipment, 'assets']);
            Route::post('event-assets/individualize', [$equipment, 'individualize']);
            Route::post('event-assets/{asset}/maintenance', [$equipment, 'maintenance'])->whereNumber('asset');
            Route::get('event-assets/{asset}/photo', [$equipment, 'photo'])->whereNumber('asset');
            Route::post('event-assets/{asset}/photo', [$equipment, 'uploadPhoto'])->whereNumber('asset');
            Route::get('event-assets/{asset}', [$equipment, 'asset'])->whereNumber('asset');
            Route::post('event-identities/tags/{tag}/revoke', [$equipment, 'revoke'])->whereNumber('tag');
            Route::post('event-identities/tags', [$equipment, 'tag']);
            Route::get('event-identities/resolve', [$equipment, 'resolve']);
            $custody = \App\Http\Controllers\API\EventCustodyController::class;
            Route::get('event-custody', [$custody, 'custody']);
            Route::post('event-custody/return-report', [$custody, 'reportReturn']);
            Route::post('event-custody/adjust', [$custody, 'adjust']);
            Route::get('event-custody/{owner}', [$custody, 'custody'])->whereNumber('owner');
            Route::get('event-collections', [$custody, 'collections']);
            Route::post('event-collections', [$custody, 'collect']);
            Route::get('event-collections/{collection}', [$custody, 'collection'])->whereNumber('collection');
            Route::post('event-collections/{collection}/extend', [$custody, 'extend'])->whereNumber('collection');
            Route::post('event-collections/{collection}/intake', [$custody, 'intake'])->whereNumber('collection');
            Route::get('event-custody/return-reports/{report}', [$custody, 'returnReport'])->whereNumber('report');
            Route::post('event-custody/return-reports/{report}/attachments', [$evidence, 'reportUpload'])->whereNumber('report');
            Route::get('event-custody/return-reports/{report}/attachments/{attachment}', [$evidence, 'reportDownload'])->whereNumber('report')->whereNumber('attachment');
            Route::post('event-collections/{collection}/attachments', [$evidence, 'collectionUpload'])->whereNumber('collection');
            Route::get('event-collections/{collection}/attachments/{attachment}', [$evidence, 'collectionDownload'])->whereNumber('collection')->whereNumber('attachment');
            Route::post('event-collections/{collection}/intakes/{intake}/attachments', [$evidence, 'collectionUpload'])->whereNumber('collection')->whereNumber('intake');
            Route::get('event-collections/{collection}/intakes/{intake}/attachments/{attachment}', [$evidence, 'intakeDownload'])->whereNumber('collection')->whereNumber('intake')->whereNumber('attachment');
            Route::get('event-custody-transfers', [$custody, 'transfers']);
            Route::post('event-custody-transfers', [$custody, 'propose']);
            Route::get('event-custody-transfers/{transfer}', [$custody, 'transfer'])->whereNumber('transfer');
            Route::post('event-custody-transfers/{transfer}/{action}', [$custody, 'resolve'])->whereNumber('transfer')->whereIn('action', ['accept', 'reject', 'cancel', 'approve']);
        });
        Route::get('event-departures', [$departure, 'index'])->middleware(\App\Http\Middleware\EventOperationErrors::class);
        Route::post('event-departures', [$departure, 'store'])->middleware(\App\Http\Middleware\EventOperationErrors::class);
        Route::get('event-departures/{departure}', [$departure, 'show'])->whereNumber('departure')->middleware(\App\Http\Middleware\EventOperationErrors::class);
        Route::get('event-departures/{departure}/pass', [$departure, 'pass'])->whereNumber('departure')->middleware(\App\Http\Middleware\EventOperationErrors::class);
        Route::post('event-departures/{departure}/{action}', [$departure, 'mutate'])->whereNumber('departure')->whereIn('action', ['refresh', 'add_events', 'assign_kit', 'deliver', 'receive', 'correct_delivery', 'cancel_handoff', 'issue_pass', 'release', 'cancel', 'extend', 'close', 'release_pending'])->middleware(\App\Http\Middleware\EventOperationErrors::class);
        Route::post('events/{event}/preparation/items/{requirement}/inventory', [Inventory::class, 'resolvePreparationInventory'])->whereNumber('event')->whereNumber('requirement')->middleware(\App\Http\Middleware\EventOperationErrors::class);
        Route::get('events/{event}/preparation/items/{requirement}/options', [Inventory::class, 'physicalPreparationOptions'])->whereNumber('event')->whereNumber('requirement')->middleware([\App\Http\Middleware\EventOperationErrors::class]);
        Route::get('event-preparations/consolidated', [Inventory::class, 'preparationConsolidated'])->middleware([InventoryPermission::class.':events.preparation.view', \App\Http\Middleware\EventOperationErrors::class]);
        Route::post('events/{event}/preparation/{action}', [Inventory::class, 'preparationOperation'])->whereNumber('event')->whereIn('action', ['assign', 'extra', 'finalize'])->middleware([InventoryPermission::class.':events.preparation.view', \App\Http\Middleware\EventOperationErrors::class]);
        Route::get('events/{event}/preparation/products', [Inventory::class, 'actualPreparationProducts'])->whereNumber('event')->middleware(\App\Http\Middleware\EventOperationErrors::class);
        Route::post('events/{event}/preparation/operations/{action}', [Inventory::class, 'preparationOperation'])->whereNumber('event')->whereIn('action', array_merge(['assign', 'extra', 'finalize', 'capture', 'start'], \App\Services\Inventory\EventRealPreparation::ACTIONS))->defaults('operation_contract', 'v1')->middleware([InventoryPermission::class.':events.preparation.view', \App\Http\Middleware\EventOperationErrors::class]);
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
