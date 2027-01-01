# CAT-16–21 — Tabla administrativa del catálogo

## Estado y alcance

**EN_VALIDACION**, 2026-12-06. Implementación web en el catálogo administrativo existente (`/settings/products`). Se conservan sus indicadores, importación/exportación CSV completa, administración de familias/búsqueda, detalle y enlace a Nuevo artículo. No cambia el catálogo operativo del POS ni Flutter. M02 global permanece **PARCIAL** por sus pendientes anteriores.

| Tarea | Estado | Entrega |
| --- | --- | --- |
| CAT-16 | EN_VALIDACION | Tabla específica compacta, selección inicial, identidad unificada y acciones horizontales. |
| CAT-17 | EN_VALIDACION | Columnas visibles y densidades compacta, cómoda y accesible, con preferencias por usuario. |
| CAT-18 | EN_VALIDACION | Familias múltiples, categoría y activación/desactivación por selección explícita autorizada. |
| CAT-19 | EN_VALIDACION | Exportación del reporte de selección y etiquetas de barras imprimibles sin crear códigos. |
| CAT-20 | EN_VALIDACION | Filtros, orden y paginación en servidor; carga, error, reintento y resultados vacíos. |
| CAT-21 | EN_VALIDACION | Regresiones, ausencia de N+1, documentación, diagramas y criterios de aceptación. |

## Auditoría y decisiones

El listado utilizaba `inventory-panel.js` con `paged/table`, un renderizador genérico empleado por otros módulos. Producto y SKU ocupaban columnas distintas; la selección se agregaba a la celda de acciones y los enlaces tenían dimensiones excesivas. Se sustituye exclusivamente el renderizado del catálogo mediante `product-catalog-table.js`. Los demás listados mantienen el componente genérico.

`ProductAdminCatalog` es una proyección administrativa de las mismas tablas: `products`, `product_presentations`, `categories`, `product_family_product`, `product_families`, `client_types` y `price_list_items`. No es otra fuente de verdad. No se agregan migraciones, columnas, dependencias ni procesos de normalización automática. Los nombres históricos se conservan literalmente; solo se limita su representación visual.

Las referencias físicas hijas se agrupan bajo el producto comercial vigente. El inventario **no se suma entre presentaciones**: cada referencia conserva unidad, cantidad y estado. Se utiliza `InventoryAvailabilityService` con contexto por lote y su alcance de almacenes. `AdminMediaService.presentMany` renueva las fotografías privadas con una sola consulta y conserva el comportamiento de `present` para los otros consumidores.

## Funcionamiento

### Tabla y navegación

La primera columna contiene la selección de la fila y el encabezado permite marcar la página actual con estado intermedio. Después aparecen Producto, Categoría, Familias, Presentaciones, Precios, Inventario, Estado y Acciones. Producto reúne fotografía (o sustituto), nombre y SKU. El nombre ocupa como máximo dos líneas; su botón abre un diálogo con el contenido íntegro, también accesible mediante teclado. No depende del tooltip para consultar el texto completo.

Editar lleva a la ficha de Información general. Más abre un diálogo contextual con accesos a Presentaciones, Precios, Clasificación, Alias, Inventario, Configuración e Historial y mantiene Consultar detalle. La disponibilidad de accesos de edición y precios depende de las capacidades del actor.

En móvil la tabla conserva la comparación entre columnas dentro de una región horizontal enfocable, con indicación de desplazamiento; la página completa no se desborda. Los filtros complementarios se agrupan en un desplegable (abierto inicialmente en escritorio). Los controles tienen etiquetas; los diálogos nativos gestionan foco, Escape y restitución al disparador. Los estados se anuncian con `role=status` y los errores del lote con `role=alert`.

### Preferencias

Columnas visibles permite ocultar las columnas opcionales. Producto, selección y acciones permanecen disponibles. Precios e Inventario solo se muestran con sus permisos. Las tres densidades cambian separación, tipografía, fotografías y controles sin modificar datos ni cantidad de resultados.

Preferencias en `localStorage`, clave `psr:catalog-table:v1:{user_id}`. Se conservan en ese navegador para ese usuario; no se sincronizan entre dispositivos. Se validan al recuperarlas; un JSON inválido vuelve a los valores iniciales. Si el almacenamiento está bloqueado, la tabla sigue funcionando y las preferencias duran la sesión. No se guardan filas, cantidades, precios ni selecciones en ese almacenamiento.

