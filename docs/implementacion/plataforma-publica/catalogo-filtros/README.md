# Landing y catálogo: accesos, paginación y filtros

Fecha: 2026-12-11. Implementado sobre el sitio y el catálogo existentes.

## Cambios funcionales

- WhatsApp y teléfono institucional aparecen en la portada, sin esperar al pie de página. Se respeta la proyección publicada del CMS: no se muestra un contacto retirado.
- Encabezado con accesos al Catálogo y Mi cuenta; menú móvil con solicitud de evento, fechas y cuenta. Bajo la portada hay accesos destacados a productos, eventos, disponibilidad y seguimiento. El catálogo solo se ofrece cuando está habilitado.
- La paginación utiliza una vista Blade propia con Anterior, indicador de página y Siguiente. Las flechas tienen tamaño explícito, área táctil de 44 px y estados deshabilitados; no dependen de las clases Tailwind de la paginación predeterminada, ausentes del bundle público. Avanzar devuelve al encabezado del listado y mantiene el carrito.
- Filtros dentro de un panel que se desliza desde la derecha. Diálogo nativo con nombre accesible, foco contenido, cierre por botón/Escape/fondo, restauración del foco y bloqueo del desplazamiento del fondo.
- Precio público desde/hasta y «Tipo de producto», que reutiliza las familias reales sin mostrar esa denominación administrativa. Los nombres alternativos se conservan bajo «Otros nombres». Aplicación conjunta, contador, chips eliminables y limpieza.
- El buscador conserva filtros aplicados. Filtrar, paginar y regresar conservan el carrito y la captura de contacto en memoria; no activan su persistencia automática.

## Reglas y arquitectura

`PublicCatalogService::catalog()` valida importes decimales exactos y convierte a centavos con `Fixed::parse`. El rango se aplica mediante una subconsulta SQL antes de paginar, únicamente a presentaciones activas y referencias vendibles con precio del tipo público vigente y moneda MXN. No se leen ni sustituyen precios de otros tipos ni el precio base heredado. El catálogo filtrado muestra las presentaciones que cumplen el rango, evitando anunciar un precio fuera del filtro. Los precios pendientes permanecen visibles sin rango; con un rango quedan excluidos. Cero explícito sigue siendo un precio válido.

No se modifica ningún precio, presentación, familia, existencia, permiso o dato histórico. Se mantienen las consultas agrupadas y las fuentes canónicas. El panel utiliza el mismo ciclo AJAX que ya preservaba el carrito; no se añade un estado paralelo de filtros. La URL conserva búsqueda, filtros y página.

```mermaid
flowchart LR
    Abrir[Abrir Filtros] --> Capturar[Precio y tipo de producto]
    Capturar --> Validar{Rango válido}
    Validar -->|No| Corregir[Conservar panel y señalar máximo]
    Validar -->|Sí| Consultar[Consulta pública SQL y paginación]
    Consultar --> Actualizar[Actualizar listado y chips]
    Actualizar --> Carrito[Carrito y datos conservados]
```

## Criterios y verificación

- Accesos y contacto disponibles desde la portada, no exclusivamente en el footer.
- Botones de paginación compactos y utilizables con teclado/tacto.
- Precio máximo menor que mínimo rechazado en cliente y servidor.
- Precio público exclusivo; cero, ausencia y presentaciones inactivas cubiertos por regresión.
- Panel derecho adaptativo en escritorio, iPad vertical/horizontal y teléfono; cierre restaura foco.
- Filtrar por tipo y precio mantiene el carrito; un envío real de prueba crea una solicitud sin venta ni movimientos.
- Navegación real entre dos páginas de 27 productos sintéticos conserva la selección.

PHP: **79 pruebas / 919 aserciones** aprobadas (Website, PublicCatalogRequestTest y PanelNavigationTest). Chrome: recorrido de tienda en cuatro tamaños, 21 capturas; paginación en cuatro tamaños, cuatro capturas; landing en cinco tamaños, teclado y reflow a 320 px. Se inspeccionan capturas; no son pruebas en dispositivos físicos. Build, Pint, Blade, comprobación JS y diff aprobados.

La suite usa SQLite desechable, nunca la base operativa. Los helpers existentes admiten `PSR_FIXTURE_DB` para aislar esta ejecución; la suite de tienda permite elegir URL y carpeta de evidencia. `PSR_CHECK_PAGINATION_ONLY=1` verifica el recorrido con más de 24 productos tras ejecutar `seed-catalog-pagination.php` en la misma base sintética. No hay migraciones ni despliegue asociados a este ajuste de interfaz.
