# Generar un SKU desde Productos

En el listado de **Productos**, los registros sin SKU muestran **Generar SKU** junto a su nombre. La acción requiere `products.manage`, guarda el código con un clic y actualiza la tabla sin abrir la ficha. Los productos que ya tienen un SKU conservan su código.

Se reutiliza el generador existente de referencias numéricas de diez dígitos, conservando ceros iniciales. Antes de asignar un código nuevo se revisa si la misma referencia física ya tiene SKU en su presentación o metadatos históricos; en ese caso se recupera ese identificador para el producto. Las referencias incompatibles o utilizadas por otro artículo exigen revisión y no se reemplazan.

Solo se completan identificadores vacíos del producto y de su misma referencia física. No se crean productos ni presentaciones, no se modifican códigos de barras o QR y no se asigna el mismo SKU a las otras presentaciones del catálogo. Se conservan precios, existencias, estado de activación e historial.

La operación usa transacción, bloqueo de la fila, idempotencia y auditoría. **Reintentar SKU** conserva el UUID cuando la respuesta es incierta. Si otro administrador asignó el código mientras tanto, se devuelve el código existente. Si el producto estaba seleccionado para una acción masiva, se retira de esa selección y se informa que debe seleccionarse nuevamente con su versión actualizada.

Contrato: `POST /products/admin-table/{product}/sku`, con `request_id` UUID; disponible bajo los prefijos API y web operativa existentes. Devuelve `data.id`, `data.sku` y `data.assigned`. Rechaza referencias secundarias del catálogo, registros inexistentes, falta de permisos y metadatos incompatibles. No requiere migraciones nuevas.
