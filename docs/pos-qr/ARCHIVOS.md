# Archivos de la implementación QR

Inventario comparado con el estado al comenzar esta tarea; conserva cambios previos del usuario. No incluye las modificaciones ajenas que ya existían.

## Nuevos

- `app/Http/Controllers/API/PosPaymentController.php`
- `app/Http/Controllers/Website/PosPaymentResultController.php`
- `app/Jobs/FinalizePosPayment.php`
- `app/Jobs/ReconcilePosPayment.php`
- `app/Services/Payments/MercadoPagoClient.php`
- `app/Services/Payments/MercadoPagoOrderState.php`
- `app/Services/Payments/PosPaymentFinalizer.php`
- `app/Services/Payments/PosPaymentReconciler.php`
- `app/Services/Payments/PosPaymentReport.php`
- `app/Services/Payments/PosPaymentService.php`
- `app/Services/Payments/PosPaymentSnapshot.php`
- `app/Services/Payments/PosPaymentSynchronizer.php`
- `database/migrations/2027_01_01_000003_create_pos_payment_intents.php`
- `resources/js/pos-payment-result.js`
- `resources/js/pos-qr-payments.js`
- `resources/views/panel/cashier/partials/qr-payments.blade.php`
- `resources/views/public/pos-payment-result.blade.php`
- `tests/Browser/pos-qr-connected.test.mjs`
- `tests/Browser/pos-qr-payments.test.mjs`
- `tests/Browser/qr-provider-fixture.php`
- `tests/Feature/Authorization/PosQrPaymentTest.php`

## Modificados

- `.env.example`
- `app/Http/Controllers/Website/PublicPaymentController.php`
- `app/Http/Middleware/AuthorizationBoundary.php`
- `app/Jobs/SynchronizeMercadoPagoOrder.php`
- `app/Services/Cashier/CashierService.php`
- `app/Services/Cashier/PosAccountService.php`
- `app/Services/Cashier/PosAccountTransferService.php`
- `app/Services/Cashier/PosDraftPresenter.php`
- `app/Services/Cashier/PosDraftService.php`
- `app/Services/Cashier/PosShiftService.php`
- `app/Services/Cashier/PublicReceiptService.php`
- `app/Services/PublicCatalog/MercadoPagoCheckout.php`
- `config/mercadopago.php`
- `resources/css/cashier-pos.css`
- `resources/css/public-site.css`
- `resources/js/cashier-pos.js`
- `resources/js/pos-accounts.js`
- `resources/js/public-site.js`
- `resources/views/panel/cashier/index.blade.php`
- `resources/views/panel/cashier/operations.blade.php`
- `resources/views/panel/cashier/partials/accounts.blade.php`
- `resources/views/pdf/cashier-receipt.blade.php`
- `resources/views/public/receipt.blade.php`
- `routes/cashier.php`
- `routes/console.php`
- `routes/web.php`
- `tests/Browser/serve-user-access.php`

## Documentación y evidencia

- `docs/pos-qr/REQUERIMIENTOS.md`: solicitud íntegra.
- `docs/pos-qr/README.md`: diagnóstico, arquitectura, estados, migración y límites.
- `docs/pos-qr/OPERACION.md`: configuración, colas, proveedor, activación y rollback.
- `docs/pos-qr/VALIDACION.md`: pruebas, resultados y reproducción.
- `docs/pos-qr/AVANCE.md`: etapas y pendientes reales.
- `docs/pos-qr/evidencia/`: capturas y resultado sintético del navegador.

No se modificaron paquetes de Composer/npm, el `.env` existente, autenticación de Flutter ni infraestructura remota. No hay commits ni push de esta implementación.
