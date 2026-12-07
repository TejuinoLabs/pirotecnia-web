# CAT-26–31 · Administración de familias, búsqueda y transferencias

2026-12-06 · **EN_VALIDACION**. Implementación web, con migración aditiva aplicada y verificada en MySQL local. M02 continúa PARCIAL. Sin despliegue a producción.

## Auditoría previa

`inventory-panel.js` abría `productSearchManager` dentro del diálogo general. Este mezclaba familias, edición de sus alias, asignación/retiro masivo, importación/exportación de términos y un formulario por cada búsqueda sin resultados. Cargaba todas las familias, no mostraba conteos de productos, compartía el enlace de plantilla con la exportación y no tenía previsualización de términos. La tabla administrativa de productos ya tenía selección entre páginas, versiones y lotes idempotentes: se reutiliza.

Fuentes existentes: `product_families`, `product_family_product`, `inventory_product_aliases` y `product_search_misses`. El catálogo de familias, normalización y escrituras siguen en `ProductSearchCatalog`; productos, precios y existencias conservan sus servicios. La ficha por producto mantiene Alias y búsqueda; su editor legado individual continúa disponible donde ya se utilizaba. Se elimina únicamente el administrador general largo, no esas capacidades.

La bandeja anterior eliminaba el término al resolverlo. No existían estados para consultar revisados o descartados. Se añade estado y metadatos a la misma tabla, sin crear otro registro de términos: `review_status`, `reviewed_by`, `reviewed_at`, `review_details`. Las filas existentes quedan pendientes; sus campos originales se conservan. No se pueden reconstruir revisiones que el comportamiento anterior ya hubiese eliminado.

## Uso funcional

### Navegación

En **Catálogo de productos** aparecen **Productos**, **Familias**, **Términos de búsqueda** e **Importar y exportar**. Los usuarios sin `products.manage` conservan Productos, sin acceso a las herramientas administrativas. Los paneles permanecen montados; cambiar de sección conserva filtros, página, selección, densidad, columnas y posición interna de la tabla de productos. `catalog_section` en la URL permite abrir una sección directamente. El resumen estadístico existente queda disponible en un desplegable para no desplazar la administración bajo varias tarjetas en teléfono. No se guardan datos de negocio en otro almacén.

Volver a Productos actualiza las opciones de familia sin reconstruir la tabla; volver a Familias o Términos actualiza datos conservando sus filtros y página. Los errores de lectura permiten reintentar y no descartan la tabla anterior. Cada sección ofrece su información gradualmente; no vuelve a abrir el modal general.

### Familias

Tabla con nombre, nombres alternativos, cantidad de productos canónicos relacionados, estado y acción Editar. Búsqueda por nombre/alias, filtro de activas/inactivas, veinte registros por página, carga y vacío explícitos. Los alias largos se limitan visualmente a dos líneas; se consultan completos en Editar. No se modifica el valor almacenado.

**Crear familia** y **Editar** abren un único diálogo de ancho máximo 40 rem y altura máxima 85dvh. Nombre, alias mediante chips y estado usan los componentes ya existentes. Enter agrega un chip; sus acciones permiten editar o quitar. Los controles tienen etiquetas y foco visible; el diálogo usa el comportamiento nativo de teclado y devuelve el foco al cerrar. Salir con cambios pide confirmar su descarte y la salida de página avisa de captura pendiente. Los errores conservan el formulario. Guardar mantiene autorización, unicidad normalizada y auditoría del servicio existente.

Para asignar una familia desde la ficha: crearla en **Catálogo → Familias → Crear familia → Guardar familia**, volver a abrir la ficha para cargar las opciones, elegirla en Clasificación y guardar esa sección. El buscador de la ficha sigue seleccionando familias existentes; Enter no crea nombres nuevos.

### Acciones masivas

Solo aparecen en Productos cuando hay selección explícita. La barra informa cuántos productos hay seleccionados, con el límite vigente de 200. Asignar familias añade las elegidas; Quitar familias retira únicamente las marcadas. Las demás relaciones se conservan y no se elimina la familia del catálogo. El diálogo muestra la cantidad afectada antes de confirmar. Se reutilizan selección canónica, comparación de versiones, bloqueo, transacción, UUID idempotente y `ProductSearchCatalog.assign`.

Se mantienen cambio de categoría, activación/desactivación, etiquetas y exportación de la selección. No se añaden acciones masivas permanentes en Familias ni en Términos.

### Términos de búsqueda

La bandeja presenta término registrado, frecuencia, último registro, estado y Revisar/Consultar. Búsqueda, filtro Pendientes/Revisados/Descartados/Todos y paginación de veinte registros en servidor. No se genera ningún formulario por fila.

Seleccionar Revisar abre un solo formulario. El administrador elige nombre alternativo de producto, palabra clave de producto, nombre alternativo de familia o descarte con motivo. La búsqueda de producto es explícita, con resultados remotos y selección manual; no usa exclusivamente los primeros productos cargados en la página. Una respuesta anterior no selecciona ni reemplaza una elección reciente. Ningún término se asocia por escribir, filtrar o abrir el formulario.

