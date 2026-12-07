# Administración del catálogo · evidencia visual

2026-12-06 · EN_VALIDACION. Datos ficticios en Chrome local; comparación de la estructura anterior capturada con el módulo original y sus colores institucionales, seguida de las secciones nuevas. Los registros de prueba son representativos, no datos de clientes. El módulo anterior mostraba todas las responsabilidades y bloques de revisión repetidos en un diálogo con desplazamiento. Ahora cada sección tiene su tabla o herramienta y crea un formulario solo al elegir una acción.

| Estado | Escenario | Evidencia |
|---|---|---|
| Antes | Modal general · 1440×1000 | [Escritorio](antes-modal-escritorio.png) |
| Antes | Modal general · 390×844 | [Teléfono](antes-modal-telefono.png) |
| Después | Familias · 1440×1000 | [Tabla de familias](despues-familias-escritorio.png) |
| Después | Familias · 390×844 | [Tabla móvil](despues-familias-telefono.png) |
| Después | Términos · 1180×820 | [Bandeja con estados](despues-bandeja-terminos.png) |
| Después | Familia · 390×844 | [Diálogo con chips](despues-editar-familia.png) |
| Después | Revisión · 820×1180 | [Un formulario](despues-revisar-termino.png) |
| Después | Transferencias · 1440×1000 | [CSV previsualizado](despues-transferencias.png) |
| Integración | Blade real · 1440×1000 | [Aplicación](aplicacion-escritorio.png) |
| Integración | Blade real · 390×844 | [Aplicación móvil](aplicacion-telefono.png) |

Los escenarios nuevos comprueban 34 aserciones: selección/página/filtro conservados, chips, protección ante cierre accidental, destinos revisados manualmente, filtros de estado, plantilla independiente, archivo conservado, previsualización y errores. Tab/Escape/restauración de foco se verifican con eventos nativos de Chrome en el diálogo. La integración del Blade real comprueba además diez aserciones por tamaño. Se revisa contención al 200 % del tamaño de texto en el módulo.

Reproducir: `npm run build`; `node tests/Browser/run-inventory-constraints.mjs ./product-search-admin.html 390x844 /private/tmp/familias.png`. Para el diálogo: `./product-search-admin.html?view=family-editor` y el quinto argumento `catalog-admin-keyboard`. Otras vistas: `view=terms`, `view=review`, `view=transfer`. Para la aplicación: `php tests/Browser/render-catalog-administration.php`, seguido del runner con `/private/tmp/psr-catalog-administration-rendered.html`.

Las API de navegador están simuladas. PHP usa SQLite aislado; la prueba local del esquema usa MySQL con respaldo y consulta posterior de solo lectura. La emulación no equivale a dispositivo físico, Safari o lector de pantalla. Los importadores especializados de productos y precios mantienen sus páginas originales enlazadas desde la sección Transferencias.
