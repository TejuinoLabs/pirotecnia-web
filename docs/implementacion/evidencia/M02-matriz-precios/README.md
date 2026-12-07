# Evidencia visual · matriz de precios M02

2026-12-06 · EN_VALIDACION. Chrome local con tamaños emulados; no dispositivos físicos ni Safari. Blade real, estilos compilados y JavaScript de la aplicación con API simulada y registros ficticios. Incluye captura pendiente, precio en cero, unidades no verificadas y foco visible. La barra de guardado permanece adherida al borde inferior visible durante el desplazamiento; en capturas completas puede aparecer sobre una parte intermedia del documento.

Cada escenario ejecuta 25 aserciones, rotación y Tab nativo. Se comprueban texto al 200 %, objetivos en contenedor de accesibilidad, cambios conservados, validación, respuesta perdida, reintento idéntico y CSV. [Resultados completos](../M02-matriz-editable.json).

| Escenario | Tamaño CSS | Captura |
|---|---|---|
| Computadora | 1440 × 1000 | [Escritorio](escritorio-1440x1000.png) |
| iPad vertical | 820 × 1180 | [Vertical](ipad-vertical-820x1180.png) |
| iPad horizontal | 1180 × 820 | [Horizontal](ipad-horizontal-1180x820.png) |
| Teléfono | 390 × 844 | [Teléfono](telefono-390x844.png) |

Reproducir desde la raíz: `php tests/Browser/render-product-authoring.php`, `npm run build` y `node tests/Browser/run-inventory-constraints.mjs ./price-matrix.html 820x1180 /private/tmp/matriz.png price-grid-orientation`. El renderizador usa SQLite en memoria; el navegador no escribe datos del negocio. Chrome requiere permisos del sistema para iniciarse.
