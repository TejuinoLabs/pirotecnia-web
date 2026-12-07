# Segunda iteración · espacio útil de Productos

2026-12-06 · EN_VALIDACION. Capturas del Blade real y assets de la aplicación con API simulada y 24 productos representativos, incluidos nombres largos, precios parciales/cero, datos pendientes e inventario no aplicable. La captura anterior conserva el bundle previo al cambio. Las imágenes de página completa pueden ser más altas que el viewport; las medidas se toman en el viewport inicial sin desplazar la página.

| Medida a 1280 × 800 | Antes | Después |
|---|---:|---:|
| Inicio de tabla | 1051 px | 276 px |
| Porcentaje del área útil después del encabezado global de 64 px | 134,1 % | 28,8 % |
| Filas completas visibles | 0 | 7 |
| Desbordamiento horizontal de tabla | Sí | No |

Zoom 100 %, texto base 16 px y densidad compacta. La prueba exige además inicio antes de 280 px absolutos, ocho columnas autorizadas más selección, buscador dominante y controles alineados. Las áreas táctiles se conservan: 44 px en compacta y 48 px en accesible. La barra superior de estado PASS pertenece al instrumento de prueba, no a la interfaz del producto.

- [Antes · 1280×800](antes-1280x800.png)
- [Después · 1280×800](despues-1280x800.png)
- [Tablet · 820×1180](tablet-820x1180.png)
- [Teléfono · 390×844](telefono-390x844.png)
- [Familias sin controles de Productos](familias-sin-controles-productos.png)

En teléfono, las pestañas conservan sus nombres completos en una franja horizontal; el listado inicia a 382 px y el escenario muestra seis filas completas. En tablet se conserva desplazamiento de tabla cuando hace falta. Los indicadores de catálogo y las acciones del listado no aparecen en otras secciones.

Reproducir desde la raíz: `npm run build`, `php tests/Browser/render-catalog-workspace.php` y `node tests/Browser/run-inventory-constraints.mjs '/private/tmp/psr-catalog-workspace.html?verify=1' 1280x800 /private/tmp/catalogo.png catalog-workspace-keyboard`. El render usa SQLite en memoria y el navegador no escribe datos de negocio. El escenario comprueba filtros/chips, paneles sin desplazamiento, densidad, encabezados fijos, columnas, texto al 200 %, conservación de desplazamiento y navegación. [Resultados completos](../M02-espacio-tabla.json).

La emulación no sustituye hardware real, Safari, lector de pantalla o aceptación humana. Las filas visibles varían con el contenido y las preferencias. No hubo migraciones ni cambios de datos de negocio en esta iteración.
