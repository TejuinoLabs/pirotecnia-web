# CAT-32–37 · Segunda iteración del espacio del catálogo

2026-12-06 · **EN_VALIDACION**. Implementación web, sin migraciones ni cambios de datos en esta iteración. M02 continúa PARCIAL; aceptación humana pendiente, sin despliegue.

## Auditoría y objetivo

La tabla compacta estaba precedida por un encabezado grande, un resumen separado, otro encabezado del listado, paneles con padding acumulado y filtros abiertos por defecto en escritorio. Columnas y densidad estaban separadas, el selector de tamaño de página estaba entre los filtros y el número de resultados aparecía en estado, título de tabla y paginación. Los anchos mínimos por celda provocaban desplazamiento horizontal incluso cuando el contenido podía caber.

Se detectó también una discrepancia de universo: las tarjetas generales contaban todas las referencias físicas, pero el listado administrativo presenta productos principales (`catalog_parent_id IS NULL`, con los scopes vigentes de Product). La nueva barra usa el mismo universo canónico que la tabla. Se trata de una proyección de lectura, sin consolidaciones ni alteraciones de catálogo.

El objetivo es aumentar el área útil de la tabla manteniendo acciones individuales y masivas, búsqueda, filtros, orden, permisos, preferencias y accesibilidad. Esta tarea sustituye la distribución descrita en CAT-26; su bandeja, familias y transferencias siguen funcionando.

## Funcionalidad

### Encabezado y navegación

El componente Blade compartido de encabezado recibe la variante optativa `compact`. Productos la activa; el resto de catálogos mantiene su presentación anterior. Migas, título y descripción ocupan menos altura. **Nuevo producto**, la única acción primaria de la página, está a la derecha y conserva el permiso existente. El título redundante del listado se reemplaza por un encabezado semántico visualmente oculto.

Las cuatro secciones permanecen montadas: Productos, Familias, Términos de búsqueda e Importar y exportar. Las pestañas tienen selección con subrayado y texto, sin competir con el botón primario. Al salir de Productos se ocultan su acción de alta, indicadores, barra de herramientas y selección. Volver conserva captura de búsqueda, filtros, página, preferencias, selección y desplazamiento interno.

### Indicadores

Una barra compacta muestra Total, Activos e Inactivos del catálogo principal completo. Los botones filtran únicamente el estado, manteniendo los demás filtros. El grupo se identifica como **Catálogo completo, sin filtros**; los filtros aplicados aparecen como chips y los resultados de la consulta se informan una sola vez en el pie.

La respuesta optativa de opciones añade `summary`; no cambia los contratos de productos ni las reglas de activación. Total coincide con el listado sin filtros y Activos + Inactivos = Total. Una consulta filtrada puede tener menos resultados que el indicador global. La barra se actualiza al volver a Productos y después de un lote confirmado. Si falla esa actualización se ocultan los indicadores obsoletos y se ofrece recuperar únicamente la consulta, sin reenviar la modificación confirmada.

### Herramientas

Una sola fila en escritorio agrupa buscador dominante, Filtros, densidad y Columnas. Sus etiquetas accesibles permanecen aunque algunas se oculten visualmente. Los paneles contextuales de filtros y columnas se abren sobre la página, no aumentan el espacio anterior a la tabla. Solo uno permanece abierto; se cierran al hacer clic fuera o con Escape, devolviendo el foco al resumen correspondiente.

Los filtros activos, incluida la búsqueda, aparecen como chips eliminables. Limpiar filtros conserva orden, tamaño de página y preferencias. Se mantiene el comportamiento previo que limpia la selección cuando cambia el universo consultado. El selector de productos por página pasa al pie, junto al rango de resultados y las acciones Anterior/Siguiente.

### Tabla y paginación

Se conserva identidad con fotografía, nombre, SKU, nombre histórico completo consultable, edición, menú contextual, columnas configurables, tres densidades y lotes autorizados. Nombre y SKU comparten ahora una misma acción de consulta con área táctil adecuada, evitando reservar un área grande al nombre y otra al SKU.

