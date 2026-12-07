# INV-09–11 · Consulta compacta de inventario

2026-12-07 · **EN_VALIDACION**. Implementación web y comprobaciones automáticas realizadas; aceptación de operadores, lector de pantalla y dispositivos físicos pendientes. No modifica movimientos, precios, cantidades, reservas, reglas de conciliación ni permisos. M03 global continúa PARCIAL.

## Experiencia funcional

La consulta habitual comienza directamente con **Existencias**, un encabezado compacto con área/ubicación efectiva, una sola navegación del módulo y búsqueda, área, filtros y densidad en la misma barra. Los indicadores dejan de preceder al listado. Las operaciones autorizadas se reúnen en **Operaciones**, a la derecha del encabezado; no se muestran grupos vacíos.

La tabla principal presenta siete columnas: Producto, Físico, Reservado, Disponible, Faltante, Registro y Acciones. Producto reúne fotografía cuando existe, nombre de dos líneas, SKU y unidad. El texto almacenado no se modifica: el nombre completo está en su título y en el detalle accesible. Los botones **Ver** y **Más** se alinean horizontalmente. Ver permite consultar todos los valores devueltos por el endpoint, sin exigir permiso para editar o abrir la ficha administrativa del producto.

El detalle conserva mínimo, protegido, sueltos, ventas y entregas por conciliar, tránsito, consignación y compras pendientes, además de las existencias principales. Más ofrece únicamente las acciones autorizadas de ficha del producto, mínimo por ubicación y conteo. Los formularios y servicios anteriores siguen ejecutando validaciones, revisión de saldo, motivos, permisos e idempotencia. No se crea un ajuste por abrir o filtrar una consulta.

Las cantidades desconocidas se identifican como **Sin registro**, las parciales como **Parcial**, el cero comprobado como **0**, los productos sin control como **No aplica** y los campos ausentes como **—**. Un estado de registro ausente no se presume registrado. La alerta **Por conciliar** conserva el desglose de ventas/entregas en el detalle.

Los filtros activos se muestran como chips eliminables. Cambiar búsqueda/área/ubicación/estado vuelve a la primera página; los filtros y el área efectiva se reflejan en la URL. Una respuesta anterior no reemplaza una consulta más reciente, ni durante el debounce. Ante un error se mantienen los datos anteriores identificados como tales, se bloquean sus operaciones de fila y se ofrece reintento. Las acciones capturan la ubicación del resultado que las originó; no utilizan silenciosamente una ubicación recién seleccionada sin confirmar.

La paginación del servidor conserva sus 15 productos y una única referencia al total. No se agrega ordenamiento local sobre páginas parciales ni se cambia el motor de consultas. La densidad compacta/cómoda/accesible se conserva por usuario en `psr:inventory-table:v1:<id>`; no almacena datos comerciales. Con poco ancho o texto ampliado se reutilizan las mismas filas como fichas, conservando campos y filtros. Los objetivos táctiles son de 44 px y de 48 px para acciones en densidad accesible. No se reduce el texto para forzar columnas.

## Navegación y rutas auditadas

| Sección | Ruta existente y comportamiento |
|---|---|
| Existencias | `/panel/inventories`; `/inventory` conserva su redirección anterior |
| Movimientos y Kardex | `/inventory/kardex`; historial y exportación conservan filtros documentales |
| Necesidades de inventario | `/inventory/needs`; conserva periodos, ubicación, requerimientos por especificación y exportación |
| Transferencias | `/inventory/transfers`; detalle, borrador, envío, cancelación y recepción existentes |
| Conciliación | El índice existente con `stock_state=reconciliation`; no hay un módulo financiero o ruta nueva |
| Auditoría | `/inventory/audit`, exclusivamente con `audit.view` |
| Resumen | El índice existente con `view=summary`; conserva indicadores, riesgos, críticos paginados y movimientos recientes |

Se eliminan las cuatro subpestañas redundantes del listado y los enlaces de navegación repetidos en su barra de acciones. El menú global conserva módulos relacionados como Compras, solicitudes de ajuste, inventario inteligente y equipos. Movimientos y Transferencias usan nombres consistentes con la navegación local. No se generan pantallas ni módulos ausentes.

