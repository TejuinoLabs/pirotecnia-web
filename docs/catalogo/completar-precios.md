# Completar precios por presentación y tipo de cliente

Desde **Catálogo → Presentaciones y precios** (`/settings/product-price-matrix`), el administrador puede buscar productos por nombre o SKU y elegir un estado:

- **Todos los productos:** muestra los productos con presentaciones activas.
- **Sin precio (vacíos):** al menos una presentación no tiene precio configurado para el tipo elegido, o para alguno de los tipos si se selecciona **Todos**.
- **Precios en cero:** encuentra importes registrados como cero, separados de los vacíos.
- **Por completar (vacíos o cero):** reúne ambos casos.

Pulsar **Buscar** aplica los filtros. Los resultados siempre muestran todas las presentaciones activas del producto; no se recorta la matriz a las celdas que coincidieron. Seleccionar **Todos** en tipo de cliente permite completar sus tarifas juntas. Los productos sin presentaciones activas se completan primero desde su ficha.

Capturar los importes positivos en MXN y pulsar **Guardar precios del producto** para guardar solo ese producto. Las capturas de otros productos permanecen sin guardar. El botón general **Guardar cambios** conserva la captura conjunta e importación CSV existentes. Se admite un máximo de 200 combinaciones por operación; para conjuntos mayores, utilizar la ficha de precios del producto.

Al terminar la captura y confirmar el guardado, la consulta se actualiza; un producto completamente configurado deja de aparecer entre los pendientes. Si todavía hay capturas sin guardar en otros productos, la actualización se difiere para conservarlas. Si se completa el último resultado de una página, la navegación vuelve a la última página disponible.

El guardado conserva autorización, auditoría, detección de cambios concurrentes e idempotencia existentes. Ante una respuesta sin confirmar, **Recuperar mismo guardado** reintenta la operación original. El filtro no modifica tarifas, presentaciones, tipos de cliente ni ventas anteriores. No requiere migraciones nuevas.

El contrato de consulta agrega `price_status=all|missing|zero|incomplete`. `missing=1` se mantiene compatible y conserva la distinción entre vacío y cero. La proyección de matriz (`matrix=1`) pagina productos completos; la proyección anterior sigue paginando combinaciones.
