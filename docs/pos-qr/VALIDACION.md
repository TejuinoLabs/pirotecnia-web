# Validación local

Fecha: 21-12-2026. HTTP de Mercado Pago interceptado con `Http::fake` y prevención de solicitudes imprevistas. Los importes y artículos usados son sintéticos. No hubo cargos reales ni validación de credenciales/contrato del comercio contra Mercado Pago.

## Resultados

- 21 pruebas nuevas PHP del cobro QR: creación/verificación, cuatro cuentas fuera de orden, doble toque, inbox de webhooks duplicados, cancelación/pago concurrentes, respuesta perdida con cuerpo y clave originales, dinero retenido, snapshot, referencias/moneda/receptor/importe, QR oficial, página pública, pagos mixtos y corrección de importes, turnos y separación del cajón, autorización y scheduler.
- Suite conjunta QR, catálogo público, ámbito POS, borradores, cuentas, cobros mixtos y PDF: **155 pruebas, 1,899 assertions**, sin fallos en la corrida registrada.
- JavaScript: **45 pruebas** sin fallos, incluidas nuevas pruebas de cambio de cuenta durante una respuesta QR, notificación en otra cuenta y bloqueo de operaciones desconocidas/enlaces vencidos.
- Navegador conectado mediante sesión real, CSRF y SQLite aislado: QR, otra cuenta activa durante acreditación, recuperación tras recarga, retorno público y viewports 1440, 1024 y 390 px; sin excepciones JavaScript. El QR capturado también se decodifica con ZXing local y se compara con la URL oficial persistida.
- Build Vite correcto. Permanece la advertencia de chunk principal superior a 500 kB; no se añadieron paquetes.
- Pint sobre servicios/controladores/jobs nuevos, migración y prueba QR; comprobación `git diff --check`.
- Migración exclusiva nueva aplicada en MySQL local, conservando cantidades de tablas existentes; las intenciones sintéticas solo se crearon en SQLite aislado. No se modificó infraestructura remota.

Los dos scripts conectados antiguos que requieren argumento `manifest` no son pruebas unitarias para invocar con `node --test` sin argumentos. La ejecución final de 45 casos incluye los módulos unitarios pertinentes; la aceptación visual se ejecuta separadamente.

## Matriz de aceptación

| Escenario del documento | Evidencia |
|---|---|
| Cobro correcto y comprobante | `PosQrPaymentTest`, navegador y nota pública posterior a acreditación. |
| Cuatro cuentas, pagos fuera de orden | 4 ventas/recibos/eventos de aplicación y 4 movimientos de inventario, sin duplicados. |
| Webhook repetido y doble toque | Inbox único, intención/orden únicas; repetición de consulta 10 veces. |
| Cambio de cuenta | Respuesta y aviso permanecen asociados a la original; no cambian cuenta activa ni QR seleccionado. |
| Cierre de Safari | Se verifica recuperación tras recarga en Chrome. Cerrar/reabrir Safari físico sigue pendiente. |
| Error al crear orden | Timeout simulado y recuperación con cuerpo/clave exactos incluso con creación deshabilitada. |
| Error después del pago | Snapshot alterado, vendedor inactivo y turno cerrado conservan pago sin registrar venta incorrecta. |
| Cancelación simultánea | Acreditación verificada prevalece; temporizador local no libera cuenta. |
| Importe/receptor/moneda incorrectos | No acreditan ni crean venta. |
| Mixto | QR parcial + efectivo/transferencia exactos; cambio solo físico, una nota. |
| Regresión | Catálogo, POS, borradores, autorizaciones, cuentas, mixtos, turno y PDF dentro de suite conjunta. |
| iPad y teléfono | Capturas responsivas y comprobación de ausencia de desborde horizontal en modal; no sustituye hardware/Safari. |

## Reproducción

Usar una base de pruebas desechable, almacenamiento privado y llaves Passport exclusivamente de prueba. Nunca apuntar `RefreshDatabase` a la base del negocio.

```sh
APP_ENV=testing APP_DEBUG=false DB_CONNECTION=sqlite DB_DATABASE=:memory: CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync MAIL_MAILER=array php -d memory_limit=768M vendor/bin/phpunit tests/Feature/Authorization/PosQrPaymentTest.php tests/Feature/Authorization/PublicCatalogRequestTest.php tests/Feature/Authorization/PosScopedAccessTest.php tests/Feature/Authorization/PosDraftTest.php tests/Feature/Authorization/PosAccountsTest.php tests/Feature/Authorization/PosMixedCheckoutTest.php tests/Feature/Authorization/CashierReceiptPdfTest.php
node --test tests/Browser/pos-qr-payments.test.mjs tests/Browser/pos-accounts.test.mjs tests/Browser/pos-draft.test.mjs tests/Browser/pos-http.test.mjs tests/Browser/pos-operations.test.mjs tests/Browser/pos-date-shipping.test.mjs
npm run build -- --outDir /private/tmp/psr-qr-build
```