Confirmar guarda la asociación mediante el servicio vigente o el descarte, conserva el registro con responsable/fecha/detalle y genera auditoría. La transacción bloquea el término; una segunda revisión de un estado terminal responde 409, sin duplicar decisiones. Consultar muestra el detalle de registros revisados o descartados, sin volver a aplicar asociaciones. Los alias y palabras clave ya asignados a productos siguen editándose en **Productos → Más → Alias y búsqueda**.

### Importar y exportar

La sección elige el alcance: términos/familias, productos/presentaciones/inventario o precios. Se distingue plantilla vacía, exportación existente, importación e instrucciones. Las herramientas especializadas de productos y precios se enlazan con sus flujos originales de previsualización, confirmación, permisos y recuperación; no se reimplementan.

Para términos, la plantilla solo tiene `product_id,sku,aliases,families,keywords`. Las tres últimas columnas son listas JSON; una lista vacía se representa con `[]`. Límites anteriores: 2 MB y 5000 filas. El archivo pasa primero por **Previsualizar cambios** sin escribir. Se muestran identidad y contenido a fusionar de las primeras veinte filas, junto con la cantidad total validada. La confirmación envía el mismo archivo capturado y vuelve a validar en servidor. Cambiar archivo invalida la previsualización; cambiar de formato con un archivo pendiente exige confirmar su descarte. Cambiar de sección conserva archivo y previsualización.

La importación añade términos y relaciones, conserva los anteriores y no cambia precios, inventario o estado de familias existentes. Las identidades producto/SKU deben coincidir. Los errores de cualquier fila invalidan la operación y las escrituras permanecen atómicas. No se introdujo idempotencia nueva para familias/importación de términos: ante una respuesta incierta se indica consultar el estado antes de repetir. Los lotes de productos y el importador especializado mantienen sus garantías idempotentes existentes.

## Auditoría del registro de búsquedas

Antes, `ProductSearch.apply` registraba ausencias por defecto; era llamado por búsquedas con debounce, autocompletados y refrescos. Una pausa entre teclas podía registrar prefijos, y múltiples consultas podían aumentar la frecuencia sin representar nuevas búsquedas terminadas. La clave normalizada única evitaba duplicados exactos de identidad, pero no términos distintos que fueran prefijos unos de otros. Los contadores previos no permiten identificar con certeza la intención del usuario.

Ahora la búsqueda por defecto es de solo lectura. La confirmación con Enter de Productos y POS opta explícitamente por `record_miss=1`; los teclados, filtros, paginación, autocompletados y refrescos automáticos no lo envían. El resultado y la selección de productos no cambian. Cada búsqueda confirmada sin coincidencias incrementa la frecuencia de la identidad normalizada existente. Revisados/descartados no se reabren automáticamente.

La lectura local encontró **4 términos**, **0 grupos duplicados por identidad normalizada** y **2 candidatos por prefijo**. Son indicios, no una clasificación confirmada: no se borraron, fusionaron, asociaron ni descartaron registros automáticamente. El respaldo previo permanece fuera del repositorio con permisos 0600; la evidencia publicada solo contiene conteos. Producción no fue consultada ni remediada.

## Arquitectura y contratos

- `catalogAdministration`: monta navegación y paneles persistentes; crea diálogos bajo demanda y conserva estado de interfaz. Reutiliza `node/control/action/terms/choose` de `product-search-admin.js` y `productCatalogTable`.
- `ProductSearchCatalog.familyTable`: proyección paginada con conteo correlacionado e índice existente de relaciones. Sin consultas por familia. `GET search/families?table=1` es optativo; sin él se mantiene el contrato usado por fichas y selectores.
- `GET search/misses`: filtros `q/status/page`; predeterminado pendientes. `POST .../resolve` conserva servicio canónico y añade cierre auditado; `POST .../discard` requiere motivo y el mismo permiso de gestión.
- `POST search/import` admite `preview=1`, compartiendo lectura y validación con confirmación. El contrato de confirmación anterior continúa disponible. `GET search/export?template=1` y `GET csv/export?template=1` descargan solo encabezados.
- `ProductAdminCatalog.bulk` amplía `action` con `family_remove` y delega el retiro al servicio existente. Conserva versiones, auditoría, transacción e idempotencia.
- `ProductSearch.apply` cambia el predeterminado a `recordMiss=false`; los puntos explícitos reciben una bandera validada. El algoritmo de coincidencias, las clasificaciones y las modalidades comerciales no cambian.

No se alteran nombres, precios, presentaciones, stock, tipos de clientes ni comprobantes históricos. Las tablas compactas de Productos, Familias, Términos y la matriz compartida declaran `data-mobile-cards="off"` para respetar su diseño propio: la conversión global a tarjetas móviles claras no debe sustituir sus encabezados o colores. La integración en Blade verifica este contrato. No hay dependencias nuevas. La migración `2026_12_21_000001_preserve_product_search_reviews` es aditiva; el `down` rechaza una reversión que perdería el historial de revisión. Para desplegar, ejecutar la migración revisada antes de habilitar la nueva bandeja y compilar los assets. No ejecutar rollback destructivo.

