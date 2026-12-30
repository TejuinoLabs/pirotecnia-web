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
