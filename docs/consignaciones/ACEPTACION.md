# Aceptación local y límites

Datos exclusivamente sintéticos. Las pruebas se ejecutan con SQLite en memoria o archivos privados desechables; caja e inventario usan sus servicios reales. La aceptación conectada usa login normal y CSRF, sin saltarse la autenticación. No se han aplicado migraciones ni semillas a la base habitual.

## Caso obligatorio

`HybridConsignmentTest::test_required_stand_example_refund_and_final_settlement_without_double_stock_or_cash` registra:

| Movimiento | Importe |
|---|---:|
| Entrega inicial | $5,000 |
| Abono validado | $3,000 |
| Resurtido | $4,000 |
| Abono validado | $5,000 |
| Resurtido | $6,000 |
| Abono validado | $10,000 |
| Devolución física aceptada | $3,000 |

Resultado comprobado: **$15,000 entregados, $3,000 devueltos, $18,000 abonados y $6,000 a favor del puesto**. Reembolso autorizado de $6,000: saldo cero. La cuenta permanece abierta hasta conciliar explícitamente; luego se liquida. Se comprueban cuatro referencias monetarias de caja (tres abonos y un reembolso), ninguna venta ordinaria duplicada y existencias finales correctas en matriz. El lector de temporada anterior también devuelve saldo cero y reembolso correcto para esta cuenta nueva.

## Correspondencia con las 30 pruebas obligatorias

No son treinta pruebas independientes; varios criterios se verifican en un mismo recorrido y en regresiones existentes.

| Criterios del documento | Cobertura ejecutada |
|---|---|
| 1–2: puesto/persona | Creación real HTTP en HybridConsignmentTest; conserva cliente existente y tarifa. |
| 3–4: múltiples entregas/resurtidos | Caso obligatorio; cuenta corriente acumulativa; varias cuentas del mismo cliente sin mezclar mercancía/dinero. |
| 5–7: parciales, sobrepago puesto/persona | Caso obligatorio y reserva de pagos pendientes; persona rechaza excedente; revisión independiente. |
| 8–11: devolución cerrada, exceso y precios históricos distintos | Origen exacto, reservas pendientes, aceptación física y precio original; se devuelven partidas de $200 aunque otra entrega sea de $100. |
| 12: reembolso de crédito | Solicitud, autorización por otro usuario, ejecución y saldo final cero; egreso único en caja. |
| 13–17: corte parcial, deuda, cero, abierta/cerrada | Fotografía parcial, resurtido posterior, definitivo pendiente con deuda/mercancía, cierre en cero, cuenta abierta en cero, bloqueo posterior y reapertura independiente. |
| 18–19: precio pendiente/asignado | Precio null distinto de cero; valoración explícita auditable, sin catálogo ni edición de recibo original; bloqueo del cierre. |
| 20: duplicados | Misma UUID/contenido devuelve el documento previo; otro contenido falla; repetición de entrega y abono conectados sin nuevos movimientos. UI limpia el importe/cantidades tras aceptar y conserva UUID ante red o revocación. |
| 21: concurrencia | Procesos SQLite compiten por devoluciones, abonos de persona, entrega repetida y corte final frente a nuevo resurtido. No se confunde esta evidencia con concurrencia InnoDB. |
| 22–23: inventario/caja | Motor real de traslados, devolución y venta desde custodia; neto de efectivo, cambio, tarjeta separada y enlace único de documento. |
| 24: historia | Regresión comercial/POS mixto/tarifas existentes; cuentas antiguas permanecen legacy; ningún backfill ambiguo. |
| 25–26: usuario/API | Sucursal real, cuenta ajena, vínculo de cliente, denegación explícita, exportación y acceso directo; root multirrol no suplanta otra firma. |
| 27: carrito persistente | Borrador guardado con propietario/dispositivo/revisión y destino; cobro ordinario rechazado sobre intención de consignación; errores/reintentos conservan el carro. |
| 28: compra ordinaria después de entrega | Chrome verifica cliente conservado y modo contado después de vaciar únicamente la mercancía entregada; flujos previos de venta conservados. |
| 29: reversión | Documento compensatorio de pago/devolución/entrega; incluye valoración posterior y conserva el recibo original. Dependencias pendientes exigen conciliación previa. |
| 30: sin duplicar ingresos/ventas | Caja y libro contrastados, retiros finales desde terceros sin segunda salida de matriz ni segundo cargo; regresión de ventas mixtas vigente. |

