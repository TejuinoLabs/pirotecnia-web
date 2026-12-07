# Evidencia de Inventario compacto

2026-12-07 · EN_VALIDACION. Blade y assets reales con SQLite en memoria; consulta de existencias/API simulada con estados representativos, sin escrituras en la base del negocio. La captura anterior usa las plantillas y el bundle previos congelados antes de modificar la interfaz. Los conteos de las imágenes son datos sintéticos y no indicadores del negocio.

| Medida a 1280 × 800, zoom 100 %, densidad compacta | Antes | Después |
|---|---:|---:|
| Inicio de tabla, px desde la parte superior | 1424 | 231 |
| Filas completas visibles | 0 | 8 |
| Columnas principales, incluida acción | 16 | 7 |
| Desbordamiento horizontal de tabla | Sí | No |

Las cantidades secundarias anteriores se mantienen en Ver; no se eliminan de la consulta. Los doce indicadores siguen en Resumen. La captura anterior tiene una fila conectada a la base aislada; el escenario nuevo presenta 24 productos ficticios para comprobar paginación y variantes de estado. La comparación de espacio mide la estructura del encabezado/controles, no diferencias en cantidades de negocio.

## Pruebas

- Suite PHP completa: **488 pruebas / 5024 aserciones**, aprobada. Incluye los cuatro nuevos casos de estructura sin cálculo global, Resumen, almacén restringido y separación de lectura/operación/auditoría. Se conservan los casos de paginación completa de críticos, precisión fraccionaria y los servicios de dominio existentes.
- Node: **55 pruebas**, aprobadas. Se añaden comprobaciones de representación de cantidades y registro sin inferir información ausente.
- Chrome, Existencias: **29 aserciones** en 1280×800 y **26** por viewport en 768×1024, 1024×768 y 390×844; más Tab/Enter/Escape nativos, devolución de foco y cambio de orientación. Búsqueda, chips, consulta atrasada durante debounce, error/reintento y bloqueo de acciones obsoletas; filtros, servidor paginado, densidad accesible y texto al 200 %.
- Chrome, otras superficies: Resumen y las cuatro páginas operativas con sus detalles; perfil de solo lectura y almacén limitado. El instrumento rechaza cualquier método de escritura: consultar y cambiar la presentación no modifica inventario.
- Catálogo: escenario completo de herramientas, filtros, tabla y teclado para detectar efectos de los cambios compartidos; sin cambios de sus servicios.
- Build Vite y Pint aprobados; `git diff --check` sin incidencias. Vite conserva el aviso de tamaño del bundle de aplicación (~518 kB); no se añade una dependencia.

La tabla inicia a 231 px también en tablet. A 768×1024 se observan 12 filas completas y a 1024×768, 8. En teléfono 390×844 inicia a 312 px y cambia a fichas sin desplazamiento horizontal. La cantidad de filas varía con texto, fotografía, escala y preferencias. La prueba al 200 % adapta encabezado/controles y utiliza fichas cuando el ancho de lectura lo requiere. Ninguna de estas medidas certifica Safari o hardware físico.

[Resultados estructurados](resultados.json).

## Capturas

- [Antes · escritorio](antes-1280x800.png)
- [Después · escritorio](despues-1280x800.png)
- [Tablet vertical](tablet-768x1024.png)
- [Tablet horizontal](tablet-1024x768.png)
- [Teléfono](telefono-390x844.png)
- [Resumen](resumen.png)
- [Movimientos y Kardex](kardex.png)
- [Necesidades](necesidades.png)
- [Transferencias](transferencias.png)
- [Auditoría](auditoria.png)
- [Solo lectura](solo-lectura.png)
- [Almacén restringido](almacen-restringido.png)

Las anotaciones PASS pertenecen al instrumento, no al producto. Las capturas de página completa pueden exceder el alto inicial del viewport. Menú lateral y encabezado mantienen la identidad institucional; las operaciones de fila permanecen horizontales y el detalle no depende de ver JSON o quince columnas simultáneamente.

## Reproducción

Desde la raíz web:

```sh
npm run build
php tests/Browser/render-inventory-panel.php
node tests/Browser/run-inventory-constraints.mjs /tmp/inventory-rendered-panel.html 1280x800 /private/tmp/inventario.png inventory-workspace
php tests/Browser/render-inventory-panel.php '/panel/inventories?view=summary'
node tests/Browser/run-inventory-constraints.mjs /tmp/inventory-rendered-panel.html 1280x800 /private/tmp/resumen.png
php tests/Browser/render-inventory-panel.php /inventory/kardex
php tests/Browser/render-inventory-panel.php /inventory/needs
php tests/Browser/render-inventory-panel.php /inventory/transfers
php tests/Browser/render-inventory-panel.php /inventory/audit
php tests/Browser/render-inventory-panel.php /panel/inventories reader
php tests/Browser/render-inventory-panel.php /panel/inventories scoped
php -d memory_limit=512M vendor/bin/phpunit
node --test tests/Browser/*.test.mjs
```

El render escribe el mismo archivo temporal en cada ejecución; ejecutar Chrome después de cada render para revisar esa superficie. Para tablet/teléfono cambiar el viewport del comando de Chrome. Se usa un perfil temporal del navegador que se elimina al terminar. Pendientes: aceptación operativa, lector de pantalla y Safari/iPad/teléfono físicos; no se ejecutó una conciliación o transferencia real para producir esta evidencia.
