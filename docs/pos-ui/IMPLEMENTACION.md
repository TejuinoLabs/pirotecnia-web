# Refactorización UI/UX del punto de venta

2026-12-20. Alcance exclusivo de presentación. Referencia: [documento completo](REQUERIMIENTOS.md).

## Diagnóstico inicial

Se inspeccionó el POS existente y se capturó su render real antes de editar. El documento adjunto no incluía una nueva imagen independiente del POS; se utilizó el estado vivo del repositorio como referencia verificable. La aplicación usa Laravel 12.53.0, Livewire 4.2.1, Blade, Alpine 3, Tailwind 4 y Vite 7; no se incorporaron dependencias.

La cabecera ya estaba cerca del objetivo de altura (55.2 px); el problema principal era la acumulación de filas: cuentas de unos 90.5 px, protección del carrito, caja, contexto y configuración. Las tarjetas con varias presentaciones agrandaban toda su fila. El carrito reservaba altura para retención, modalidad, descuentos y formulario promocional, dejando muy pocas partidas completas a la vista. Había reglas responsive que competían entre sí y trasladaban incluso el desglose a un diálogo.

Las cifras iniciales se midieron sobre los cambios locales existentes, incluidos los de continuidad P0; no sobre HEAD. No se restauró ni descartó ese trabajo.

## Decisiones implementadas

- Cabecera de 53 px en densidad normal, con punto seleccionado, conexión, estado de respaldo, caja, solicitudes, accesibilidad y opciones. En móvil se abrevian controles conservando nombres accesibles, punto seleccionado y diálogo de contexto. Los problemas que requieren intervención conservan mensajes visibles; no se limita el error a un punto de color.
- Pestañas de 164 px de ancho y 58 px de alto; barra total de unos 68.6 px con separación. Número, alias cuando existe, unidades sin ceros sobrantes y total. Se omiten el alias vacío y el estado OPEN repetitivo; los estados especiales siguen presentes. La cuenta activa tiene marca, borde y fondo, además de color.
- Orden visual estable por número de cuenta, sin mutar `accountRows`, su paginación ni su sincronización. Alt+1…9 y Alt+flechas siguen ese orden visual y delegan la selección a `selectAccount`; los demás atajos siguen el manejador existente. La pestaña activa permanece visible sin reordenar el servidor.
- Dos columnas en horizontal desde 960 px, con proporción 70/30 en escritorio grande y alrededor de 2/3–1/3 en laptop. Catálogo y partidas tienen scroll propio. En vertical/móvil se reutiliza la navegación entre catálogo y carrito y su total permanente.
- Los controles originales de ubicación y tarifa se reubican, no se clonan. Retención, reparto mixto y descuentos se mueven al diálogo existente de venta. La modalidad y la tarifa siguen junto a la cuenta. Una entrega vinculada en consignación mantiene una advertencia visible y acceso a revisar la entrega.
- Búsqueda de 48 px, escáner y filtros en la misma región. No se cambió la búsqueda, su debounce ni sus endpoints. Se comprobó que girar/redimensionar no consulta el catálogo por ese cambio visual.
- Sin contenedor ni texto repetido de fotografía ausente. Las imágenes disponibles vuelven a mostrarse en un área amplia sobre el nombre (corrección posterior a la primera iteración); la prueba incluye una imagen SVG sintética en un `<img>`, no una fotografía de producción. Los nombres conservan dos líneas, título completo e información bajo demanda. Las advertencias comerciales siguen visibles; sin control de stock se representa con indicador accesible y detalle.
- Cada tarjeta muestra la presentación seleccionada y su importe entero; `+N` abre las otras presentaciones con los mismos selectores existentes. Esta decisión evita comprimir tres precios en tarjetas de unos 200 px o hacer crecer toda la fila por un producto con cinco variantes. Al elegir una adicional se cierra el desplegable y el foco pasa al control seleccionado. El menú calcula espacio dentro del catálogo y abre arriba cuando corresponde, con scroll interno.
- Importes con `white-space: nowrap`, números tabulares y separación del texto del botón de cobro. Las cantidades se formatean solo al mostrar: 2.000 → 2 y 2.500 → 2.5. No se escriben valores reformateados al modelo ni al servidor.
- Carrito con encabezado, configuración compacta, lista flexible y pie propio. Partidas con nombre/presentación, precio unitario, importe, controles de 44 px y menú contextual común a escritorio/móvil. El menú utiliza las acciones existentes de cantidad, presentación, precio, información y eliminación; enlaza a los descuentos de la venta y organización de cuentas cuando están autorizados. No se inventó una operación nueva de descuento individual.
- Última incorporación destacada temporalmente y acción para localizarla, sin desplazar automáticamente el carrito mientras se edita otra partida. Se respeta reducción de movimiento.
- Promoción y descuento bajo demanda. Los beneficios aplicados permanecen identificados y se pueden administrar. El formulario conserva su identidad DOM, Enter, autorización y método de aplicación. Quitar código usa el mismo método de aplicación, sin recalcular descuentos en una implementación nueva.
- Total y cobro reservan espacio físico separado. Subtotal/descuento se muestran en el pie cuando hay descuento; el desglose completo, incluido cero, sigue disponible en el diálogo. Se preservan etiquetas de crédito, consignación y recuperación. Un importe parcial se identifica como tal.