Los anchos se distribuyen según el contenido y las columnas visibles. Un mínimo calculado por columna permite desplazamiento cuando hace falta; ocultar columnas puede eliminarlo también en teléfono. No se crean precios, referencias ni etiquetas nuevas. Categoría o familias ausentes se muestran con raya y etiqueta accesible; las presentaciones en cero se muestran como 0; el inventario conserva sus estados de registro, cero, no aplicable y acceso restringido.

La tabla tiene desplazamiento interno con encabezados fijos y una altura que reserva el pie. El aviso horizontal solo aparece si existe desbordamiento real y se actualiza al cambiar ancho, texto o columnas. Los objetivos interactivos se mantienen desde 44 px en compacta y 48 px en accesible. Se conserva `data-mobile-cards="off"` para impedir que el diseño global convierta la tabla en tarjetas con otros colores.

La paginación muestra una única referencia: rango de resultados, total y página. El estado superior se reserva para carga, errores y confirmaciones; el caption semántico ya no repite el total.

## Arquitectura

- `panel/settings/inventory-catalog.blade.php`: distribución plana para Productos; las demás pantallas conservan tarjetas y contenedores anteriores.
- `components/panel/settings/header.blade.php`: variante compacta reutilizable, no un encabezado alternativo independiente.
- `catalog-administration.js`: navegación persistente y visibilidad de la acción específica de Productos. Familias, Términos y Transferencias conservan servicios y flujos.
- `product-catalog-table.js`: barra unificada, indicadores, chips, paneles, pie estable y distribución de columnas. Indicadores, campos y pie mantienen sus nodos para conservar foco. `ResizeObserver` se agrupa con `requestAnimationFrame` y se desconecta al destruir el componente; no recalcula geometría mientras el panel está oculto.
- `ProductAdminCatalog.options`: añade una consulta agregada de productos principales para `summary.total/active/inactive`. El alias `active_count` evita confundir el agregado con el cast booleano del modelo. No hay consultas por producto ni escrituras.
- `InventoryPanelView`: incluye `prices.view` entre las capacidades que ya filtra mediante autorización, para mostrar los controles de precios a quien realmente tiene ese permiso. No se otorgan permisos nuevos y los servicios siguen validándolos.
- `app.css`: consolida estilos de la tabla y controles compartidos. Se restringen las reglas genéricas de `details` administrativos para que no añadan bordes/padding a los paneles compactos. Las consultas de contenedor adaptan herramientas al ancho útil y texto ampliado.

No se modificaron modalidades, precios, stock, importaciones, clasificación, autorizaciones de escritura ni datos históricos. La única extensión de servidor es de lectura y respeta el mismo scope canónico. La lectura MySQL de validación utiliza una transacción de solo lectura.

## Diagramas

```mermaid
flowchart TD
    A[Encabezado compacto y pestañas] --> B{Sección elegida}
    B -->|Productos| C[Indicadores globales]
    C --> D[Buscador y herramientas contextuales]
    D --> E[Chips activos y selección]
    E --> F[Tabla con encabezados fijos]
    F --> G[Pie único y tamaño de página]
    B -->|Otra sección| H[Ocultar controles de Productos]
    H --> I[Conservar nodos y estado del listado]
    I --> C
    C -->|Filtrar estado| D
```

```mermaid
classDiagram
    InventoryCatalogBlade --> SettingsHeader : variante compact
    InventoryPanelJS --> CatalogAdministration
    CatalogAdministration --> ProductCatalogTable
    ProductCatalogTable --> ProductAdminCatalogController : consultas y lotes existentes
    ProductAdminCatalogController --> ProductAdminCatalog
    ProductAdminCatalog --> Product : agregado y listado canónico
    ProductCatalogTable --> ResizeObserver : geometría visible
    ProductCatalogTable --> CatalogPreferences : preferencia existente
```

