# Corrección de ventas y cobros múltiples en POS

Fecha: 2026-12-31. Implementación local; sin despliegue ni correcciones sobre ventas reales.

## Uso

- En POS → Cobrar → **Combinar pagos**, capturar efectivo, transferencia y tarjeta externa ya aprobada. Usar cero en los medios que no apliquen. El comprobante externo requiere referencia y confirmación del operador; nunca números de tarjeta. Esta opción registra el pago recibido, sin enviar un nuevo cargo.
- Para la terminal integrada, seleccionar **Tarjeta**. La distribución de efectivo/transferencia se muestra inicialmente; Point recibe únicamente el resto. Su confirmación sigue dependiendo de la verificación del proveedor. También hay acceso directo desde Combinar pagos.
- Desde el comprobante del POS → **Editar venta y cobro**, o desde Ventas → Editar, un administrador autorizado puede agregar productos omitidos, corregir cantidades/precios y marcar **Corregir los medios e importes del pago**. Capturar la distribución real y el motivo, guardar e imprimir/compartir la nota actualizada.
- El cambio corresponde al exceso de efectivo. Tarjeta, transferencia y pago electrónico verificado no pueden exceder el total.

## Integridad y límites

Se reutiliza la corrección administrativa existente: revisión esperada, transacción de inventario, idempotencia y autorización (`sales.manage`, `sales.view`, `sales.correct`; en acceso por sucursal también `finance.amounts.edit`). Cada revisión conserva cifrada la venta y la nota anteriores; las partidas históricas y movimientos permanecen identificados. Un cambio solo de cobro no mueve mercancía. El editor incluye el envío al calcular el total.

La distribución actual se guarda en la nota y en `cashier_receipts`. El cobro anterior permanece en el historial cifrado. Si existe documento de caja, se agrega un documento `sale_correction` por la diferencia de cada medio, sin reemplazar el documento original. Solo se corrige el cobro con su turno abierto; un turno cerrado requiere su reapertura autorizada mediante el flujo existente. Las devoluciones descuentan por separado efectivo, transferencia y tarjeta externa.

Los pagos integrados conservan UUID, cuenta, terminal, referencia e importe original del proveedor. Antes de corregir se verifica el intento aprobado, verificado y aplicado a la misma venta. No se crean cargos ni reembolsos. No puede reducirse el total por debajo del importe electrónico acreditado. Los pedidos con pago público y las cuentas por cobrar conservan su conciliación específica; el editor no puede sustituir sus pagos ni alterar el saldo de una cuenta por cobrar. Las ventas canceladas y solicitudes pendientes de cancelación siguen bloqueadas.

Las solicitudes de corrección no admiten `other_cents` ni campos de proveedor proporcionados por el cliente. No se registran referencias de tarjeta o credenciales en logs. No hay dependencias ni migraciones nuevas.

## Contratos compatibles

Los campos y medios anteriores siguen aceptándose. Los nuevos son aditivos:

- Crear venta/confirmar carrito: `method: multiple` (o `card` para solo tarjeta externa), `card_received_cents`, `card_reference`, `card_payment_confirmed`, además de los importes de efectivo/transferencia existentes. Disponibles para venta ordinaria de contado. La nota normaliza el método a `cash`, `transfer`, `card` o `mixed` según los importes aplicados.
- `PUT /inventory/operations/sales/{id}/correction` y `/api/sales/{id}/correction`: bloque opcional `payment` con `cash_received_cents`, `transfer_received_cents`, `card_received_cents`, referencias y confirmación de tarjeta. Con este bloque el motivo es obligatorio. `expected_revision` e `Idempotency-Key` conservan su función. Conflicto de revisión: `SALE_REVISION_CONFLICT`; reintentar una clave con otro cuerpo se rechaza.
- `receipt.card_cents` es tarjeta externa; `receipt.other_cents` mantiene el pago electrónico verificado. `payment_breakdown.cash_cents` es el efectivo neto aplicado. `cash_received_cents` incluye el efectivo recibido antes del cambio.

La API conserva los clientes móviles existentes; las nuevas opciones visuales se implementaron en el POS web.

## Estándares aplicados

TejuinoLabs: LAR-DB-001 (transacciones y control de concurrencia), LAR-SEC-001 (autorización y dinero en centavos), LAR-TEST-001 (pruebas aisladas), CORE-AI-002/003 (alcance, preservación de cambios y ausencia de despliegue) y CORE-DOC-001 (contratos y límites documentados). Se extienden servicios existentes sin cambiar arquitectura ni dependencias.

## Verificación

Resultado final: 156 pruebas PHP / 1832 aserciones aprobadas; 25 pruebas JavaScript aprobadas; MySQL concurrente 1 prueba / 10 aserciones aprobada; Chrome aprobado; Pint 11 archivos y `git diff --check` correctos. Vite compiló; conserva el aviso de tamaño del bundle principal. La validación adicional de un bloque de pago vacío también pasó.

Pruebas HTTP cubren corrección de productos/cobros, cambio, historial/PDF, falta de evidencia, sobrepago no efectivo, autorización existente, revisión obsoleta, reintentos, rollback de inventario, turno cerrado y protección de cuentas por cobrar. Una prueba Point con proveedor simulado comprueba un solo cargo por la parte de tarjeta y registro separado de efectivo/transferencia/cambio. Otra confirma que corregir una venta electrónica no vuelve a contactar al proveedor.

`SalePaymentCorrectionMysqlTest` usa exclusivamente un esquema MySQL local aleatorio y desechable: dos correcciones simultáneas dejan una sola revisión y una única distribución. No abre la base de negocio.

La prueba Chrome `sale-payment-correction-e2e.mjs`, con SQLite aislado y datos sintéticos, verifica edición, guardado, recarga, el selector del POS y anchos 390/820/1440 sin desbordamiento horizontal. [Evidencia](evidencia/web.json). Las capturas pueden mostrar iconos de la cabecera como texto porque se bloquean fuentes externas durante la prueba.

Fuera de las pruebas aprobadas se observaron fallos en pruebas antiguas sin modificar: `PaymentIntegrationTest` usa la columna retirada `products.is_decoration` (37 errores de preparación); `CashierResolutionTest::test_creating_an_active_presentation_is_enough_to_sell_it_without_classification_permission` obtiene 403 en la ruta de autoría. No se presentan como verificaciones aprobadas. No se probó una terminal física ni se efectuaron cobros reales.