## Límite técnico respetado

La comparación SHA-256 contra la instantánea inicial verificó únicamente cambios en vistas del POS, CSS, `pos-mobile-ui.js`, `pos-layout.js` y pruebas. No cambiaron servicios PHP, controladores, rutas, permisos, migraciones, contratos, cálculos, stock, promociones, consignaciones, cobros, idempotencia, persistencia ni cola de sincronización. Los nuevos métodos JS son de formato, orden visual, navegación, foco y geometría. Las acciones comerciales llaman a los métodos ya existentes.

Las preferencias siguen usando el mecanismo y claves existentes. Los grupos de controles conservan sus nodos y bindings mediante `Alpine.mutateDom`; no hay un segundo carrito ni formularios comerciales nuevos. Se retiró el bloque responsive anterior sustituido por reglas coherentes; se conservaron estilos específicos del escáner, identificación, diálogos y comprobantes. No se añadieron `!important` de layout; permanecen las excepciones existentes de impresión/ocultamiento/reducción de movimiento.

## Pruebas

- **137 pruebas Node aprobadas**, incluidas las regresiones de cuentas, carrito, escáner, borradores, promociones/descuentos, HTTP, recuperación, viewport y los nuevos auxiliares visuales.
- **125 pruebas PHP / 1,255 aserciones aprobadas**: continuidad, cuentas, acceso, resolución de precios/inventario, tarifas por cliente, notas, cobros mixtos, captura de catálogo, borradores y consignación. SQLite temporal; no se ejecutaron pruebas contra la base habitual.
- Chrome real en modo headless contra Laravel/Blade/Alpine con autenticación y CSRF normales y base sintética aislada: once resoluciones, carritos de 0/1/5/20 partidas, menú y edición de cantidad, presentación adicional y foco, descuento, promoción UX10 aplicada por el motor real, cuatro modalidades, cambio entre cuentas, identidad de controles después de girar, texto ampliado, error visible y precio pendiente. Se abrió/cerró el diálogo del escáner, sin cámara física.
- Barras con **4, 10 y 20 cuentas** creadas en el fixture: 58 px de alto, cuenta activa visible y totales de una línea. Alt+2 y Alt+B probados mediante eventos de teclado de Chrome.
- Se comprueban importes de $0.50 a $100000.00 completos, sin salto de línea ni recorte, ausencia de overflow horizontal, posición separada de total y cobro y altura útil del carrito. Se incluyen productos de una, tres y cinco presentaciones y nombre extenso.
- `npm run build` aprobado; se actualizaron los assets locales en `public/build`. Advertencia de Vite: bundle principal superior a 500 kB; no se añadieron paquetes. La copia previa de assets locales se conservó temporalmente en `/private/tmp/psr-pos-ux-public-build-before`.
- Sintaxis JS y Pint del nuevo fixture PHP verificados. `git diff --check` sin errores.

