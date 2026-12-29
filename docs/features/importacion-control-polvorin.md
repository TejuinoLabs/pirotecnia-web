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