Los doce indicadores originales se muestran como cifras compactas en **Resumen**, etiquetado como vista general de todas las áreas. Riesgos, productos críticos y movimientos recientes se despliegan bajo demanda. Los críticos conservan el paginador completo y el acceso anterior mediante `critical_page`; ese parámetro abre el resumen y el bloque correspondiente. La consulta normal no calcula el resumen global ni sus proyecciones, evitando ese trabajo antes de mostrar existencias.

Kardex conserva cinco columnas de lectura más acciones; Antes/después, usuario, origen/destino y saldo permanecen en Detalle. Sus filtros menos frecuentes están en Más filtros y el CSV usa todos los filtros capturados, estén desplegados o no. Se conserva el filtro heredado de categoría para consulta documental, sin convertir datos históricos en familias.

Necesidades muestra seis columnas operativas y Detalle para mínimo, reservado, próximo evento y accesos autorizados a preparación. Transferencias mantiene Detalle y reúne transiciones en Más con las mismas confirmaciones. Auditoría retira el JSON extenso de cada fila y lo presenta íntegro en Detalle. Se utilizan controles compactos compartidos, sin tarjetas administrativas por registro.

## Autorización y ámbitos

| Capacidad | Aplicación conservada |
|---|---|
| `inventory.view` | Existencias, movimientos, necesidades, transferencias, filtro de conciliación |
| `inventory.view` y ámbito no restringido | Resumen global; no se publica para almacenes restringidos |
| `audit.view` | Auditoría; un auditor sin permiso de inventario no obtiene el índice de existencias |
| `inventory.adjust` | Conteo físico, corrección de movimiento y entradas/salidas que ya permitía el servicio |
| `inventory.capture.receive` o `inventory.adjust` | Agregar mercancía, conforme a la operación existente |
| `inventory.dispatch` | Retirar mercancía y crear/enviar/cancelar traslado según estado |
| `inventory.return` | Recepción física de traslado según estado |
| `products.manage` / `products.view` | Configurar mínimo / ficha administrativa del producto |
| `rules.manage` | Política de prioridades y alertas desde Necesidades |
| `events.prepare` | Accesos a preparación desde necesidades o riesgos |

`WarehouseScope` y la autorización del servidor permanecen como autoridad. El indicador de presentación `location_required` refleja ese ámbito: el selector restringido ofrece solamente áreas/ubicaciones autorizadas y selecciona una ubicación efectiva, evitando llamar “todas” a una consulta que el servicio resuelve a un almacén concreto. Un intento de indicar una ubicación ajena sigue recibiendo 404. Un lector sin permisos de operación conserva Ver, sin menú administrativo de fila o de encabezado. La visibilidad no reemplaza el control de cada endpoint.

## Arquitectura

- `InventoryPanelView` conserva el proveedor de datos, permisos y catálogos; únicamente decide cuándo calcular el resumen y transmite el ámbito de presentación. No cambia servicios de dominio ni el esquema.
- Blade separa estructura, navegación y resumen en `operations`, `workspace-navigation` y `workspace-summary`. Los encabezados de Eventos y Configuración se conservan fuera del área de Inventario.
- `inventoryWorkspace` reutiliza `createLiveSearch`, `inventoryStockValue`, `formatInventoryQuantity`, `watchCatalogWidth` y controles `pc-*` del catálogo. No mantiene saldos paralelos ni deriva cantidades desde conteos de la página.
- `inventory-panel.js` sigue siendo el adaptador de formularios y endpoints existentes. El detalle de lectura usa los datos ya autorizados; la ficha administrativa mantiene su comprobación independiente.
- Los estilos de la estructura `inventory-workspace` y la tabla `iw-*` están en el sistema de diseño compartido. No se carga el tema del POS ni se alteran las tablas del catálogo.
- Se conserva la protección de operaciones pendientes de los formularios. Los diálogos restauran foco; los menús admiten teclado/Escape y sus paneles se ajustan al viewport disponible.