Los fallos intermedios de las primeras iteraciones no se cuentan como aprobaciones. Entre ellos, la primera simulación intentaba enfocar el buscador antes de hacer visible su panel; se corrigió el test para esperar al DOM visible. La revisión automática de permisos para un lanzamiento de Chrome agotó su plazo; el único reintento permitido se autorizó y la prueba pudo completarse.

## Medidas y capturas

[Resultados por resolución](VALIDACION.md), [datos antes](evidencia/antes/medidas.json), [datos después](evidencia/despues/medidas.json), [estados](evidencia/states/estados.json), [cuentas y teclado](evidencia/accounts/cuentas.json).

Comparaciones principales:

- Escritorio: [antes](evidencia/antes/1920x1080-catalog.png) / [después](evidencia/despues/1920x1080-catalog.png).
- Laptop: [antes](evidencia/antes/1366x768-cart.png) / [después](evidencia/despues/1366x768-cart.png).
- Tablet horizontal: [antes](evidencia/antes/1024x768-catalog.png) / [después](evidencia/despues/1024x768-catalog.png).
- Móvil: [antes](evidencia/antes/390x844-cart.png) / [después](evidencia/despues/390x844-cart.png).

## Estándares y límites

Aplicados TejuinoLabs CORE-GOV-001/003 (solución incremental y reutilización), CORE-AI-001/002/003 (alcance y preservación), CORE-A11Y-001/002/003 (teclado, nombres, foco, tamaños y reflow), LAR-UI-001/002 y LAR-TEST-001. Se utilizó la skill `laravel-ui-auditor`; el rediseño amplio está autorizado expresamente por el documento del usuario.

No se validó una iPad física, Safari real, VoiceOver ni una cámara física. El teclado virtual se simuló variando el viewport enfocado; no equivale al teclado de iOS. Los atajos se enviaron por CDP, sin teclado externo físico. A texto grande y alturas muy reducidas se permite reflow/desplazamiento del contenedor para no recortar controles; no se promete mostrar todo simultáneamente en esas condiciones.

La muestra de 20 partidas a 1366×768 y 1024×768 muestra cuatro completas, y las restantes se consultan por scroll independiente. La meta de cinco a ocho se cumple en mayores alturas y varias resoluciones móviles, sin reducir objetivos táctiles. No se presenta esa meta como cumplida en todos los viewports.

No hubo commits, push, despliegue ni acceso a producción. Flutter permanece sin cambios. [Archivos de esta tarea](ARCHIVOS.md).

## Corrección posterior: fotografías visibles

El rediseño inicial redujo las fotografías a miniaturas de 44 px, lo que les quitaba visibilidad. Se restauró una región de imagen sobre el nombre, de 120 px de alto en densidad normal, escalada con las preferencias visuales existentes y `object-fit: contain`. El modo lista conserva una miniatura de 64 px y la búsqueda con teclado reduce su altura para dejar resultados visibles. No se modificaron referencias, archivos de imagen, permisos de medios ni datos del catálogo.

`pos-ui-photos.test.mjs` verificó carga efectiva, dimensiones, imagen completa y ausencia de desbordamiento en 1366×768, 1024×768 y 390×844. Las referencias sin imagen no crean un contenedor de fotografía vacío. Build local aprobado. [Captura corregida](evidencia/fotos/1366-fotos.png), [mediciones](evidencia/fotos/fotos.json). Las tablas generales anteriores corresponden a la primera iteración; las tarjetas con fotografías son más altas tras esta corrección.
