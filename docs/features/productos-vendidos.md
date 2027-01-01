# Productos vendidos

Acceso: **Comercial → Productos vendidos**, o botón **Productos vendidos** dentro de Ventas. Ruta privada: `/panel/sales/products`.

## Uso

El resumen muestra las referencias vendidas, su nombre actual del catálogo, SKU, cantidad equivalente, número de ventas distintas, primera/última fecha e importe de partidas. Permite ordenar por más vendidos, menos vendidos con ventas, mayor importe, frecuencia de ventas o nombre. El estado activo actual del producto no elimina su historial de ventas.

Filtros: fechas inclusivas desde/hasta, nombre actual o histórico, SKU, referencia exacta, punto de venta y método de pago. El selector de método reutiliza las reglas del [listado de ventas](filtro-metodo-pago-ventas.md), incluyendo componentes positivos de pagos combinados. Sin fechas se consulta todo el historial registrado. **Detalle de partidas** muestra fecha, folio de venta, presentación, cantidad original, cantidad equivalente y acceso a la nota. **Ver partidas** aplica el producto seleccionado sin perder los otros filtros.

Los resúmenes abarcan todas las páginas. Las listas se paginan en 30 filas, con desempate estable por ID. Los productos sin ventas no se incluyen en «Menos vendidos», porque este reporte responde a qué productos sí se vendieron.

## Fuentes y cálculo

- Se incluyen únicamente ventas `completed` de `sales` y sus partidas de `operational_sale_items` cuya `sale_revision` coincide con `sales.edit_revision`. Las versiones anteriores de una venta corregida, borradores, cancelaciones y registros `legacy` sin una finalización verificable no se suman.
- No se infieren ventas desde preparaciones de eventos, cotizaciones, carritos ni entregas comerciales en consignación. La fuente del reporte es el mismo dominio de ventas finalizadas con partidas registradas; no reconstruye información histórica ausente.
- Cantidad equivalente: `quantity × presentation_units`, usando la equivalencia guardada en la partida y nunca la configuración actual de la presentación. El detalle conserva la cantidad y etiqueta originales.
- Cada referencia física se informa por separado. No se consolidan automáticamente variantes independientes del catálogo ni se convierten kilos, piezas o equivalencias entre referencias distintas. No se ofrece una suma global de cantidades de productos heterogéneos.
- Importe de partidas: suma de los subtotales guardados, antes de descuentos, impuestos y envío. Es un dato de las partidas, no el ingreso neto ni el dinero recibido. Una selección por método incluye las partidas completas de las ventas en que participó ese método.
- Los nombres visibles se leen del catálogo actual y se cargan en lote; las búsquedas incluyen también los nombres registrados al vender. Las notas y las partidas históricas no se reescriben.

La consulta usa agregaciones SQL, joins sobre identidades únicas y conteo de ventas distintas. La relación a presentaciones usa su referencia física única y no multiplica filas. Cantidades e importes se convierten en SQL a milésimas/centavos enteros, sin cálculos monetarios PHP en coma flotante. No hay consultas por cada producto del resultado.

## Permisos y compatibilidad

Se reutiliza `sales.view`. Los usuarios con autorización por sucursal solo reciben ventas y puntos de venta permitidos por `PosAccess`; el mismo límite se aplica al resumen y al detalle. Las respuestas son privadas y `no-store`. Las entradas se validan y el orden se resuelve mediante una lista permitida; no se interpolan columnas de orden recibidas del navegador.

No se modifican ventas, cobros, productos, inventario ni permisos. No requiere migraciones ni dependencias. La ruta devuelve HTML o JSON según `Accept`, manteniendo intactos los contratos de los endpoints anteriores. El filtro de método de pago existente se reutiliza, sin duplicar su lógica.

## Validación

Se aplicaron los estándares TejuinoLabs de arquitectura incremental, datos, seguridad, accesibilidad y pruebas Laravel. La regresión cubre correcciones de venta, canceladas/borradores, equivalencias históricas, decimales, nombres actuales, referencias independientes, filtros compuestos, resumen de todas las páginas, permisos y ámbito de sucursal. También se verifica el SQL agrupado en MySQL estricto mediante un esquema local desechable.

Resultados: 13 pruebas funcionales / 193 aserciones correctas para el reporte y el listado de ventas; 1 integración MySQL estricta / 8 aserciones correctas sobre una base local desechable. Se verificaron vistas HTML pobladas y vacías, JSON, revisión vigente, decimales y ámbitos por sucursal. Pint y `git diff --check` correctos. Compilación Vite local correcta; conserva el aviso de tamaño del paquete principal existente. No se despliega a producción ni se generan commits sin solicitud del usuario.
