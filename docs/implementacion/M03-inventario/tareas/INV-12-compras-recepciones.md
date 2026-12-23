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
- Se admiten **Presupuesto de Venta y Nota de Venta con texto seleccionable**, máximo 5 MB. No se agrega OCR ni compatibilidad universal. Las inconsistencias de estructura, fechas o importes que rechaza el parser se muestran como errores; proveedor desconocido y asociaciones pendientes impiden confirmar. Varios conceptos pueden usar la misma existencia sin fusionarse.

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

## Corrección de importación de notas de venta (21-12-2026)

El lector de PDF reconocía exclusivamente el encabezado `Presupuesto de Venta`. Se amplió el mismo parser para aceptar `Nota de Venta` con folio, usando la tabla existente de cantidad, producto, precio e importe. La respuesta añade `document_number` cuando corresponde; la revisión muestra tipo y folio y el registro conserva ese origen en observaciones. No requiere migraciones ni dependencias nuevas.

Se mantienen las validaciones de importe por partida, total, fecha y resumen de conceptos/artículos. El proveedor sigue siendo obligatorio y no se deduce del cliente o colaborador. Los pagos/créditos del PDF quedan fuera de la tabla de productos y no generan cobros, deuda ni recepción física automática. Los presupuestos y las importaciones previas conservan compatibilidad.

Verificación local: 15 pruebas de importación/workspace con 223 aserciones; prueba adicional temporal con los dos PDF proporcionados por el usuario a través del endpoint real de preview en SQLite en memoria, 12 aserciones. Las pruebas permanentes usan una nota sintética; no se copiaron documentos privados al repositorio. Se verificaron lectura y previsualización sin crear compras ni movimientos en la base del negocio. Pint aprobado para los tres archivos PHP modificados. Sin cambios en producción.

### Pendientes de vinculación del PDF

Se corrigió la validación del asistente que consideraba repetidos los `product_id` vacíos. Solo se comparan selecciones de catálogo efectivas; una fila sin vínculo genera un único pendiente. Cada aviso identifica número y descripción del concepto. Inicialmente los duplicados reales impedían confirmar; la ampliación de existencias compartidas descrita abajo reemplaza esa restricción.

La pantalla conserva una lista de pendientes con botones **Revisar** que regresan al paso editable y enfocan proveedor o buscador del concepto. El aviso superior es un resumen breve, evitando repetir toda la lista. No se asigna un proveedor a partir del cliente ni se vinculan productos ambiguos automáticamente.

Validación adicional: 8 pruebas Node (validación documental y cantidades/importes), 15 pruebas PHP de compras sin fallos y prueba de navegador del asistente, foco de proveedor/concepto y regresión de teclado/rotación a 1024 px. Build Vite aprobado, con su advertencia existente de chunk superior a 500 kB. Se aplicaron las reglas TejuinoLabs de validación, integridad y UI accesible; no cambian permisos, esquema ni registros del negocio.

### Conceptos con alias y existencia compartida (21-12-2026)

Regla confirmada por el usuario: Garra y Hulk comparten actualmente la existencia de c/25. En compras, varios renglones pueden seleccionar el mismo producto de inventario. Permanecen como conceptos independientes, con su cantidad y costo propios; no se crean existencias paralelas ni se consolidan costos mediante promedios. La revisión identifica de forma informativa qué conceptos comparten existencia. No se modificaron nombres, presentaciones ni alias globales del catálogo.

Se agrega `source_description` nullable a `operational_purchase_items` mediante `2026_12_21_000002_add_source_description_to_purchase_items.php`. En una importación proviene de la descripción extraída del PDF, no del payload del navegador; se conserva al consultar/editar la compra y se muestra al recibir. Es un campo aditivo del contrato existente. Los registros anteriores quedan con descripción de origen nula; el PDF original y su extracción conservan su trazabilidad previa. Instalar esta migración antes de usar el código actualizado; no ejecutar su reversión con información de origen que deba conservarse.

La validación permite repetir `product_id` en conceptos de compra. La recepción sigue identificando cada renglón por `purchase_item_id` y rechaza recibir dos veces el mismo identificador dentro de una solicitud. Se mantienen permisos, bloqueo de compra, cantidades pendientes y claves idempotentes. Guardar la compra no suma inventario; recibir dos renglones de tres unidades del mismo producto suma seis, una sola vez al reintentar la misma operación.

Migración aplicada exclusivamente en MySQL local, verificando que no cambien las cantidades de productos, compras, conceptos, recepciones ni movimientos existentes. No se registró la compra real del usuario ni se alteraron existencias del negocio.

Validación: 108 pruebas PHP relacionadas de compras, inventario, comercio y administración (1,191 aserciones), 10 pruebas Node, Pint y build aprobados. Navegador: selección compartida, avance a confirmación sin fusionar renglones, foco, teclado y rotación aprobados. La ejecución amplia detectó además una aserción previa en `InventorySupplyTest::test_web_inventory_needs_transfers_and_event_supply_render_with_original_shell` (línea 494), que espera el texto «Preparación del evento». Se reprodujo con los servicios de compras anteriores a este cambio; no se modificó ese módulo ni se declaró pasada esa prueba.
