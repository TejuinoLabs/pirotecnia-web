# Archivos del incremento POS — 2026-12-10

No se modificaron dependencias, vendor, precios históricos ni tipos de cliente. Los assets de `public/build` se generaron localmente y siguen la política existente de Git.

## Backend, web y pruebas

- `app/Console/Commands/AuditPosImprovements.php`
- `app/Http/Controllers/API/CashierController.php`
- `app/Http/Controllers/API/CommercialController.php`
- `app/Http/Controllers/API/PublicRequestController.php`
- `app/Http/Controllers/Website/PublicCatalogController.php`
- `app/Http/Controllers/Website/WebsitePageController.php`
- `app/Http/Middleware/AuthorizationBoundary.php`
- `app/Services/Cashier/CashierService.php`
- `app/Services/Cashier/PosCheckoutService.php`
- `app/Services/Cashier/PosCustomerService.php`
- `app/Services/Cashier/PosDraftPresenter.php`
- `app/Services/Cashier/PosDraftService.php`
- `app/Services/Commercial/DeferredPricingService.php`
- `app/Services/Commercial/OperationService.php`
- `app/Services/Commercial/SeasonService.php`
- `app/Services/Commercial/StatementService.php`
- `app/Services/PublicCatalog/DeliveryFeeService.php`
- `app/Services/PublicCatalog/PublicCatalogService.php`
- `app/Support/SpanishValidation.php`
- `database/migrations/2026_12_24_000001_scope_pos_devices.php`
- `database/migrations/2026_12_24_000002_defer_consignment_valuation.php`
- `database/migrations/2026_12_24_000003_create_public_catalog_requests.php`
- `resources/css/public-site.css`
- `resources/js/cashier-pos.js`
- `resources/js/commercial-panel.js`
- `resources/js/pos-commercial.js`
- `resources/js/pos-draft.js`
- `resources/js/public-catalog.js`
- `resources/views/landing-page.blade.php`
- `resources/views/panel/cashier/index.blade.php`
- `resources/views/panel/cashier/partials/public-requests.blade.php`
- `resources/views/panel/commercial/index.blade.php`
- `resources/views/pdf/pos-checkout.blade.php`
- `resources/views/public-site/catalog.blade.php`
- `routes/cashier.php`
- `routes/commercial.php`
- `routes/web.php`
- `tests/Browser/pos-draft.test.mjs`
- `tests/Browser/pos-improvements-e2e.mjs`
- `tests/Browser/pos-startup.test.mjs`
- `tests/Browser/seed-pos-improvements.php`
- `tests/Browser/serve-pos-improvements.php`
- `tests/Feature/Authorization/CashierResolutionTest.php`
- `tests/Feature/Authorization/PosDraftTest.php`
- `tests/Feature/Authorization/PosMixedCheckoutTest.php`
- `tests/Feature/Authorization/PublicCatalogRequestTest.php`
- `tests/Feature/Website/PublicWebsitePageTest.php`
- `vite.config.js`

## Flutter

- `lib/features/pos/pos_commercial.dart`
- `lib/features/pos/pos_deferred_pricing_dialog.dart`
- `lib/features/pos/pos_draft_sync.dart`
- `lib/features/pos/pos_model.dart`
- `lib/features/pos/pos_requests_screen.dart`
- `lib/features/pos/pos_screen.dart`
- `lib/features/pos/pos_suspended_dialog.dart`
- `test/features/pos/pos_improvements_test.dart`

## Documentación y evidencia

- `docs/PLAN_MAESTRO_PIROTECNIA_SAN_RAFAEL.md`
- `docs/implementacion/M01-mejoras-pos-2026-12/DIAGRAMAS.md`
- `docs/implementacion/M01-mejoras-pos-2026-12/IMPLEMENTACION.md`
- `docs/implementacion/M01-mejoras-pos-2026-12/PRUEBAS.md`

- `ARCHIVOS.md`: este inventario.
- `evidencia/`: diez capturas Chrome, resultados JSON y salidas finales PHP, Flutter, Node y build. Los archivos contienen únicamente datos sintéticos de pruebas.
