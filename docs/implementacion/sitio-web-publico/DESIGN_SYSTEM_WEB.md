# Sistema visual del sitio público

> Actualización del administrador, 2026-12-08: [CMS, segunda iteración](CMS_ITERACION_2.md). El sitio ahora lee una revisión publicada independiente del borrador; aprobación y publicación son acciones distintas. Los resultados fechados el 2026-12-07 corresponden a la primera iteración.

Fecha: 2026-12-07. Estado: EN_VALIDACION; estilos y plantilla implementados, aceptación visual pendiente de capturas finales.

## Identidad y alcance

La base de identidad existente está en `resources/css/app.css`. El sitio conserva la marca y las siguientes referencias:

| Token | Valor | Uso público |
| --- | --- | --- |
| Azul institucional | `#25387F` | Identidad y superficies de apoyo. |
| Magenta | `#E40D81` | Acento, llamadas principales y detalles. |
| Oro | `#F4A203` | Luz y contraste decorativo, sin semáforos de disponibilidad. |
| Azul nocturno | Escala existente, referencia `#0D1736` | Base cinematográfica. |
| Blanco | `#FFFFFF` | Texto/superficies de lectura con contraste. |

Los tokens no autorizan utilizar cualquier combinación de color como texto pequeño. El contraste se verifica sobre la combinación final; un color de marca puede reservarse a decoración o usar una variante legible para texto. No depender del color para estado/error/selección.

Se comprobó por cálculo que blanco sobre magenta `#E40D81` queda en aproximadamente 4.49:1, justo debajo de 4.5:1 para texto normal. La acción primaria usa la variante institucional `#C20B6E` (hover `#9F095A`), conservando `#E40D81` como acento/arte. Texto secundario `#546078` sobre papel `#FAF9F6` alcanza aproximadamente 6.00:1; ceja `#9F095A`, 7.50:1. Son comprobaciones de esas combinaciones, no una certificación integral de accesibilidad.

## Composición editorial

Hero claro, con un solo mensaje principal y una acción institucional. Sin indicadores inventados ni tarjetas de panel dentro de la portada. Contenido organizado en bandas, columnas amplias y divisiones sutiles; se reducen tarjetas, sombras, bordes y contenedores anidados. Títulos con Georgia y texto con pila nativa del sistema, sin fuentes remotas; escala fluida, longitud de línea limitada y espaciado que cambia con el ancho real.

Una portada sin fotografía autorizada usa luz/gradientes/elementos abstractos originales; no representa una imagen de un evento real. Cuando se cargue un medio autorizado, el texto mantiene una capa de contraste y no depende de la composición de la fotografía. No se incluyen fotos generadas o de stock presentadas como trabajo propio.

La galería usa imágenes con texto alternativo y categorías, srcset/sizes y dimensiones explícitas; el mismo contrato se reutiliza en portada y eventos. Las miniaturas conservan proporción con height:auto/object-fit:contain, evitando alturas excesivas por estiramiento de rejilla. El medio de portada utiliza encuadre decorativo cover; debe revisarse el resultado de cada imagen oficial al publicarla. Los videos se reproducen con controles, sin sonido automático; movimiento reducido evita animación innecesaria. La portada no debe descargar un video pesado para poder leer el titular o navegar.

## Componentes

- Encabezado editorial compacto y navegación de siete destinos; menú móvil con nombre accesible, estado expandido, cierre y foco previsibles.
- Enlace para saltar al contenido, foco visible y destinos anclados que no quedan bajo el encabezado.
- CTA institucional sin checkout ni garantía de reserva.
- Galería responsive con proporciones definidas, tamaño de carga adecuado y estado vacío veraz.
- Preguntas frecuentes con estructura semántica y manejo nativo de teclado cuando corresponda.
- Contacto y footer que solo muestran campos confirmados y enlaces reales.
- Formulario editorial del panel dentro del sistema existente, separado visualmente del sitio público. Tabla editorial con conversión móvil a tarjetas desactivada para evitar contraste heredado incorrecto; región horizontal accesible y campos adaptativos. Las acciones se mantienen en flujo normal para no tapar el primer campo al desplazarse.

## Aislamiento de estilos

`resources/css/public-site.css` y `resources/js/public-site.js` son entradas específicas del sitio. No se cambian los estilos de Catálogo, Inventario, POS ni navegación del panel para obtener la apariencia institucional. Se evita cargar `app.js` completo en la portada. Los estilos públicos se circunscriben a la página/componentes públicos y se compilan con Vite existente; no hay Bootstrap, fuentes remotas ni bibliotecas de iconos necesarias para navegar.

El menú móvil usa details/summary y funciona sin JavaScript. La mejora progresiva permite cerrar con Escape/clic exterior y volver al summary; la FAQ también usa details/summary. La galería solo muestra filtros cuando JavaScript está disponible; sin JS todos los registros publicados siguen visibles. Las anclas antiguas `#paquetes`, `#jugueteria` y `#cta-final` se remiten a eventos/contacto sin conservar el contenido de muestra.

## Responsive y accesibilidad

Diseño fluido, sin anchos mínimos que fuercen desplazamiento horizontal. Controles táctiles de al menos 44 px cuando corresponda. Imágenes y videos no superan su contenedor; textos largos/zoom deben provocar redistribución, no recorte. Un solo `h1`; niveles de encabezado coherentes. Imágenes decorativas con alt vacío y contenido informativo con descripción real. Respeto a `prefers-reduced-motion` y foco claramente perceptible.

Se verificó en Chrome a 390×844 (iPhone de referencia), 412×915 (Android de referencia), 768×1024 y 1024×768 (iPad de referencia), 1280×800 escritorio, además de reflow a 320 px y movimiento reducido. Zoom real y lector de pantalla siguen pendientes. Son tamaños de emulación; no equivalen a dispositivos físicos ni a pruebas de Safari/VoiceOver. Los resultados, fallos corregidos y capturas se registran en PRUEBAS.


## Administrador editorial — iteración 2

Se reutilizan tokens del ERP mediante `website-admin.css`, limitado a `.website-workspace`. Navegación interna lateral desde 1200px; debajo se usa un menú vertical desplegable, con grupos Contenido/Configuración. Las filas de registros conservan `data-mobile-cards=off`. La barra inferior fija se alinea mediante la geometría del área del formulario; no tapa la navegación lateral. Se reserva espacio según su altura y se desplaza el foco por encima de ella. Los errores se muestran junto a cada control y mediante resumen navegable; los campos obligatorios al aprobar se identifican usando las mismas reglas del servicio. No se exige completar esos campos para guardar borradores. Los errores y cambios pendientes se indican en la sección activa.

El diálogo de salida ofrece guardar y continuar, seguir editando o descartar explícitamente. No se persisten evidencias en localStorage/sessionStorage. El cambio de orientación conserva los valores capturados. La aprobación, publicación y retiro no dependen de ocultar/deshabilitar botones: se validan en el servidor. Capturas y alcance visual en PRUEBAS.
