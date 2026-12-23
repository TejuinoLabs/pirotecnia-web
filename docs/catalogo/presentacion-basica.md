# Presentación básica desde el listado

En **Productos → Filtros → Presentaciones** se puede elegir **Sin presentaciones registradas** o **Con presentaciones registradas**. Una presentación inactiva también cuenta como registrada. El filtro se combina con búsqueda, estado y paginación; no depende del permiso de precios.

Los administradores con `products.manage` ven **Crear presentación pza** junto al nombre de cada producto sin presentaciones, incluso si ocultan la columna Presentaciones. La acción crea una sola presentación sobre la referencia física original, sin crear otro producto, existencias, movimientos ni tarifas por tipo de cliente. Conserva los importes históricos de venta y costo, el estado activo y las restricciones del artículo. No confirma equivalencias físicas automáticamente.

La unidad queda en `pza`. Se admiten unidades vacías y las variantes de pieza `pz`, `pza`, `pieza` y `piezas`, sin distinguir mayúsculas ni espacios externos. Las demás unidades requieren revisión desde el detalle; no se convierten kg, cajas ni paquetes en piezas automáticamente. Se reutiliza el SKU original; si falta, se recupera o genera mediante la operación existente de identificación.

La creación usa la transacción de inventario, bloqueo del producto, UUID e idempotencia persistida. Si otro usuario ya agregó una presentación, no crea otra ni modifica la existente. Ante una respuesta incierta, **Reintentar presentación pza** conserva la misma operación. Un conflicto revierte todos sus cambios, incluida la normalización de unidad y cualquier SKU generado.

Endpoint autenticado: `POST /api/products/admin-table/{product}/basic-presentation` y su equivalente de sesión web bajo `/inventory/operations`, con `request_id` UUID. El listado acepta `presentation_state=missing|registered`.

Verificación: `BasicProductPresentationTest.php`, pruebas Node de `product-catalog-table.test.mjs` y fixture de navegador `tests/Browser/basic-product-presentation.html` con API simulada. Las pruebas PHP usan SQLite en memoria; no se aplica ninguna migración ni se modifica el catálogo real.
