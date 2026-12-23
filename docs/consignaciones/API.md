# Contrato de consignaciones híbridas

Rutas compartidas, con autenticación existente:

- API móvil: `/api/cashier/consignment-accounts`.
- Sesión web con CSRF: `/inventory/operations/cashier/consignment-accounts`.

Los cuerpos JSON usan decimales como texto y respuestas monetarias en centavos enteros. API envuelve el resultado en `data`; `PosRequest` de Flutter lo desenvuelve como ya hace en POS. No se aceptan identidades, saldos ni firmas enviados como autoridad por el cliente. Una sesión/contexto revocado falla aunque el botón siga visible. Documentos de distribución son privados, no URLs públicas ni tokens en query strings.

| Método / sufijo | Resultado / condición |
|---|---|
| GET `/` | Cuentas visibles, indicadores separados y paginación de 20. Filtros q (nombre del cliente o puesto), client_id, kind, year, state, balance=due/credit/zero, pending_prices, from/to (último movimiento), page. |
| POST `/` | Crear temporada para cliente/sucursal con request_id UUID, client_id, location_id, kind=person/stand, year y name. account_id opcional selecciona una cuenta híbrida compatible. separate_account=true y account_name explícitos permiten otro puesto/cuenta del mismo cliente sin duplicarlo. |
| GET `/{season}` | account, summary, goods, movements con líneas/comprobantes, permisos; auditoría solo con facultad. |
| POST `/{season}/preview` | action=payment/refund/return y amount o items. Proyecta before_cents/amount_cents/after_cents/provisional; no escribe. La confirmación vuelve a validar. |
| GET `/{season}/scan` | scan_code y scan_format=exact/ean_13/upc_a/upc_e. Resuelve identidad compartida y devuelve exclusivamente las entregas susceptibles de devolución de esa cuenta. Nunca modifica cantidades ni carro. |
| POST `/{season}/documents` | Multipart file PDF/imagen y request_id. Permisos de entrega y captura regulada; reutiliza validación y almacenamiento CaptureMedia. Devuelve document_id para la revisión de una entrega regulada. |
| GET `/{season}/receipts/{operation}` | Comprobante HTML escapado e imprimible; verifica cuenta/temporada/operación y usa private,no-store. |
| GET `/report.csv` | Reporte solo de cuentas con consignments.reports y finance.export en recurso real; sin compensar saldos entre clientes. |
| POST `/{season}/{action}` | Comando atómico, cuerpo siguiente. Siempre requiere acción exacta y ámbito vigente. |

Todos los comandos requieren `request_id` UUID y `date` YYYY-MM-DD de la temporada, sin fechas futuras. Motivo justificado para revisión/reembolso/reapertura/reversión. Respuesta: operation_id, receipt, status y account con la proyección actual. El UUID y contenido deben permanecer congelados durante un reintento. Reutilizar UUID con otro contenido falla; después de respuesta perdida no se cambia de acción ni se cobra por otra ruta.

| action | Campos principales | Efecto |
|---|---|---|
| delivery | draft_uuid+revision (POS) o items explícitos, physical_stock_confirmed cuando corresponda, document_reviewed+reference+document_id si mercancía regulada | Entrega/resurtido con detalle; cargo corriente y traslado a custodia, sin dinero ni venta definitiva. |
| payment | amount, method, reference para no efectivo, cash_received_cents opcional, overpay_confirmed si puesto genera crédito | Movimiento pendiente; referencia única a caja del receptor por dinero neto, pendiente de revisión financiera. |
| return | closed_goods=true; items con line_id original y quantity | Reserva de cantidades; no reingresa inventario hasta aceptación independiente. |
| approve / reject | operation_id, reason | Otra identidad valida pago/devolución o autoriza reembolso. Solo se rechazan devoluciones/reembolsos pendientes; dinero ya recibido no desaparece por rechazo. |
| refund | amount, reason | Reserva crédito libre y solicita autorización independiente. |
| refund_execute | operation_id, method, reference según medio | Ejecuta el reembolso aprobado, revalida al autorizador y registra egreso una vez. |
| price | items con line_id y unit_price, reason | Solo precios pendientes. Nuevo documento de valoración, sin cambiar catálogo ni recibos originales. |
| partial_cut / final_cut | items con line_id, sold y kept (cantidades comerciales) | Fotografía de conciliación. Final solo liquida con cero saldo, sin precios, pendientes ni diferencias. No duplica salidas desde matriz ni cobros. |
| reverse | operation_id, reason | Compensación financiera/física independiente de abono, reembolso, entrega o devolución confirmada; bloquea doble reversión y dependencias no conciliadas. |
| reopen | reason | Otra identidad reabre cuenta liquidada o pendiente, con auditoría; no borra cortes anteriores. |

Items de entrega conservan product_id, presentation_id, price_tier, quantity y unit_price nullable. Al consumir un borrador, estos datos provienen de sus líneas persistidas, no del cuerpo HTTP. Precios nulos requieren facultad propia y bloquean liquidación; cero es un precio explícito. La matriz usa el tipo del cliente real.

`POST /cashier/drafts/{uuid}/consignment-intent` requiere request_id, revision y season_id nullable. Obtiene propietario y dispositivo del borrador, verifica destino y devuelve nueva revisión. Vincula o desvincula intención sin mover dinero/mercancía. Un borrador entregado queda `consigned` y libera su clave activa de dispositivo; no se confirma nuevamente como venta ordinaria. Los clientes anteriores que no usen cuentas híbridas conservan su contrato y reparto por importes.

## Comprobación y reconciliación

`summary.financial_matches` contrasta deltas de movimientos con `commercial_ledger`. Pendientes no entran al saldo confirmado. `pending_prices` proviene de líneas sin precio de entregas no revertidas. `goods` distingue cantidades comerciales y físicas, entregadas, devueltas, vendidas al cierre, reservadas y disponibles. Los reportes de vendido/cerrado en puesto tienen fecha de corte; no equivalen a una lectura física actual ni se deducen de pagos.

Las reservas de devoluciones y abonos/reembolsos pendientes se calculan bajo el bloqueo de cuenta/temporada. Además se reutilizan InventoryTransaction, la unicidad de idempotencia, FK, la reversión única y la referencia de caja única. Los eventos de caja y mercancía se confirman en la misma transacción que su documento. Ante rechazo o fallo no hay cobro alternativo ni salto de validaciones.