### Filtros y orden

Búsqueda compartida por nombre, alias, familia, SKU, referencia o código; filtros por categoría, familia, activo/inactivo y configuración de precios. Orden por nombre, categoría, número de presentaciones, estado y precios mediante encabezados, con dirección anunciada. La API también admite orden por SKU. Paginación de 15, 30 o 50 productos, estable por ID como desempate.

Se reutiliza `createLiveSearch`: debounce, invalidación inmediata y descarte de respuestas antiguas, incluida una página anterior que llega después de otra búsqueda. Cambiar búsqueda/filtros limpia la selección; cambiar página la conserva explícitamente. La búsqueda semántica conserva el mecanismo existente `ProductSearch` (que carga candidatos para puntuar términos); el paginado de resultados y la ordenación se realizan en servidor. No se introduce un segundo índice de búsqueda.

### Estados de información

- Categoría/familias/SKU/presentaciones ausentes: **Sin configurar**.
- Precios: **Completos**, **Parciales**, **Sin configurar**, con número de combinaciones **en cero** cuando existe ese valor. Cero no pasa a considerarse un precio válido o gratuito. Se evalúan las presentaciones activas vendibles y los tipos reales con precio positivo MXN, igual que la matriz canónica. No se inventan tarifas para tipos inexistentes. Producto sin uso vendible: **No aplica**. Sin permiso se omite la columna y se impide filtrar/ordenar por sus datos.
- Inventario: **Sin registro**, **Parcial: cantidad**, cantidad registrada (incluido **0**), **No aplica · sin control** y aviso **Por conciliar**. Cada referencia muestra su propia unidad. Sin permiso, el servidor devuelve `inventory: null`; no se descargan cantidades para ocultarlas en CSS.
- Estado: **Activo/Inactivo**, expresado con texto además de color.

### Acciones masivas

Selección explícita de hasta **200 productos principales**, entre páginas. No existe selección implícita de todos los resultados. La barra indica el alcance y permite limpiar. Las mutaciones abren una confirmación concreta:

- **Asignar familias:** agrega una o varias familias reales; conserva las asignaciones actuales, alias y palabras clave. Delega en `ProductSearchCatalog.assign`.
- **Cambiar categoría:** asigna una categoría real o deja Sin configurar; delega en `ProductCatalogService.save`.
- **Activar/desactivar:** delega en el mismo servicio que la ficha individual; activar valida nombre, tipo real y unidad mediante el validador compartido de autoría. Se mantienen las restricciones de custodia y demás controles de dominio. No activa presentaciones independientes ni retira requisitos documentales.
- **Exportar selección:** descarga un reporte CSV (ID, nombre comercial, SKU, categoría, estado), con protección de fórmulas y sin modificar referencias. Es distinto del CSV completo de intercambio existente, cuyo enlace y formato se conservan. No incluye costos ni se anuncia como plantilla de reimportación.
- **Etiquetas de barras:** abre un documento imprimible, una etiqueta por presentación registrada o referencia principal cuando aún no tiene presentaciones. Usa el código de barras registrado o, si está vacío, su SKU exacto. No crea, normaliza ni guarda códigos. Formato **Code 39**, sin Mod43 opcional; no se genera QR en este incremento (la acción solicitada admite QR o barras). Imprimir/guardar PDF usa el diálogo del navegador.