## Evidencia inicial ejecutada

La continuación posterior y sus resultados actualizados se indican debajo; esta sección conserva la verificación inicial.

- PHPUnit: regresión de **171 pruebas aprobadas** que abarca Comercial, POS scoped/mixto, roles/semillas, portal/tarifas e inventario. Verificación específica posterior: **23 pruebas / 222 aserciones aprobadas**, incluidas cuatro carreras de procesos.
- JavaScript: **50 pruebas aprobadas**, con captura, borradores, cámara, arranque, conservación de UUID y manejo de rechazo.
- Flutter: **128 pruebas aprobadas** de POS/autorización/menús. Cinco pruebas de pantalla específica, incluidas lectura sin botones de escritura, fallos/reintento, limpieza del importe y tamaños 390/1024 con texto 2x.
- Flutter conectado: PosModel real con sesión/CSRF de fixture, entrega desde borrador, repetición de UUID, abono validado por otra identidad y caja única. Usa el alias web de la API compartida, no certifica transporte Passport ni dispositivos físicos.
- Chrome conectado: cliente y tarifa sintéticos, carrito real, intención guardada, entrega, cliente conservado, listado administrativo y capturas 1440/768/390; sin desbordamiento horizontal ni excepciones JS en el recorrido.
- Vite compila; conserva el aviso de chunk grande anterior. Análisis Dart y APK debug locales. Sintaxis PHP y formato verificados sobre archivos pertinentes.
- DDL nuevo aprobado en esquema MySQL local aleatorio, con referencias mínimas y FK/índices. Se eliminó al terminar. No acredita la cadena completa ni transacciones de negocio MySQL; persiste el antecedente histórico 1055 de fase 5.

Las cuatro fallas históricas de clasificación no pirotécnica de PosCameraScannerTest/ProductIdentificationTest documentadas en accesos no se corrigieron ni se presentan como aprobadas en esta selección. No se debilitó la regla del escáner de incorporación al carrito: el nuevo escaneo de devolución solamente identifica una entrega propia y requiere aceptación posterior.

## Verificación manual disponible

En una copia local migrada y con ámbitos revisados: abrir turno propio, elegir cliente/tarifa, crear puesto/persona, entregar con el carrito, repetir por corte de red, registrar abono y validar con otra sesión, devolver una presentación cerrada eligiendo entrega/precio, resolver crédito mediante reembolso y realizar corte final con todas las líneas conciliadas. Revisar `/commercial/consignments` y los comprobantes con ambos perfiles. Para probar procesos usar exclusivamente las fixtures de tests, nunca una venta real.

Pendientes de certificación externa al ensayo local: cámara física iOS/Android/iPad, lector Bluetooth/USB, lector de pantalla, impresora real, rendimiento profile en dispositivo y ensayo de migración sobre una copia representativa de datos del destino. La cadena completa vacía y las carreras InnoDB sí están verificadas en la continuación local. No hay despliegue ni promesa de certificación física. Las correcciones de precios ya definitivos con mercancía dependiente requieren compensar/conciliar sus documentos; no existe edición silenciosa de importes.


## Cierre posterior de pendientes automáticos

La implementación y verificación local se completaron según el [informe de cierre](cierre-local-2026-12-20.md): **129 pruebas SQLite / 1357 aserciones**, **25 pruebas MySQL/InnoDB / 241 aserciones**, **70 JavaScript** y **106 Flutter POS**, todas aprobadas. MySQL incluye la cadena completa, el caso financiero obligatorio, cuatro carreras de procesos y la guardia no destructiva de referencias duplicadas. Se ejecutaron tokens Bearer reales de Passport: identidad válida 200, cuenta ajena 404 y token revocado 401.

Chrome confirmó entrega, abono con revisión independiente, liquidación y reapertura con motivo capturado desde la interfaz; el listado/indicadores se actualizan después del éxito. La prueba Flutter confirma el motivo/UUID y el estado abierto tras recargar. Los nuevos tests de estado impiden que una respuesta tardía muestre otra cuenta o una proyección anterior, y conservan operaciones pendientes sin inventar reintentos.

[Resultados estructurados y límites](evidencia/cierre-local-2026-12-20/verificacion.json). Las pruebas MySQL repiten aceptación del dominio en otro motor; no son cobertura funcional adicional. No se certifica hardware ni datos productivos por ejecutar fixtures locales.
