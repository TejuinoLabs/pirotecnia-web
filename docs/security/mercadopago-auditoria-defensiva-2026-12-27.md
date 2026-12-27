# Mercado Pago: auditoría defensiva acotada

Fecha: 27 de diciembre de 2026.

## Alcance y resultado

Revisión estática de credenciales, confidencialidad, autorización de lectura y recepción autenticada de notificaciones en la integración existente. Se revisó el árbol de trabajo actual, incluyendo los cambios previos pendientes de carga de QR. No es una auditoría completa del repositorio ni una certificación de producción.

No se implementaron OAuth, administración de terminales, nuevos medios de cobro ni cambios a operaciones financieras. No se modificaron servicios, rutas, configuración, permisos, migraciones ni archivos anteriores. No se accedió a credenciales reales, panel del proveedor, terminales o datos de producción.

## Evidencia observada

| Área | Evidencia local | Alcance de la conclusión |
| --- | --- | --- |
| Origen de secretos | `config/mercadopago.php:8` y `:9` leen variables de entorno. | El código usa configuración del backend; no prueba dónde se custodian los valores del despliegue. |
| Transporte autenticado | `app/Services/Payments/MercadoPagoClient.php:52` construye las peticiones autenticadas en servidor. | El cliente inspeccionado no entrega el token al navegador. |
| Confidencialidad de datos persistidos | `PosPaymentService` y `MercadoPagoCheckout` usan `Crypt` para snapshots o cuerpos persistidos. | No se revisaron copias de seguridad, gestión de `APP_KEY` ni acceso de operadores a la base. |
| Proyección del navegador | `PosPaymentService::present` construye campos de respuesta explícitos, sin los secretos de configuración. | No equivale a un escaneo completo de todos los endpoints o artefactos. |
| Acceso por cuenta | `PosPaymentService::intent` comprueba la cuenta mediante sus servicios de autorización; `PosAccountAccess` aplica los permisos existentes. | Las pruebas seleccionadas verifican denegación para usuarios ajenos; no certifican aislamiento entre organizaciones. |
| Notificaciones | `MercadoPagoCheckout::verifyWebhook`, desde la línea 177, comprueba autenticidad y antigüedad antes de procesar. | Se documenta el uso del control existente; no se investigó la resistencia matemática del algoritmo. |
| Duplicados recibidos | `PublicPaymentController::webhook`, desde la línea 23, consulta una bandeja persistente de eventos cuando existe su tabla. | No se alteraron estos controles ni se realizó una prueba de carga. |
| Exclusión de archivos sensibles | `.gitignore` excluye `.env`, variantes enumeradas y llaves bajo `storage`; el inventario seleccionado de archivos versionados solo devuelve `.env.example`. | No demuestra ausencia de secretos en todo el historial, logs o servicios externos. |

## Limitaciones y pendientes de seguridad

- La configuración inspeccionada representa un único conjunto global de credenciales. No se verificó un modelo de aislamiento de secretos por organización, ni rotación o revocación en producción.
- No se encontraron en el ámbito inspeccionado módulos de OAuth, refresh tokens o ciclo de vida de credenciales por cuenta. Su ausencia es una limitación funcional respecto al documento, no una vulnerabilidad demostrada del sistema existente.
- La revisión de logging fue estática y limitada a los componentes inspeccionados. No se abrieron valores de `.env` ni se escanearon logs operativos que pudieran contener información confidencial.
- No se validaron configuración TLS, cabeceras del proxy, custodia de secretos del entorno, backups, acceso al servidor, tareas de rotación o permisos efectivos en producción.
- No se contrastó el contrato vigente del proveedor: no se implementaron funciones nuevas contra sus APIs.
- No hay evidencia suficiente para afirmar ausencia total de exposición de secretos o de fallos de autorización. No se identificó una vulnerabilidad nueva confirmada dentro del alcance acotado.

## Verificación reproducible

Se ejecutan únicamente pruebas existentes de controles defensivos, con proveedor simulado y SQLite en memoria:

```sh
APP_ENV=testing DB_CONNECTION=sqlite DB_DATABASE=:memory: php -d memory_limit=512M vendor/bin/phpunit tests/Feature/Authorization/PosQrPaymentTest.php --filter 'test_return_url_does_not_accredit_and_exposes_only_customer_projection|test_private_qr_keeps_account_authorization_on_both_image_routes|test_public_or_inactive_users_cannot_access_account_payments_or_report'
```

Resultado: **3 pruebas y 23 aserciones correctas**, con PHP 8.5.10 y PHPUnit 13.0.5. `git diff --check` no reportó errores de espacios. No se ejecutaron cobros reales ni pruebas contra la base de datos operativa.

## Referencias de ingeniería

Aplicadas las normas TejuinoLabs `CORE-SEC-001`, `CORE-SEC-002` y `CORE-PRIV-001`: autorización en servidor, no exposición de secretos y minimización de información; `LAR-TEST-001`: pruebas con base aislada. Revisión realizada directamente, sin agentes delegados.

## Reversión

El único archivo creado para esta auditoría es este informe. No hay migraciones, cambios de esquema, configuración ni comportamiento que revertir. Los cambios anteriores del usuario se conservaron.
