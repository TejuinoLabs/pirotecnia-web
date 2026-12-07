# INV-12–15 · Compras y recepciones

Fecha: 2026-12-07. Implementado, EN_VALIDACION: pendiente aceptación humana, lector de pantalla y dispositivos físicos. M03 permanece PARCIAL. Este incremento web respeta las rutas, permisos y servicios existentes; no ejecuta migraciones ni modifica registros de negocio locales.

## Experiencia funcional

- Listado compacto: una acción primaria «Nueva compra», «Importar PDF» secundaria, indicadores de total/actuales/históricas/por recibir/recibidas, buscador y estado, panel de origen y fechas, densidades compacta/cómoda/accesible, paginación del servidor de 15 registros. Indicadores calculados con los mismos filtros, antes de paginar. Se conservan filtros en la URL.
- «Actual» significa `uses_operational_inventory`, no año calendario. Una compra antigua puede pertenecer al circuito operativo; una compra histórica reciente conserva su origen.
- Alta/edición en página dedicada: información general, conceptos en tabla y resumen financiero/observaciones. Cantidades de hasta tres decimales y costos/impuestos de hasta dos. Costo cero se acepta; cantidad cero no. Una captura vacía permanece desconocida hasta registrar explícitamente el valor, incluido cero. Sin proveedor manual se conserva el comportamiento opcional existente; en PDF es obligatorio identificarlo.
- El estado persistido se presenta separado de las acciones. La captura administrativa ofrece borrador o pendiente de recepción. La recepción física es una acción explícita, con ubicación, cantidades verificadas y confirmación propia. No se precaptura la cantidad recibida. Se mantienen recepciones parciales, auditoría y cancelación del saldo restante.
- Después de una recepción no se permite modificar conceptos, destino ni estado desde el formulario; se conserva la edición administrativa admitida por el servicio. Los históricos son de solo lectura, con sus fuentes y valores originales visibles.
- Un solo botón guarda el documento. Indicador de cambios, protección al abandonar, errores y reintento de lectura. Las mutaciones sin confirmación conservan cuerpo y clave originales; la UI bloquea otra operación hasta recuperar el resultado.
- PDF: selección → revisión extraída y asociación explícita al catálogo → inconsistencias y revisión de impuestos → confirmación administrativa. Atrás no borra la captura. Se reutiliza el autocomplete y el alta contextual existente, sin crear productos automáticamente. Un hash ya registrado ofrece abrir su compra.
- El formato soportado sigue siendo **Presupuesto de Venta con texto seleccionable**, máximo 5 MB. No se agrega OCR ni compatibilidad universal. Las inconsistencias de estructura, fechas o importes que rechaza el parser se muestran como errores; proveedor desconocido, asociaciones pendientes y duplicados impiden confirmar.

## Auditoría y límites encontrados

| Hallazgo | Tratamiento en este incremento |
| --- | --- |
| `confirmed` es un estado del circuito heredado; no significa una recepción operativa registrada. | Se muestra «Confirmada (histórica)»; no se convierte ni se introduce en transiciones nuevas. |
| `subtotal`, `tax`, `total` se agregaron con default cero; el cero histórico no acredita importe conocido. | «Sin verificar» en listado histórico y valor almacenado visible; no se recalcula ni migra. |
| Existen conceptos en `productables`, `equipment_purchase`, `purchase_items` y `operational_purchase_items`. | Lectura adicional `legacy_items` para históricos, con fuente. Sin fusionar ni duplicar conceptos en persistencia. |
| `purchase_items.quantiy` es un campo heredado y no registra costo documental. | Se conserva su nombre físico; costo desconocido, sin tomar el precio actual del catálogo. |
| El parser devuelve impuesto adicional cero sin identificar IVA en el documento. | Metadato `tax_status=not_itemized`, etiqueta «No desglosados» y revisión explícita requerida para el asistente; constancia en observaciones. No se infiere tasa fiscal ni se altera el total extraído. |
| El circuito antiguo puede adoptar documentos con conceptos operativos y subtotal almacenado diferente. | Aviso de discrepancia; antes de guardar un operativo cuyo subtotal difiera se solicita confirmación explícita del recálculo existente. Históricos no admiten edición. No se repara automáticamente ningún registro. |
| La API existente acepta `status=received` con permiso de recepción para clientes anteriores. | Se conserva compatibilidad; el nuevo flujo envía `administrative_only=true`, que rechaza `received`. El asistente exige también `tax_reviewed`. |
| La API de listado de compras tiene alcance global según `purchases.view`; el middleware comprueba ubicación cuando una operación identifica su destino. | Se conservan estos límites. No se redefine silenciosamente el alcance comercial por almacén en una tarea visual. |

