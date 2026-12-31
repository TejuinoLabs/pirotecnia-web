# Organizar cuentas y nombres de productos en el carrito

## Dividir y unir desde el carrito

El encabezado del carrito incorpora **Dividir cuenta** y **Unir cuentas** cuando las cuentas múltiples están habilitadas y el usuario tiene el permiso correspondiente. Ambas acciones reutilizan el diálogo y el servicio existentes de reorganización; abren directamente la operación solicitada. No hace falta entrar primero a las opciones de cuenta.

- **Dividir:** seleccionar cantidades y elegir una cuenta nueva o existente como destino. Las unidades restantes permanecen en origen. Se puede repetir el proceso para separar una cuenta en varias.
- **Unir:** la cuenta actual es el primer origen; pueden seleccionarse otros orígenes y un destino existente o nuevo. La vista previa muestra el resultado antes de confirmar.

Se mantienen la autorización por cuenta, el punto de venta común, las revisiones, la distribución existente de descuentos, las reglas de precios y promociones, el envío y la idempotencia de `PosAccountTransferService`. Las cuentas bloqueadas para cobro o finalizadas no exponen estas acciones. Una reorganización cuya respuesta es incierta conserva su solicitud original para recuperarla; abrir otra acción no la reemplaza. La selección no confirma ventas ni modifica existencias.

El diálogo explica cómo crear varias cuentas o reunir varios orígenes. Se elimina el botón redundante dentro del propio diálogo que reiniciaba las selecciones. Si falla la consulta de cuentas, se muestra el error y se conserva el carrito.

## Nombres vigentes del catálogo

El editor de productos agrupados guarda el nombre público en `catalog_name`, mientras que la referencia física puede conservar su nombre anterior en `name`. El catálogo del POS ya mostraba el nombre público; la proyección del borrador recuperaba el nombre físico y sustituía el mostrado en el carrito. Además, al incrementar una partida ya existente, la combinación de datos del cliente priorizaba su nombre antiguo.

La proyección de cuentas abiertas resuelve en una consulta por lote los principales del catálogo y usa `catalog_name` o su nombre visible como respaldo. Cada presentación conserva su producto físico, unidad, identificación, cantidad y precio. Al agregar nuevamente una referencia, el cliente actualiza el nombre visible y conserva sus valores negociados, notas y cantidad acumulada.

`captured_name` conserva el texto original. Los nombres de cuentas finalizadas, canceladas, fusionadas o con un cobro pendiente no se reemplazan con cambios posteriores del catálogo. Tampoco se reescriben comprobantes o ventas históricas. La corrección no renombra registros físicos, no ejecuta migraciones y no cambia contratos API.

## Verificación

- `PosAccountsTest`: división de una cuenta en tres, posterior unión con reintento idempotente y conservación de importes, historial, existencias y ausencia de cobros. Renombrado mediante el editor real, nombres de principales con referencias físicas independientes y conservación del comprobante ya finalizado.
- `pos-accounts.test.mjs`: accesos directos, permisos, recuperación de reorganizaciones inciertas y actualización del nombre sin perder precio manual ni notas.
- `pos-cart-account-actions.html`: encabezado y diálogo reales con datos sintéticos; botones táctiles, selección, permisos y estados bloqueados.
- Regresión de selección de partidas, escáner y arranque del POS; Pint, compilación Vite y `git diff --check`.

Se aplican los estándares TejuinoLabs de cambios incrementales, accesibilidad, autorización, integridad de inventario y pruebas de operaciones críticas. Se conserva la arquitectura de cuentas existente y la separación entre nombre del catálogo y trazabilidad histórica.

## Consistencia del catálogo público y su carrito (2026-12-30)

Se reprodujeron dos causas adicionales: las tarjetas públicas mostraban `catalog_name`, pero la resolución del carrito de cuenta y sus cotizaciones usaba `display_name` del producto físico; además, el carrito del navegador priorizaba el nombre almacenado al agregar nuevamente una presentación renombrada.

La resolución pública ahora usa el nombre comercial vigente del principal, con el mismo respaldo que las tarjetas. Al agregar una presentación se actualiza únicamente su etiqueta, conservando cantidad acumulada y precio de la selección. Los nombres de selecciones locales se concilian también al cargar las tarjetas o cambiar la página de resultados. Las selecciones fuera de esa página se conservan; su nombre se actualiza cuando se carga la tarjeta correspondiente o se recupera el carrito de cuenta desde el servidor.

En borradores de revisión de solicitudes, agregar nuevamente desde una tarjeta también actualiza el nombre de esa partida. Abrir un comprobante o una solicitud histórica no reescribe sus datos capturados. No se renombraron productos físicos, modificaron existencias ni ejecutaron migraciones sobre datos operativos.

Verificación adicional:

- La regresión de `PublicCatalogRequestTest` falla antes del cambio con «Artículo autorizado» frente al nombre comercial esperado, y pasa después. Comprueba un segundo renombrado, cantidades, precio y ausencia de movimientos o cuentas POS.
- Las regresiones JavaScript reproducen el nombre obsoleto almacenado, su actualización al agregar y al cargar el catálogo, y la edición de una solicitud sin cambiar su precio.
- `public-cart-e2e.mjs` verifica en Chrome un carrito invitado con nombre anterior, recuperación al iniciar sesión, sincronización entre contextos independientes, reconexión y tres tamaños de pantalla, usando SQLite sintético y sin efectos en ventas o existencias operativas.
- La prueba contextual de solicitudes ahora configura explícitamente su nombre comercial junto al nombre físico; ambos son campos diferentes y el catálogo es la fuente del nombre visible.
