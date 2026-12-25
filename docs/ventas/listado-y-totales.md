# Listado de ventas: rango y total

En `/panel/sales`, los filtros Desde y Hasta se aplican a `sales.date` (fecha de la venta), incluyendo ambos extremos. Se permite usar solo uno de los límites. Sin fechas se consulta todo el historial; los registros anteriores sin fecha no coinciden con un rango. Un rango invertido o una fecha inválida se rechazan con 422.

El total en MXN suma `sales.total` únicamente de ventas `completed`, después de descuentos e impuestos ya registrados. No representa efectivo recibido. Borradores, canceladas y registros `legacy` no se consideran ventas finalizadas. El número de registros sí incluye todos los estados que coincidan con los filtros.

Las tarjetas y el listado comparten los filtros por fecha, cliente y estado. Los totales cubren todas las páginas; Filtrar reinicia a la primera página. Limpiar filtros restaura todo el historial. Durante carga/error no se presenta un total anterior como resultado vigente.

## Contrato compatible

`GET /inventory/operations/sales` y `GET /api/sales` conservan los campos de paginación existentes y agregan:

- `date_from`, `date_to`: parámetros opcionales `Y-m-d`.
- `metrics.records`: cantidad de registros filtrados.
- `metrics.completed`: cantidad de ventas finalizadas filtradas.
- `metrics.drafts`: cantidad de borradores filtrados.
- `metrics.total_cents`: suma de ventas finalizadas en centavos, calculada en SQL sobre los importes decimales y entregada como entero.

Se conserva el permiso `sales.view`. No hay migraciones ni cambios a ventas, cobros o inventario. Desplegar PHP, Blade y assets Vite juntos.

## Verificación

`SalesListingTest` cubre rango inclusivo y con un solo extremo, filtros combinados, total de más de una página, estados excluidos, decimales, resultado vacío, validación y permisos. Las pruebas se ejecutan en SQLite en memoria, sin datos operativos.
