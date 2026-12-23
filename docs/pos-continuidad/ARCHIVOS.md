# Archivos de la corrección P0

Comparados con la instantánea local anterior al P0. Los cambios previos se mantienen sin restaurarlos contra HEAD. El documento REQUERIMIENTOS.md se copió íntegro al iniciar la auditoría.

## Existentes modificados

- `app/Http/Middleware/AuthorizationBoundary.php`
- `app/Providers/AppServiceProvider.php`
- `app/Services/Cashier/PosAccountService.php`
- `bootstrap/app.php`
- `config/logging.php`
- `config/pos.php`
- `database/migrations/2026_12_31_000001_extend_pos_drafts_for_open_accounts.php`
- `resources/css/cashier-pos.css`
- `resources/js/access-context.js`
- `resources/js/cashier-pos.js`
- `resources/js/pos-account-vault.js`
- `resources/js/pos-accounts.js`
- `resources/js/pos-catalog-capture.js`
- `resources/js/pos-consignments.js`
- `resources/js/pos-draft.js`
- `resources/views/panel/cashier/index.blade.php`
- `routes/cashier.php`
- `routes/pos_accounts.php`
- `tests/Browser/pos-accounts.test.mjs`
- `tests/Browser/pos-catalog-capture.test.mjs`

## Nuevos

- `app/Http/Controllers/API/PosContinuityController.php`
- `app/Http/Middleware/PosIncidentContext.php`
- `app/Services/Cashier/PosContinuityService.php`
- `database/migrations/2026_12_20_235900_enable_pos_emergency_recovery.php`
- `docs/pos-continuidad/ARCHIVOS.md`
- `docs/pos-continuidad/IMPLEMENTACION.md`
- `docs/pos-continuidad/VALIDACION.md`
- `docs/pos-continuidad/evidencia/estres.json`
- `docs/pos-continuidad/evidencia/legacy.json`
- `docs/pos-continuidad/evidencia/p0-320.png`
- `docs/pos-continuidad/evidencia/p0-390.png`
- `docs/pos-continuidad/evidencia/p0-768.png`
- `docs/pos-continuidad/evidencia/pestanas.json`
- `docs/pos-continuidad/evidencia/reproduccion.json`
- `resources/js/pos-continuity.js`
- `resources/js/pos-http.js`
- `resources/js/pos-price-review.js`
- `resources/js/pos-sync-queue.js`
- `resources/views/panel/cashier/partials/continuity.blade.php`
- `tests/Browser/pos-continuity-connected.test.mjs`
- `tests/Browser/pos-continuity-legacy.test.mjs`
- `tests/Browser/pos-continuity-stress.test.mjs`
- `tests/Browser/pos-continuity-tabs.test.mjs`
- `tests/Browser/pos-http.test.mjs`
- `tests/Browser/pos-price-continuity.test.mjs`
- `tests/Browser/pos-recovery.test.mjs`
- `tests/Browser/pos-sync-queue.test.mjs`
- `tests/Browser/seed-pos-continuity.php`
- `tests/Feature/Authorization/PosContinuityTest.php`
- `tests/Integration/PosContinuityMysqlTest.php`
- `tests/Support/EnforcedPosCsrf.php`

Archivos previos eliminados por este trabajo: 0. No se crearon commits ni se modificó Flutter.
