# Importación de control de polvorín

## Acceso y alcance

Catálogo de productos → Importar y exportar → **Importar control de polvorín Excel**. También está disponible desde el importador CSV y la matriz de precios. Requiere `products.manage` y `prices.view`.

Se amplía el importador Excel existente (`/settings/product-price-matrix/import`) sin cambiar el formato anterior, agregar dependencias ni modificar el esquema de datos. La vista previa y la vinculación no modifican productos, tarifas ni saldos. El operador selecciona artículos, vincula una presentación existente o prepara un alta con tipo, unidad y estado explícitos; después revisa y confirma.

## Formato Control Polvorín

Primera hoja, encabezados en fila 1, máximo 500 productos, 2,000 filas y 2 MB. Se leen únicamente A:I, aunque el libro contenga miles de columnas de formato. Se conservan los límites de contenido descomprimido del lector existente.

| Columna | Destino |
| --- | --- |
| A · PRODUCTO | Nombre para vincular o crear un artículo |
| B · Nvos precios distribuidor / C · PRECIO | El operador elige explícitamente una como costo de compra |
| D · EXISTENCIA | Saldo final opcional en la ubicación elegida |
| F · MENUDEO | Tarifa asignada por el operador a un tipo de cliente |
| G · M MAYOEREO | Tarifa de medio mayoreo asignada a un tipo de cliente |
| H · Precios Mayoreo | Tarifa de mayoreo asignada a un tipo de cliente |
| I · Precio ESPECIAL | Tarifa especial asignada a un tipo de cliente |

Se requieren cuatro tipos de cliente distintos. La tarifa especial usa la clave interna compatible `credit`, pero se muestra **Especial (I)** y no se asigna automáticamente a clientes de crédito. La columna de costo no elegida y E · TOTAL no se importan. Las filas que solo contienen totales se omiten. Las hojas de entradas y salidas históricas no generan movimientos.

Las fórmulas se leen por su resultado numérico guardado, sin ejecutar el motor de fórmulas ni acceder a enlaces externos. El operador debe recalcular y guardar el libro antes de cargarlo; la pantalla lo indica. Una fórmula sin resultado guardado o con error impide continuar. Esto representa una instantánea del libro y no certifica que el resultado guardado esté actualizado.

Los costos y tarifas deben ser positivos con máximo dos decimales; sus vacíos conservan valores existentes. Un artículo nuevo sin costo queda con costo sin configurar. Las cantidades admiten cero y hasta tres decimales; se rechazan negativos. No hay conversiones automáticas entre cajas y piezas.

## Existencias, autorización y consistencia

La importación de saldos está desactivada inicialmente. Activarla requiere elegir una ubicación activa de almacenamiento accesible al usuario y contar con `inventory.adjust` y la autorización operacional `inventory.quantities.change`. Se revalidan permisos y ubicación en la confirmación.

Cada saldo D no vacío sustituye el saldo físico de la referencia seleccionada en esa ubicación mediante `InventoryMovementService::count`. Los vacíos conservan existencias; cero es un conteo explícito. Los productos existentes deben controlar inventario por cantidad; se rechazan las modalidades de activos individuales e híbridos. Las altas conservan la revisión documental y el estado elegidos en el flujo existente.

La revisión muestra ubicación, cantidad anterior y saldo final. La confirmación compara la versión del saldo y su modalidad bajo bloqueo; un cambio obliga a revisar otra vez. Se mantienen los controles existentes de identidad de presentaciones, costos, tarifas y versión del borrador. Las altas, costos, precios y conteos se aplican dentro de la misma transacción; un conflicto revierte el conjunto. El UUID de confirmación permite recuperar el mismo resultado sin duplicar ajustes.

Los conteos usan las conciliaciones, auditoría y redistribución de inventario del servicio existente. Por ello, debe importarse una existencia física vigente, posterior a las operaciones ya registradas. El borrador conserva la opción de importar y la ubicación, además de las vinculaciones y tarifas; restaurarlo requiere revisar de nuevo antes de modificar saldos.

