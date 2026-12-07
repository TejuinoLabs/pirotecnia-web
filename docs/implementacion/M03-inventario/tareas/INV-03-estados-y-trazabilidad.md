# INV-03/04/05/07 — Estados de registro y trazabilidad documental

## 1. Estado y problema

EN_VALIDACION, 2026-12-06. Antes, la ausencia de `inventory_balances` se presentaba como cero/agotado. Un primer conteo real de cero no conservaba el registro y el Kardex carecía de filtros por venta/traslado/operación comercial. La conciliación de faltantes ya existía y se reutiliza.

## 2. Alcance y reglas

Sin registro no equivale a ausencia física. `unknown` significa ninguna ubicación consultada registrada; `partial` significa solo algunas; `registered` significa todas las ubicaciones del ámbito registradas. Los artículos sin control usan `not_tracked`. No se crean saldos por consultar. Las cantidades numéricas conservan su significado de registro conocido; UI etiqueta subtotales parciales y evita mostrar un cero verificado cuando falta registro. No se extrapola mercancía ni se cambian reservas para suplirla.

## 3. Datos y compatibilidad

Sin migraciones nuevas. `InventoryAvailabilityService` agrupa suma física y número de ubicaciones registradas en una consulta, respetando ubicación, área, productos y alcance del usuario. Añade `stock_registration`, `physical_stock_known`, `registered_locations`, `expected_locations`, `pending_sale_stock`, `pending_commercial_stock` y `needs_reconciliation`. Las cantidades anteriores se conservan para clientes existentes. El subtotal comercial pendiente usa unidades base explícitas de la entrega y se agrupa por origen de almacén, sin revelar cuentas/documentos ajenos.

## 4. Conteos y conciliación

Un conteo autorizado conserva el saldo real resultante. Con cero y sin saldo anterior se inserta el registro de cero, con auditoría y sin movimiento ficticio. Cualquier diferencia crea el movimiento habitual. Se mantienen clave de idempotencia, comparación de saldo y bloqueo transaccional existentes. La cantidad contada representa existencia actual después de ventas/entregas: no se descuenta la mercancía otra vez. Una entrega comercial requiere los conteos de origen/custodia conforme a su flujo existente. Las alertas de origen se actualizan al completar la conciliación.

## 5. Alertas y consulta

Los filtros `unknown`, `partial` y `reconciliation` complementan los anteriores. Bajo mínimo/agotado requieren registro completo del ámbito; un almacén registrado en cero sí puede estar agotado. Los contadores de ausencia/parcialidad/conciliación se muestran aparte. Alertas internas distinguen `unknown` y `pending_reconciliation` de `exhausted`; el estado y los pendientes forman su huella, sin notificar repetidamente lecturas idénticas. Mínimos por ubicación y reservas de eventos mantienen servicios y permisos existentes.

## 6. Flujo implementado

```mermaid
flowchart TD
    A[Consultar inventario autorizado] --> B[Agregar solo ubicaciones del ambito]
    B --> C{Registros fisicos presentes}
    C -->|Ninguno| D[Sin registro]
    C -->|Algunos| E[Subtotal parcial]
    C -->|Todos| F[Existencia registrada incluso cero]
    D --> G[Conteo fisico autorizado]
    E --> G
    F --> H[Disponible reservas y alertas]
    G --> I[Comparar saldo e identificar solicitud]
    I --> J[Guardar diferencia real y auditoria]
    J --> K[Conciliar entregas anteriores sin otro descuento]
    K --> H
```

## 7. Clases y responsabilidades

```mermaid
classDiagram
    InventoryStockService --> InventoryAvailabilityService
    InventoryDashboardService --> InventoryAvailabilityService
    InventoryAlertService --> InventoryAvailabilityService
    InventoryMovementService --> InventoryTransaction
    InventoryMovementService --> InventoryAlertService
    ProductPresentationService --> InventoryAlertService
    OperationService --> InventoryAlertService
    InventoryOperationsController --> InventoryLedgerService
    InventoryOperationsController --> InventoryNeedsService
```

## 8. Casos de uso y permisos

```mermaid
flowchart LR
    C[Consulta autorizada] --> A[Ver registro desconocido parcial o verificado]
    C --> B[Filtrar pendientes y Kardex documental]
    C --> E[Exportar mismos filtros]
    R[Responsable con inventory.adjust] --> F[Contar existencia actual con motivo]
    F --> G[Resolver discrepancia sin repetir salida]
    O[Operador autorizado] --> H[Registrar entrada salida o traslado existente]
    H --> I[Confirmar recepcion real]
    P[Preparacion autorizada] --> J[Reservar para evento sin mover stock]
```

Permisos `inventory.view/adjust/dispatch/return`, WarehouseScope y autorizaciones comerciales siguen en servidor. El cajero no adquiere permisos de ajuste por confirmar existencia física. No se habilitan equivalencias, recepción ficticia ni revisión documental automática.

## 9. Kardex y validación

GET `/inventory/movements` y `/inventory/movements/export` admiten `origin` (sale/event/purchase/transfer/count/adjustment/commercial/capture/legacy), `sale_id`, `transfer_id` y `commercial_operation_id`, además de los filtros existentes. El filtro de venta incluye movimientos compensatorios vinculados; `source_document` identifica el documento real de cada movimiento, incluso correcciones. El saldo histórico se calcula sobre todo el Kardex anterior, no sobre la selección filtrada. CSV añade tipo, ID y documento de origen; conserva protección contra fórmulas.

[Evidencia](../../evidencia/M03-validacion.json): suite completa Laravel, regresiones Flutter de inventario/POS/comercial, Node y Chrome móvil simulados. Casos nuevos: desconocido frente a cero, conteo cero sin movimiento, parcial por almacenes, ámbito de usuario, venta pendiente y conteo sin doble salida, entrega comercial, documentos y exportación. Se conservaron los límites de consultas del proyecto; no se relajaron las pruebas de rendimiento.

## 10. Límites y continuidad

M03 global permanece PARCIAL. No se aplicaron migraciones ni operaciones de negocio sobre MySQL real durante este incremento. Bloqueos MySQL concurrentes, conteos físicos, impresoras y dispositivos nativos no se certifican con SQLite/Chrome emulado. Empaques abiertos y equivalencias DP-26, identificación/documentos especiales y política adicional de reasignación DP-24 conservan sus procedimientos. La captura manual existente permanece disponible; no se añade un proveedor de IA ni se registra una interpretación sin revisión humana.
