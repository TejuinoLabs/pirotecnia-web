# Eliminar un producto desde su detalle

Los usuarios con `products.manage` pueden seleccionar **Eliminar producto** desde el detalle del catálogo, la ficha de edición o el detalle anterior. Se solicita confirmación antes de enviar la operación. En edición, el aviso también informa si se descartarán cambios sin guardar.

Se reutiliza la eliminación lógica existente: `active=false`. Se conservan la identidad del producto, sus presentaciones, tarifas, comprobantes y movimientos. El producto puede seguir apareciendo al consultar todos los estados o los inactivos; la acción no elimina definitivamente registros históricos.

Los permisos se comprueban nuevamente en el servidor y las entregas pendientes de devolución mantienen el bloqueo existente. Los errores se muestran en el detalle o en la ficha sin descartar la captura. La eliminación desde edición se bloquea durante una carga, guardado pendiente o creación de un producto nuevo.

Al confirmar la eliminación desde el detalle, se actualizan la tabla y los contadores; desde edición se vuelve al catálogo. Las pruebas cubren confirmación y cancelación, protección de captura, permisos, devolución pendiente, reintento y conservación de presentaciones y precios. No requiere nuevas migraciones.