Los nombres de interfaz representan los componentes y funciones existentes; no se añaden modelos de dominio.

```mermaid
flowchart LR
    U[Usuario autorizado] --> A[Consultar productos y resultados]
    U --> B[Filtrar con indicador o chip]
    U --> C[Configurar columnas y densidad]
    U --> D[Paginar desde el pie]
    U --> E[Cambiar sección conservando estado]
    M[Administrador autorizado] --> F[Crear desde encabezado]
    M --> G[Seleccionar y confirmar lote existente]
    K[Usuario de teclado o texto ampliado] --> H[Abrir herramientas y navegar sin perder controles]
```

## Criterios de aceptación y verificación

En la aplicación completa, Chrome emulado a 1280 × 800, tamaño de texto 16 px, zoom 100 % y densidad compacta, se comprueba:

1. La tabla inicia dentro del primer 35 % útil, y también antes de 280 px absolutos en la prueba.
2. Se muestran al menos seis filas completas con las ocho columnas autorizadas, sin desbordamiento horizontal.
3. Buscador y controles están alineados; el buscador ocupa más del 40 % de la barra.
4. Los indicadores coinciden con el universo principal; el pie es la única referencia a resultados.
5. Paneles abiertos no desplazan la tabla. Chips y controles secundarios se pueden operar y cerrar con teclado.
6. Cambiar columnas, densidad, sección o texto no pierde funcionalidades. El panel oculto conserva también el desplazamiento de tabla.
7. Los lotes mantienen selección, versiones, autorización y reintento; recuperar indicadores no repite una escritura confirmada.
8. Familias y las demás secciones no muestran indicadores ni controles del listado de Productos.

[Resultados y medidas](../../evidencia/M02-espacio-tabla.json). [Capturas comparativas](../../evidencia/M02-espacio-tabla/README.md). Las pruebas usan el Blade y assets reales con API simulada; PHP usa SQLite aislado y la comprobación de coherencia de datos usa MySQL local sin escritura. La emulación de tablet/teléfono no sustituye dispositivos físicos, Safari, lector de pantalla ni aceptación del operador.

## Corrección de desplazamiento y paginación — 13-12-2026

La altura anterior imponía al menos 14 rem a la tabla y reservaba solo 3.5 rem para el pie. Al ampliar el texto o reducir la pantalla, la paginación se envuelve y necesita más espacio; el listado conservaba un desplazamiento vertical interno innecesario. Además, el contenedor recibía `tabindex=-1` cuando no había desbordamiento horizontal, aunque sí hubiera filas fuera de la vista, impidiendo enfocarlo con Tab para desplazarse con teclado.

Ahora se mide el alto real de la paginación y se mantiene estable la altura respecto a la posición del listado en el documento. Cuando no queda espacio suficiente, en teléfono o con zoom táctil, se usa el desplazamiento vertical normal de la página. Las columnas conservan su desplazamiento horizontal. La tabla es enfocable cuando desborda en cualquiera de los dos ejes. Los cambios de ventana, viewport visual y tamaño del pie recalculan las medidas; los observadores y listeners se limpian al desmontar.

Verificación: `php85 tests/Browser/render-catalog-workspace.php`, `npm run build`, `node --test tests/Browser/product-catalog-table.test.mjs` y `node tests/Browser/product-catalog-scroll.test.mjs`. El recorrido de navegador usa el Blade real con API sintética: escritorio, viewport equivalente a zoom al 200 %, texto al 200 %, iPad vertical/horizontal, teléfono y ventana horizontal baja. Llega al pie y pulsa «Siguiente» mediante coordenadas reales del botón. También ejecuta las regresiones existentes del espacio de catálogo y la tabla administrativa. Las capturas se guardan por defecto en `/private/tmp/psr-product-scroll-evidence`. La emulación no sustituye Safari o dispositivos físicos.