Los códigos Code 39 aceptan 1–30 caracteres `0–9 A–Z espacio - . $ / + %`. Los incompatibles o ausentes se indican explícitamente y se excluyen de impresión; no se convierten a mayúsculas ni se sustituyen por identificadores inventados. Imprimir a 100%; confirmar lectura en impresora/lector físicos antes de operación. Las etiquetas no reemplazan marcados, autorizaciones ni controles de seguridad del artículo. Referencia del alfabeto/patrones: [ZXing Code39Reader](https://github.com/zxing/zxing/blob/master/core/src/main/java/com/google/zxing/oned/Code39Reader.java).

## Contratos y autorizaciones

Rutas compartidas bajo `/api/products/admin-table` y `/inventory/operations/products/admin-table`:

| Método y sufijo | Contrato |
| --- | --- |
| GET raíz | Filtros validados; paginador con proyección y versión por fila. `products.view`. |
| GET `/options` | Categorías/familias reales. `products.view`. |
| POST `/bulk` | `request_id` UUID, `action`, `product_ids`, `versions` y `family_ids` o `category_id` según acción. `products.manage`. |
| POST `/export` | `product_ids`; CSV del reporte seleccionado. `products.manage`. |
| POST `/labels` | `product_ids`; HTML imprimible. `products.manage`. |

`prices.view` controla proyección/filtro/orden por precios; `inventory.view` controla cantidades y mantiene el alcance del actor por almacén. Se revalidan todos los permisos en cada petición, incluso en un reintento o descarga. Los formularios web de salida envían CSRF; las respuestas de documentos son privadas y no se almacenan en caché compartida. La API conserva su autenticación existente.

Las mutaciones usan `IdempotencyService`/`InventoryTransaction`: bloqueo ordenado, comparación de la versión de cada producto y transacción completa del lote. La versión incluye `updated_at`, categoría, estado y familias; un cambio obsoleto devuelve 409 antes de escribir. Un fallo de dominio revierte todo el lote, incluidos auditorías e idempotencia incompleta. Una respuesta perdida conserva el cuerpo, selección y UUID para reintentar exactamente la misma operación. La interfaz bloquea cambios/cierre del diálogo y protege la salida mientras el resultado es incierto. Un error definitivo permite corregir/revisar la selección.

Las consultas de página cargan familias, presentaciones, referencias, precios y fotografías por lote. Se prueba que el número de consultas no crece por cada fila. No se leen costos para la respuesta del listado. El servicio de dominio registra los cambios autorizados en la auditoría existente.

## Diagrama de flujo

```mermaid
flowchart TD
    A[Abrir catalogo] --> B[Recuperar preferencias del usuario]
    B --> C[Consultar pagina con filtros y orden]
    C --> D{Respuesta vigente}
    D -->|No| C
    D -->|Si| E[Tabla compacta o estado vacio]
    E --> F[Seleccionar productos entre paginas]
    F --> G[Revisar accion y confirmar lote]
    G --> H[Validar permisos y versiones en servidor]
    H -->|Conflicto| I[Conservar seleccion y revisar]
    H -->|Valido| J[Servicios canonicos en transaccion]
    J --> K{Resultado}
    K -->|Confirmado| L[Limpiar seleccion y actualizar tabla]
    K -->|Incierto| M[Congelar cuerpo y UUID]
    M -->|Reintentar igual| H
    E --> N[Editar seccion o consultar nombre completo]
    F --> O[Exportar reporte o imprimir etiquetas existentes]
```

## Diagrama de clases

```mermaid
classDiagram
    ProductAdminCatalogController --> ProductAdminCatalog
    ProductAdminCatalogController --> ProductBarcode
    ProductAdminCatalog --> ProductSearch
    ProductAdminCatalog --> ProductSearchCatalog
    ProductAdminCatalog --> ProductCatalogService
    ProductAdminCatalog --> ProductAuthoringService
    ProductAdminCatalog --> InventoryAvailabilityService
    ProductAdminCatalog --> AdminMediaService
    ProductAdminCatalog --> IdempotencyService
    IdempotencyService --> InventoryTransaction
    ProductCatalogTable --> LiveSearch
    ProductCatalogTable --> ProductAdminCatalogController
```

`ProductCatalogTable` y `LiveSearch` representan módulos JavaScript; el resto son clases Laravel. Las relaciones y precios se conservan en las tablas existentes; el generador de barras no tiene persistencia ni acceso externo.

## Casos de uso

```mermaid
flowchart LR
    C[Usuario con consulta de catalogo] --> A[Buscar filtrar y ordenar]
    C --> B[Elegir columnas y densidad]
    C --> D[Consultar nombre completo y detalle]
    P[Permiso de precios] --> E[Consultar configuracion por tipo]
    I[Permiso de inventario] --> F[Consultar referencias en almacenes autorizados]
    M[Administrador de productos] --> G[Editar una seccion]
    M --> H[Asignar familias o categoria a seleccion]
    M --> J[Activar o desactivar con validaciones]
    M --> K[Exportar seleccion]
    M --> L[Imprimir etiquetas de codigos existentes]
```

## Criterios de aceptación y pruebas

1. Checkbox inicial, foto/nombre/SKU juntos, nombre de dos líneas con acceso completo mediante teclado; texto histórico idéntico en base.
2. Ocho columnas semánticas, controles horizontales y diálogo de acciones con accesos a las ocho secciones autorizadas.
3. Columnas/densidad se recuperan por usuario en el navegador, incluso ante almacenamiento inválido; sin datos operativos persistidos en el cliente.
4. Filtros/orden/página enviados al servidor; respuestas obsoletas descartadas, consulta fallida recuperable y vacío explícito.
5. Selección explícita entre páginas, tope 200, limpieza al cambiar filtros y confirmación del alcance antes del lote.
6. Rechazo de permisos revocados, referencias hijas y versiones obsoletas; reintentos idempotentes y reversión íntegra por restricciones de custodia.
7. Familias se agregan conservando las anteriores; categorías y estado se guardan por los servicios existentes. Ningún lote altera precios ni stock.
8. Inventario cero, desconocido, parcial y no aplicable se distinguen; referencias de unidades diferentes no se suman. Estado de precio cero explícito.
9. Exportación/etiquetas respetan selección y CSRF; CSV neutraliza fórmulas; códigos ausentes/incompatibles nunca producen otra referencia.
10. Consultas en lote incluidas fotos privadas, sin N+1 por producto; nombres no confiables tratados como texto.
11. Página contenida a 390 px y texto 200%, región de tabla desplazable y foco visible; escritorio conserva comparación.
12. Regresiones de búsqueda en vivo, edición, importación CSV, POS, inventario y autorizaciones conservadas según la suite y alcance de navegador.

Resultados, comandos y límites en [evidencia de la tabla](../../evidencia/M02-tabla-administrativa.json).

## Límites y entrega

Sin migraciones ni cambios automáticos de datos importados. La comprobación MySQL local es de solo lectura; los registros de prueba se crean únicamente en SQLite aislado. Sin despliegue a producción. La revisión visual y automatizada no certifica lector de pantalla humano, impresora/escáner físicos ni dispositivos móviles reales. Las preferencias son locales al navegador. Las tareas quedan EN_VALIDACION para aceptación humana; no se cierran los pendientes globales de M02.

## Filtro de productos con existencias — 2026-12-31

En **Productos → Filtros → Inventario → Con existencias (> 0)** se muestran los productos principales que tengan al menos una referencia controlada por inventario con saldo físico neto positivo en almacenes activos. Incluye cantidades decimales y referencias físicas hijas. Se calcula el saldo por referencia, sin sumar unidades diferentes; no se incluyen ubicaciones inactivas ni puestos de venta, manteniendo el alcance del inventario que muestra esta tabla.

El filtro usa `stock_state=positive` en `products/admin-table`, se valida en backend, requiere `inventory.view` y respeta `WarehouseScope`. Se aplica en SQL antes de paginar y puede combinarse con búsqueda, familias, estado y los filtros existentes. Su indicador se puede quitar individualmente o mediante **Limpiar filtros**; la opción **Todos** conserva la consulta anterior. Considera existencias físicas, no disponibilidad después de reservas o protección. No realiza movimientos ni modifica saldos.

Implementación incremental según los estándares Laravel de TejuinoLabs: consulta parametrizada con `EXISTS`, agrupación por referencia, permisos de servidor y regresión en base aislada. Sin migraciones, dependencias nuevas ni despliegue.

Verificación:

- Tres casos nuevos: saldos positivos/cero/negativos/no registrados, decimales, referencias hijas, saldo neto entre almacenes, ubicaciones elegibles, paginación, validación, permisos y alcance de almacenes.
- Regresión `ProductAdminCatalogTest`: 23 pruebas y 210 aserciones correctas, excluyendo únicamente el caso preexistente `test_publication_requires_review_and_settings_permission_and_rolls_back_ineligible_selection`, documentado y reproducido previamente en el baseline.
- Unitarias JavaScript del catálogo: siete pruebas correctas.
- Fixture de tabla en Chrome: 43 aserciones correctas en cada tamaño (escritorio 1280 px, iPad 768 px y móvil 390 px), incluyendo envío del filtro al servidor, indicador activo y eliminación del filtro.
- `npm run build`, Pint y `git diff --check`: correctos.