## Diagramas

```mermaid
flowchart TD
    A[Catálogo] --> B[Productos con estado persistente]
    A --> C[Familias paginadas]
    A --> D[Bandeja de términos]
    A --> E[Importar y exportar]
    B --> F[Selección explícita y conteo]
    F --> G[Confirmar lote autorizado]
    C --> H[Un diálogo de familia con chips]
    D --> I[Seleccionar un término]
    I --> J[Revisar asociación o motivo de descarte]
    J --> K[Transacción y auditoría conservan registro]
    E --> L[Elegir alcance y formato]
    L --> M[Plantilla o exportación o previsualización]
    M --> N[Confirmación explícita y validación atómica]
```

```mermaid
classDiagram
    InventoryPanel --> CatalogAdministration
    CatalogAdministration --> ProductCatalogTable
    CatalogAdministration --> ProductSearchAdminUI : chips y controles
    ProductSearchController --> ProductSearchCatalog
    ProductSearchController --> AuditService
    ProductSearchCatalog --> ProductFamily : tabla existente
    ProductSearchCatalog --> ProductFamilyProduct : relación existente
    ProductSearchController --> ProductSearchMiss : misma tabla con revisión
    ProductAdminCatalog --> ProductSearchCatalog : asignar o retirar
    ProductAdminCatalog --> IdempotencyService
    CashierService --> ProductSearch : registro explícito
    ProductPresentationCatalog --> ProductSearch
```

Los nodos ProductFamily/ProductFamilyProduct/ProductSearchMiss identifican tablas del dominio, no modelos Eloquent nuevos.

```mermaid
flowchart LR
    A[Administrador autorizado] --> B[Buscar crear y editar familias]
    A --> C[Administrar alias mediante chips]
    A --> D[Seleccionar productos y confirmar asignación o retiro]
    A --> E[Filtrar términos pendientes revisados o descartados]
    A --> F[Revisar un término manualmente]
    A --> G[Descargar plantilla o exportar]
    A --> H[Previsualizar y confirmar CSV]
    U[Usuario con consulta de productos] --> P[Consultar Productos]
    U --> R[Servidor rechaza gestión sin permiso]
```

## Criterios de aceptación

1. Cuatro secciones sustituyen el modal general; volver a Productos conserva el mismo control de búsqueda, página y selección. Solo se ofrecen secciones administrativas con autorización.
2. Familias pagina en servidor, filtra nombre/alias/estado y muestra conteo sin N+1; crear/editar usa un diálogo y chips compartidos.
3. La barra masiva permanece oculta sin selección. Asignar agrega; retirar elimina únicamente enlaces explícitos. Se informa la cantidad antes de confirmar y se conserva el reintento idempotente existente.
4. La bandeja no contiene formularios repetidos. Solo una revisión explícita y autorizada puede asociar o descartar; ambos estados conservan el término y auditoría.
5. Escribir fragmentos y refrescar resultados no registra búsquedas; Enter confirma el registro y normalizaciones equivalentes comparten contador.
6. Plantilla no contiene datos, exportar conserva el formato y el importador valida identidad/listas/límites. Previsualizar no escribe y confirmar conserva atomicidad y relaciones anteriores.
7. Tablas y diálogos funcionan en ancho estrecho y texto al 200 %, con etiquetas, foco visible, controles nativos, avisos y protección de captura. Se revisan visualmente los estados antes/después.

## Pruebas y seguimiento

[Evidencia técnica y resultados](../../evidencia/M02-administracion-catalogo.json). [Comparación visual y galería](../../evidencia/M02-administracion-catalogo/README.md).

PHP cubre contratos anteriores, paginación/conteos, filtros, permisos, descarte sin asociación, revisión retenida, estados terminales, ausencia de fragmentos, normalización y frecuencia, previsualización sin escritura, plantillas y retiro conservador/idempotente. Node mantiene las regresiones existentes. Chrome verifica el módulo y la integración dentro del Blade real con API simulada, conservación de tabla, formulario único, chips, confirmación, carga/error/vacío y CSV. Se mantienen las regresiones de tabla de productos, importador especializado y POS.

MySQL local recibió solo la migración aditiva respaldada; las lecturas nuevas se verificaron en transacción de solo lectura. No hubo importación, revisión ni asignación de datos del negocio durante las pruebas. La emulación no sustituye validación física en iPad/Safari, lector de pantalla ni aceptación del operador. Pendientes de aceptación humana, sin despliegue.

## Distribución posterior

La segunda iteración [CAT-32–37](CAT-32-espacio-tabla.md) sustituye el resumen estadístico desplegable y la distribución de Productos por una barra de indicadores y controles compactos. Mantiene los flujos de familias, bandeja y transferencias descritos aquí.
