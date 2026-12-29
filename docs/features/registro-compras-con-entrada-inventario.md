# Registro de compra con entrada de inventario

Cambio local del 28 de diciembre de 2026, solicitado por el usuario: al registrar una compra se da por realizada su revisión física y se utiliza la ubicación destino capturada para ingresar sus cantidades. No hay un segundo paso de recepción para las compras nuevas registradas desde el panel.

## Comportamiento

- Nueva compra manual, confirmación de captura rápida e importación PDF registran `status=received` y exigen ubicación destino. Las pantallas mantienen la validación existente de cantidades, costos e impuestos.
- Se reutiliza `PurchaseReceiptService::create` con el estado recibido: crea el documento y todos sus conceptos, registra una recepción completa y utiliza los movimientos existentes de tipo `purchase_receipt`, dentro de la misma transacción. Cada referencia conserva su cantidad, presentación, costo y descripción; conceptos repetidos no se fusionan.
- Se conserva la regla existente de recepción: los productos que controlan inventario suman existencias en el destino y el costo de compra se actualiza desde sus conceptos. Registrar la compra no registra pagos.
- Guardar un borrador de captura rápida no crea compras ni movimientos. Si falta destino o autorización, la confirmación falla y conserva el borrador.
- La recepción integrada exige el permiso existente `inventory.entries.record` en el contexto de almacén, con compatibilidad `purchases.receive` para usuarios sin permisos por contexto, y respeta el alcance de almacenes y las ubicaciones de almacenamiento válidas.
- Los reintentos reutilizan la clave de idempotencia, el borrador confirmado o el token PDF, según el flujo, para evitar duplicar compras, recepciones y existencias.

## Compatibilidad e historial

No se migran ni se reciben automáticamente compras anteriores. Sus recepciones registradas y pendientes mantienen el recorrido de recepción existente. La edición de compras recibidas conserva las restricciones actuales sobre conceptos y destino para proteger el kardex.

El contrato existente de creación por API sigue admitiendo `draft` y `ordered` para clientes que registran pedidos administrativos. Las pantallas nuevas envían `received` al confirmar el registro. No se añaden tablas, estados, dependencias ni migraciones.

## Verificación

`PurchaseRegistrationReceiptTest` cubre registro manual y PDF, confirmación de captura rápida, ubicación obligatoria, permisos de entrada, conservación del borrador y reintentos sin duplicados. Las pruebas de estado JavaScript verifican los payloads de registro y el bloqueo de confirmación cuando falta destino.

Verificación al preparar los microcommits (2026-12-29):

- `PurchaseRegistrationReceiptTest` y `PurchaseWorkspaceTest`: 10 pruebas aprobadas, 133 aserciones, sobre SQLite en memoria.
- `purchase-document-validation.test.mjs` y `purchase-quick-state.test.mjs`: 19 pruebas aprobadas.
- Pint de los cinco archivos PHP implicados, comprobación de sintaxis de los cuatro archivos JavaScript modificados y `git diff --check`: aprobados.
- La suite completa `tests/Feature/Purchases` aún presenta 17 errores de preparación de `QuickPurchaseCaptureTest` por la columna `public_catalog_entries.authorization_reference` ausente y un fallo de autorización (403 frente a 201) en `PurchaseDocumentImportTest::test_purchasing_can_create_and_select_a_product_without_leaving_the_import_and_retries_reuse_it`. No se presenta esa suite como aprobada; esas incidencias requieren seguimiento.
