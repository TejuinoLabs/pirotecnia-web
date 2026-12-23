# Ajuste local posterior a la aceptación

Por solicitud expresa del usuario, se reparó únicamente MySQL local (`127.0.0.1`, entorno Laravel `local`) después del ensayo aislado documentado anteriormente. No se modificó producción.

La migración `2027_01_09_000007_extend_custody_reconciliation` ya tenía tablas y columnas, pero faltaba su registro en `migrations` y el índice único de partida por ajuste. Se contrastaron columnas, tipos, claves e índices, se verificó ausencia de duplicados y se agregó el índice faltante antes de registrar esa migración. Se explicitó su nombre `custody_adjustment_dispatch_unique` en el archivo para respetar el límite de identificadores MySQL. No se convirtió el historial incompleto en un rollback ni se borraron filas.

Se completaron las cinco migraciones restantes (000008–000011 y hoja digital). Se guardó respaldo privado de estructura y datos de las tablas afectadas en `/private/tmp/psr-local-pre-sheet-20261218-115401.jsonl.gz`; no se incluye en el repositorio. Huellas antes/después de saldos, movimientos, despachos, devoluciones, recibos y ventas sin cambios. Verificación final: ninguna migración pendiente y lectura del tablero de preparación correcta, incluida la columna `delivered_condition` que faltaba.

En la nota de venta PDF se imprime `cashier_receipt.issuer.rfc` y se conserva el `notice` configurado por el usuario. Reimpresiones antiguas completan campos ausentes del emisor desde configuración sin reemplazar su nombre registrado. Se amplió el pie para el RFC; verificados PDF real de una página y paginación de 50 partidas. Pruebas de nota y corrección: 16 aprobadas, 211 aserciones. No se alteran textos del usuario ni reglas fiscales/comerciales.

## Finalización física con inventario pendiente

Se corrigió el bloqueo al finalizar una preparación físicamente completa cuando el producto todavía no tiene saldo registrado o tiene saldo insuficiente. La finalización conserva el sello, autor y revisión del primer llenado; guarda en la auditoría una advertencia identificada por nombre y número de requerimiento, visible al volver a consultar desde web y Flutter. La advertencia indica actualizar/revisar inventario antes de la salida física. Al corregir el inventario y finalizar otra vez, se reemplaza el aviso vigente sin borrar el historial anterior.

Cuando existen pendientes, no se inventan existencias ni se crean reservas o picking parciales; se conservan las reservas que ya existían. Cuando todas las partidas permiten confirmar inventario, se reutiliza el flujo anterior de reservas y picking. La confirmación estricta de inventario y las validaciones de salida física se mantienen. No se agregaron migraciones ni se ajustaron saldos de negocio para esta corrección.

Regresión Laravel: 81 pruebas y 923 aserciones aprobadas (preparación UX, hoja digital y salidas), incluidos inventario inexistente/cero, reintento idempotente, conservación de saldos y prohibición de usar el sello físico como autorización de inventario. Se comprueba además que, después de registrar saldo, la finalización conserve el flujo normal y deje de mostrar el aviso anterior.