La corrida documentada usó PHP 8.5 de Herd, caché/almacenamiento de pruebas bajo `/private/tmp/psr-images-testing/` y caché PHPUnit bajo `/private/tmp/psr-qr-tests`; no modificó llaves de la aplicación local.

La aceptación conectada reutiliza el constructor de fixture de accesos/cuentas y `seed-pos-orders.php`. Copiar su fixture a un directorio privado con prefijo `psr-access-phase2-`, actualizar sus rutas `database`, `storage`, `build` y enlace `public/qa-access-build`, aplicar la migración QR **solo a ese SQLite**, establecer `qr_enabled=true` en su manifest y servir `tests/Browser/serve-user-access.php` en localhost:8804 con `PSR_ACCESS_FIXTURE_MANIFEST`. El router solo permite localhost y carga `qr-provider-fixture.php`; este impide tráfico real al proveedor. Nunca colocar el manifest, llaves o credenciales sintéticas en `public/` ni versionarlos.

```sh
node tests/Browser/pos-qr-connected.test.mjs /private/tmp/psr-access-phase2-qr-acceptance/manifest.json
```

Capturas: [método](evidencia/01-metodo-qr.png), [QR escritorio](evidencia/02-qr-escritorio.png), [iPad](evidencia/03-qr-ipad.png), [móvil](evidencia/04-qr-movil.png), [aviso en otra cuenta](evidencia/05-aviso-otra-cuenta.png), [recuperación](evidencia/06-recuperacion.png). [Resultado del navegador](evidencia/navegador.json).

## Pendientes externos y opcionales

La activación requiere pruebas con credenciales de prueba reales y HTTPS, firmas/cancelaciones/expiración del proveedor y autorización comercial; no están sustituidas por los mocks. Pendientes opcionales: pantalla secundaria vinculada, app NFC, API QR presencial, terminales y UI Flutter. Las liquidaciones/comisiones y la resolución administrativa de turnos cerrados requieren su fuente/proceso contable; no se inventaron ni se automatizaron fuera del alcance autorizado.

## Corrección de carga de imagen — 25 de diciembre de 2026

La captura reportada muestra una intención pendiente con error al obtener la imagen; no demuestra que Mercado Pago haya rechazado el cobro. Sin respuesta HTTP ni logs del servidor afectado, la causa exacta de producción queda por confirmar.

La ruta generada pasa de `/cashier/qr-payments/{uuid}/qr.svg` a `/cashier/qr-payments/{uuid}/qr`, para evitar la interceptación de extensiones estáticas por servidores/proxies. La anterior se conserva como alias autenticado. El formato de la respuesta sigue siendo SVG privado, sin caché, generado desde el checkout oficial persistido. El navegador solicita la ruta conocida de la intención en su propio origen, conservando sesión, contexto y `X-POS-Device`; no depende del host/esquema de una URL absoluta construida detrás de un proxy.

El modal informa carga y errores de imagen por separado de otras acciones. **Reintentar cargar QR** repite solo el GET de imagen; no crea otra intención ni reenvía una orden a Mercado Pago. Una respuesta HTML, un QR expirado o la falta de acceso no se muestran como imagen. Las respuestas tardías de otra cuenta no sustituyen el QR seleccionado. Los controles de autorización y expiración permanecen en servidor.

Regresiones: `pos-qr-payments.test.mjs` cubre origen/proxy, reintento del mismo pago tras 404, HTML inesperado, expiración y cambio de cuenta durante la petición. `PosQrPaymentTest` cubre la ruta nueva, el alias, acceso por cuenta y lecturas repetidas sin otra intención/orden/venta. Pruebas PHP en SQLite en memoria y proveedor simulado, sin cobros ni datos de producción.

Desplegar rutas, servicio, Blade y assets juntos; actualizar la caché de rutas mediante el procedimiento habitual del entorno y recargar el POS. Queda pendiente verificar la respuesta HTTP y el escaneo en el entorno afectado después del despliegue autorizado.