## Verificación

Pruebas en `PriceWorkbookImportTest`: formato anterior, selección B/C, tarifa especial, altas y reimportación sin duplicados, conteos finales y cero, vacíos, permisos, destino requerido, activos identificados, conflictos de stock y precios con rollback, fórmulas sin caché y recuperación del borrador. Pruebas de estado de interfaz en `tests/Browser/price-workbook.test.mjs`.

Estándares aplicados: TejuinoLabs core (integridad, transacciones, seguridad y testing), Laravel datos/seguridad y UI/testing, y workflow de nueva funcionalidad.

## Corrección del tiempo de confirmación local (2026-12-29)

Se reprodujo el error de 30 segundos con una copia temporal de MySQL local: catálogo de 335 productos, 334 presentaciones y 495 eventos; borrador de 79 artículos, 32 altas, 316 tarifas y 73 saldos. No se confirmó la importación en la base original. Las copias temporales se eliminaron después de medir.

El costo dominante era la redistribución de inventario: se reconstruía el catálogo y la disponibilidad para cada requerimiento pendiente, incluso si no podía aceptar la referencia modificada. La confirmación conserva las mismas reservas y prioridades, con estas optimizaciones:

- Filtra requerimientos por referencia, sustitución permitida y categoría, usando las condiciones necesarias de `ProductMatcherService::compatible`.
- Omite la búsqueda de nuevas asignaciones para productos inactivos o que no participan en inventario de eventos; conserva la conciliación y las alertas.
- Evalúa solamente la referencia modificada, conservando el contexto completo de efectos para la puntuación.
- Reutiliza el contexto de cálculo dentro de una referencia y ubicación mientras no cambian las reservas. Lo invalida después de cada asignación y lo reconstruye en la siguiente iteración. No se almacena entre solicitudes ni se cachean permisos.
- La confirmación HTTP autorizada tiene un presupuesto de 180 segundos si PHP establece un límite inferior positivo. No modifica `php.ini` ni reduce límites mayores o ilimitados. La pantalla informa que está procesando la importación.

Medición con PHP 8.5.10 y Xdebug en modo develop, usando las mismas selecciones sobre copias independientes de MySQL: la versión inicial seguía ejecutándose tras 168,9 segundos y 20.000 consultas, y se interrumpió sin obtener un tiempo final. La versión corregida completó la confirmación en **15,218 segundos**, 13.992 consultas y 8.616,65 ms acumulados de consultas. Es una medición CLI de ese volumen y equipo, no una garantía universal de latencia HTTP.

Verificación dirigida: 33 pruebas del importador y 39 de inventario/concurrencia; nuevas regresiones para evitar evaluar referencias y requerimientos ajenos, mantener sustituciones por categoría, requisitos genéricos, prioridades y actualización del contexto después de reservar. Pint, `git diff --check` y 12 aserciones de navegador del flujo de polvorín.

Limitación de la regresión ampliada: `InventorySupplyTest::test_web_inventory_needs_transfers_and_event_supply_render_with_original_shell` falla porque espera el texto “Preparación del evento” en una pantalla que ya cambió. Se reprodujo el mismo fallo cargando la versión original de `InventorySupplyService` desde HEAD. Esa prueba ajena al cambio se excluyó de las 39 aprobadas; no se modificó su expectativa.

Recuperación: si la pantalla mantiene un guardado pendiente, usar **Recuperar mismo guardado**, conservando el UUID y el plan revisado. Si la revisión venció o hay un conflicto de datos, recuperar el borrador y revisar de nuevo. Los reintentos mantienen la transacción y la idempotencia existentes.

Estándares adicionales aplicados: `workflows/PERFORMANCE_REVIEW.md` y `core/OPERATIONS.md` de TejuinoLabs; medición con volumen representativo, invalidación del contexto al escribir y pruebas de integridad.