Consulta local de solo lectura: tres compras históricas `confirmed`, sin conceptos operativos ni recepciones, tres relaciones de producto heredadas y totales almacenados cero. No se incluyen nombres de proveedores ni identificadores de negocio en las capturas. Esta muestra no certifica el contenido del documento original.

### Estados persistidos y operaciones

| Estado | Significado / acción existente |
| --- | --- |
| `draft` | Borrador; puede editarse a `ordered`. No admite recepción. |
| `ordered` | Documento pendiente de recepción; admite recepción explícita. |
| `partial` | Parte físicamente recibida; puede recibir pendiente o cancelar saldo. |
| `received` | Cantidades recibidas; no aparece acción de recepción adicional. |
| `cancelled` | Saldo cancelado; recepciones y movimientos previos se conservan. |
| `confirmed` | Estado heredado, presentado sin equipararlo a recepción operativa. |

## Arquitectura técnica

`PurchaseController` y `InventoryPanelView` seleccionan listado o ficha Blade. `purchases-workspace.js` coordina presentación Alpine, formularios, revisión y recepción independiente. Las ocho primitivas Blade `panel.page-header`, `metric-strip`, `data-table`, `table-toolbar`, `action-menu`, `form-wizard`, `status-indicator` y `empty-state` reutilizan tokens y estilos compactos del catálogo/inventario. No se agrega dependencia de UI ni un servicio de compras paralelo.

`OperationalInventoryController::purchases` aplica filtros validados y agrega métricas sobre el mismo query. El cálculo financiero visible utiliza enteros de precisión arbitraria (`purchase-numbers.js`), redondeo por concepto a centavos antes de sumar. El servicio existente conserva la autoridad sobre importes y transacciones. El nuevo indicador administrativo es un atributo de transporte, excluido de columnas persistidas.

`PurchaseReceiptService` mantiene validación, transacción, trazabilidad, cantidades pendientes y costos. `PurchaseDocumentImportService` mantiene PDF privado, SHA/token y asociación a compra; añade la revisión administrativa sin modificar el parser ni la extracción guardada. `createLiveSearch` descarta respuestas atrasadas. La misma clave idempotente se reutiliza al recuperar una mutación; no se reconstruye el cuerpo desde campos modificados.

No cambian modelos, esquema, políticas ni permisos. Eliminar el modal de compras del antiguo JS evita dos formularios activos con reglas divergentes. Ventas conserva su flujo.

### Correspondencia de navegación

| Ruta existente | Destino actual |
| --- | --- |
| `/inventory/purchases` | Redirección conservada al listado. |
| `/panel/purchases` | Listado compacto. |
| `/panel/purchases/create` | Página administrativa. |
| `/panel/purchases/create?import=pdf` | Asistente documental, misma ruta de alta. |
| `/panel/purchases/{id}` | Consulta y recepción física explícita cuando corresponda. |
| `/panel/purchases/{id}/edit` | Edición dedicada autorizada. |
| `/inventory/operations/purchases…` | API web existente, con sesión/CSRF/permisos. |
| `/api/purchases…` | Compatibilidad con clientes existentes conservada. |

## Diagramas

```mermaid
flowchart LR
    Menu[Inventario: Compras] --> Lista[Listado compacto]
    Lista --> Alta[Nueva compra]
    Lista --> PDF[Importar PDF]
    Lista --> Ficha[Consulta del documento]
    Ficha --> Editar[Edición administrativa]
    Ficha --> Recepcion[Confirmar recepción física]
    PDF --> Ficha
    Alta --> Ficha
    Editar --> Ficha
```

```mermaid
flowchart TD
    Documento[Capturar o seleccionar PDF] --> Revision[Validar información y conceptos]
    Revision --> Error{Errores o datos pendientes?}
    Error -->|Sí| Revision
    Error -->|No| Confirmar[Confirmación administrativa]
    Confirmar --> Guardar[Guardar documento sin movimientos]
    Guardar --> Consulta[Consulta de compra]
    Consulta --> Autorizado{Estado y permiso admiten recepción?}
    Autorizado -->|Sí| Verificar[Capturar cantidades físicamente verificadas]
    Verificar --> Recibir[Servicio de recepción: auditoría y movimientos]
    Autorizado -->|No| Consulta
```