## Flujo

```mermaid
flowchart TD
    Abrir[Abrir Inventario] --> Autorizar[Autorización y WarehouseScope existentes]
    Autorizar --> Vista{Sección solicitada}
    Vista -->|Existencias o Conciliación| Consulta[Filtros y consulta autorizada existente]
    Consulta --> Vigente{Respuesta corresponde a la última consulta}
    Vigente -->|Sí| Tabla[Tabla compacta o fichas; cantidades canónicas]
    Vigente -->|No| Ignorar[Descartar respuesta atrasada]
    Consulta -->|Error| Reintentar[Conservar resultado anterior; bloquear sus acciones y reintentar]
    Tabla --> Detalle[Ver desglose sin modificar existencias]
    Tabla --> Operacion[Más u Operaciones; solo capacidades efectivas]
    Operacion --> Dominio[Formulario y servicio anteriores revalidan ámbito, saldo e idempotencia]
    Vista -->|Resumen autorizado| Resumen[Calcular indicadores globales y críticos paginados]
    Vista -->|Otra sección| Historial[Servicios de Kardex, necesidades, transferencias o auditoría]
```

## Clases y componentes

```mermaid
classDiagram
    OperationalInventoryPanelController --> InventoryPanelView
    InventoryPanelView --> WarehouseScope
    InventoryPanelView --> InventoryDashboardService : solo resumen explícito
    InventoryPanelView --> OperationsBlade
    OperationsBlade --> WorkspaceNavigationBlade
    OperationsBlade --> WorkspaceSummaryBlade
    InventoryPanelJS --> InventoryWorkspaceJS
    InventoryWorkspaceJS --> CreateLiveSearch
    InventoryWorkspaceJS --> InventoryStockService : endpoint existente
    InventoryWorkspaceJS --> InventoryQuantityFormatter
    InventoryPanelJS --> OperationalInventoryController : formularios existentes
    OperationalInventoryController --> InventoryMovementService
    InventoryMovementService : count(data, actor)
```

Los nombres Blade/JS representan componentes de presentación, no modelos o tablas nuevas. El dominio y los controles financieros/de inventario siguen en las clases existentes.

## Casos de uso

```mermaid
flowchart LR
    Lector[Usuario con inventory.view] --> Consultar([Buscar existencias por área y ubicación])
    Lector --> Distinguir([Distinguir cero, desconocido, parcial y no aplicable])
    Lector --> Detalle([Consultar desglose de existencias])
    Lector --> Kardex([Consultar y exportar Kardex filtrado])
    Encargado[Operador autorizado] --> Conteo([Registrar conteo o movimiento mediante formulario existente])
    Encargado --> Transferir([Gestionar transiciones autorizadas de traslado])
    Auditor[Usuario con audit.view] --> Auditar([Consultar antes y después en detalle])
    Global[Usuario de inventario sin restricción de almacén] --> Resumen([Consultar indicadores generales y críticos])
    Limitado[Usuario de almacén restringido] --> Ubicacion([Consultar solamente ubicación autorizada])
```

## Aceptación y evidencia

- [x] Siete superficies existentes, una navegación local y encabezado compacto sin módulos nuevos.
- [x] Tabla de siete columnas, identidad conjunta, acciones horizontales y desglose completo de lectura.
- [x] Búsqueda/filtros, consulta atrasada, error/reintento, paginación, densidad, texto ampliado y conservación del resultado al girar.
- [x] Resumen explícito sin cálculo global en el índice normal; críticos paginados y URL anterior conservados.
- [x] Límites del servidor para lectores, auditores y almacenes; menús ocultos según capacidades efectivas.
- [x] Pruebas de dominio existentes, PHP, Node, Chrome y comparación antes/después. [Capturas y resultados](../../evidencia/M03-interfaz-compacta/README.md).
- [ ] Aceptación de operadores, lector de pantalla y Safari/iPad físicos. No se certifica concurrencia MySQL por pruebas SQLite.
