# Venta definitiva con envío pendiente de pago

## Comportamiento autorizado

El usuario confirmó que **Pendiente de pago** debe registrar una venta definitiva con deuda por cobrar. No conserva un carrito abierto ni registra un pago ficticio. En el diálogo de cobro del POS, esta opción está disponible para ventas ordinarias con productos y precios completos; requiere nombre, teléfono y dirección. Se aceptan envíos gratuitos: no se exige una tarifa positiva.

La confirmación reutiliza el flujo transaccional de venta y su UUID idempotente. Descuenta la mercancía una vez, finaliza la cuenta y crea una deuda por el total neto, incluido el envío. Registra cero efectivo, transferencia, otros medios y cambio. Los pedidos con intentos electrónicos activos o pagos verificados deben resolver su pago existente y no pueden cambiarse a esta modalidad. Crédito, consignación y distribución comercial por importes conservan sus reglas existentes.

El comprobante PDF y el enlace público muestran **PENDIENTE DE PAGO**, **VENTA NO PAGADA** y el saldo por cobrar. La vista del POS distingue saldo y cobrado. La solicitud del catálogo puede estar completada operativamente y seguir en el filtro de pago pendiente; el seguimiento del cliente tampoco afirma que fue pagada hasta registrar el cobro.

## Cobro posterior

**Por cobrar** abre las primeras 100 ventas pendientes autorizadas, empezando por las más antiguas. También se puede abrir el cobro desde el comprobante. Se registra el saldo completo en efectivo, transferencia o ambos, con cambio cuando corresponde. Esta versión no incorpora abonos parciales ni cobro posterior mediante terminal o Mercado Pago.

El cobro bloquea la venta y su deuda, verifica el saldo esperado y usa un UUID de operación. Una respuesta perdida se recupera con el mismo UUID y payload; otro intento no puede volver a liquidar la deuda. No crea otra venta ni repite movimientos de inventario. El ingreso se agrega al turno del empleado que recibe el dinero; el registro inicial de la venta aporta cero al efectivo de caja. Los permisos de venta, lectura, propietario y sucursal se verifican nuevamente en el servidor, incluso antes de devolver respuestas idempotentes.

El recibo original permanece intacto; los importes del pago posterior se guardan cifrados en la deuda y se incorporan a la proyección vigente del comprobante. Los campos de contacto siguen el flujo existente. Para conservar la correspondencia entre mercancía, total y deuda, las correcciones administrativas de importes de estas ventas se rechazan; se debe utilizar la cancelación independiente autorizada y una venta nueva. Una venta cancelada deja de ser cobrable. Si ya se había cobrado, su cancelación usa los medios realmente recibidos para el asiento de devolución existente.

## Persistencia y contratos

Migración aditiva `2027_01_20_000001_create_pos_sale_receivables.php`: una deuda por venta, importe entero en centavos, empleado y fecha del cobro, comprobante de liquidación cifrado. No contiene otra copia del cliente. Los recibos anteriores conservan su comportamiento.

- `method=pending` se admite en confirmación de borrador y creación de venta ordinaria. El servidor rechaza dinero recibido o datos de entrega incompletos.
- `GET .../cashier/receivables`: listado acotado y autorizado.
- `POST .../cashier/sales/{sale}/settle`: `request_id`, `method=cash|transfer|mixed`, `expected_total_cents`, `cash_received_cents`, `transfer_received_cents` y referencia opcional.
- La proyección del comprobante añade `total_cents`, `balance_due_cents`, `payment_status`, `payment_recorded` y `deferred_delivery_payment`. `amount_cents` representa dinero cobrado, no la deuda.
- El contexto informa `delivery_receivables_enabled`; sin la tabla nueva no se ofrece esta opción y la API rechaza su uso de forma explícita.

## Verificación local

- 138 pruebas PHP y 1860 aserciones aprobadas de cuentas POS, checkout comercial, PDF, catálogo y nueva deuda. Se excluyó la prueba de publicación previamente fallida `test_publication_is_required_and_regulated_products_are_information_only`, ajena a este cambio.
- Después de ampliar el caso de seguimiento del catálogo y el alcance de lectura: ocho pruebas dirigidas y 101 aserciones aprobadas.
- 28 pruebas Node aprobadas, incluyendo confirmación sin efectivo, datos de entrega obligatorios, crédito y pagos existentes, y recuperación del mismo cobro tras perder la respuesta.
- Chrome con Laravel HTTP y SQLite sintético: selección de la opción, ocultamiento de efectivo, confirmación efectiva, saldo pendiente y cobro posterior. No repite ventas, movimientos ni cambios de saldo físico al cobrar. Pantallas de 1280 y 390 píxeles. Evidencia temporal: `/private/tmp/psr-pos-receivable-evidence/`.
- Pint, sintaxis PHP, compilación Vite y revisión de espacios. Vite conserva la advertencia existente del tamaño del bundle principal.

Se aplicó únicamente la migración nueva a MySQL de Herd tras comprobar conexión loopback y URL local. La tabla se creó vacía y no cambiaron los conteos de ventas, recibos, borradores, movimientos, saldos, solicitudes o pagos existentes. No se registraron ventas ni cobros reales para probarla. No se ejecutaron otras migraciones ni despliegues de producción.

Se aplican AGENTS.md y los estándares TejuinoLabs de Laravel, autorización por recurso, contabilidad en centavos, transacciones, idempotencia y pruebas aisladas. La concurrencia se protege con bloqueos y unicidad; las pruebas de contención real y de liquidación se hicieron en SQLite, no bajo carga simultánea de MySQL. Los reportes externos que consulten directamente `cashier_receipts` deben incluir los cobros de `pos_sale_receivables`; el recibo original de una venta pendiente conserva importe cobrado cero.