```mermaid
classDiagram
    PurchaseController --> InventoryPanelView
    InventoryPanelView --> PurchaseWorkspace : vistas Blade y configuración
    PurchaseWorkspace --> OperationalInventoryController : API existente
    PurchaseWorkspace --> CatalogAutocomplete
    OperationalInventoryController --> PurchaseReceiptService
    OperationalInventoryController --> PurchaseDocumentImportService
    PurchaseDocumentImportService --> PurchaseDocumentParser
    PurchaseDocumentImportService --> PurchaseReceiptService
    PurchaseReceiptService --> Purchase
    PurchaseReceiptService --> InventoryMovementService
    PurchaseReceiptService --> AuditService
    Purchase --> Product : relaciones heredadas
    Purchase --> Equipment : relaciones heredadas
    class PurchaseWorkspace {
        load()
        saveDocument()
        nextStep()
        receive()
        sendPending()
    }
```

`PurchaseWorkspace` representa la fábrica Alpine, no un modelo adicional de dominio.

```mermaid
flowchart LR
    Lector[Usuario con purchases.view] --> Consultar([Consultar, buscar y filtrar documentos])
    Capturista[Usuario con purchases.create] --> Capturar([Crear y editar documento])
    Capturista --> Importar([Revisar PDF y asociar conceptos])
    Capturista --> Cancelar([Cancelar saldo pendiente])
    Receptor[Usuario con purchases.receive] --> Recibir([Verificar y recibir físicamente])
    Recibir --> Controles([Estado, ubicación y cantidades pendientes])
    Capturar --> Auditoria([Persistencia y auditoría existentes])
    Importar --> Auditoria
    Cancelar --> Auditoria
```

La visibilidad de controles no reemplaza autorización del servidor. Las páginas requieren consulta; las mutaciones requieren sus permisos efectivos, y recepción conserva verificación de ubicación y cantidades.

## Criterios de aceptación y pruebas

| Criterio | Evidencia / resultado |
| --- | --- |
| Lista compacta 1280×800 | Tabla a 224.30 px del viewport, dentro de 280 px (35%); más de seis filas completas. |
| Indicadores consistentes | Prueba HTTP de búsqueda/origen/fechas/estado y página de 15; vacío devuelve contadores cero. |
| Histórico no convertido ni recalculado | Test de relaciones heredadas y cero conservado; edición bloqueada. |
| Desconocido distinto de cero | Pruebas JS para costo/impuesto vacíos y cero, centavos y milésimas; costo cero aceptado por HTTP. |
| No recepción implícita | Test HTTP de documento manual y PDF administrativo; cero movimientos/recepciones antes de recepción explícita. |
| Revisiones PDF y duplicados | Tests de proveedor, mapeos, archivo, SHA/token, revisión de impuestos y compatibilidad previa. |
| Recepciones protegidas | Test parcial, conceptos inmutables después de recibir, cancelación conserva movimiento. |
| Permisos preservados | Lector consulta; no abre altas ni muta ni recibe; suite comercial y de autorización completa. |
| Conservación de captura y recuperación | Chrome: rotación, validación, captura cero, respuesta perdida y reintento con misma clave. |
| Responsive y teclado | Chrome emulado escritorio, tablet vertical/horizontal y teléfono; Tab/Enter/Escape, foco modal y retorno. |

Ejecución reproducible (SQLite aislado; no usar migraciones de pruebas contra MySQL local):

```sh
php -d memory_limit=512M vendor/bin/phpunit
node --test tests/Browser/*.test.mjs
npm run build
php tests/Browser/render-purchases.php /panel/purchases
node tests/Browser/run-inventory-constraints.mjs file:///private/tmp/psr-purchases.html 1280x800 /private/tmp/compras.png purchases-workspace
```

`render-purchases.php` crea únicamente SQLite en memoria y simula APIs con datos ficticios. Las mutaciones reales se verifican en PHPUnit. Validación final: 493 pruebas PHP / 5,106 aserciones, 58 Node, Pint y build aprobados. También se comprueba recepción por teclado en teléfono. Chrome emulado no certifica Safari/iPad físico, contraste instrumental ni lector de pantalla. [Capturas y resultados](../../evidencia/M03-compras-recepciones/README.md).
