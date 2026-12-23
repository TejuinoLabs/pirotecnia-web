# POS móvil: auditoría y refactorización local

Fecha: 2026-12-20. Alcance: Blade, CSS y presentación Alpine del POS web. Se conservó el trabajo previo; Flutter no recibió cambios.

## Diagnóstico

La estructura original hacía competir encabezado, contexto, retención, opciones comerciales y promociones por una altura fija de viewport. El pie podía ocupar hasta 60% en celulares, mientras `.cart-scroll` tenía `min-height: 0` y solo recibía el sobrante. A 320 × 568 se reprodujo un área desplazable de **0 px**; a 390 × 844, 140 px. No era un problema de datos o del motor del carrito.

## Implementación

- Encabezado móvil compacto con identidad, conexión anunciada, campana y contador únicamente cuando corresponde. Accesibilidad, caja y consignaciones continúan accesibles en opciones; las alertas operativas siguen visibles.
- Barra de contexto que abre punto de venta, tarifa y acceso al cliente. Los selectores conservan valor, efectos, validaciones, permisos y acciones originales.
- Productos inmediatamente después del encabezado del carrito. Unidades y partidas se distinguen explícitamente. Modalidad y retención activa se resumen sin sus formularios permanentes.
- Opciones de venta, descuentos generales, retención, promociones y desglose en diálogos nativos. Promoción activa conserva una acción compacta visible. Se usan títulos, cierre, Escape y restauración del foco; `showDialog` cierra el diálogo anterior para evitar apilarlos.
- Filas con nombre completo, presentación, precio unitario, importe neto y señal de descuento tomados del resumen existente. Precio pendiente continúa destacado. Menú contextual para presentación, precio, cantidad y eliminación.
- La captura manual llama a **`setCardQuantity` existente**; aumentar, disminuir, editar y quitar mantienen sus métodos originales. No se introdujo otra validación de cantidades ni cálculo monetario.
- Pie con total y acción originales; el desglose completo se consulta aparte en móvil. Se conserva la expresión de bloqueo, recuperación pendiente y etiquetas de crédito/consignación/cobro.
- Navegación conserva búsqueda, filtros, cliente, código, carrito y posiciones de scroll sin llamar al catálogo. Escritorio e iPad horizontal mantienen ambos paneles.
- Pantallas cortas y texto ampliado permiten desplazamiento exterior, además del listado, para que los controles sigan alcanzables. Las cantidades monetarias grandes se reacomodan. Se respetan temas, contraste, modo XL, reducción de movimiento y safe areas; no se deshabilitó el zoom.

### Reutilización y decisiones

`pos-mobile-ui.js` contiene solo navegación y presentación. Traslada **los mismos nodos** de los controles a slots de diálogos en móvil y los devuelve a sus anclas en escritorio usando `Alpine.mutateDom`. No clona formularios, identificadores, estado ni carrito; la prueba verifica identidad de nodos al cambiar resolución. Las anclas y posiciones viven en un `WeakMap` y se liberan con el ciclo de vida del POS.

Se reutiliza **`watchPosViewport`** y su limpieza de eventos; no se agregó otro observador del teclado ni listeners de viewport. Cantidades, stock, promociones, descuentos, consignaciones, persistencia, permisos e idempotencia permanecen en sus implementaciones actuales.

Se aplicaron los estándares TejuinoLabs `core/ACCESSIBILITY.md`, `stacks/laravel/UI_AND_TESTING.md` (estado único, semántica accesible y pruebas aisladas), las instrucciones del proyecto y la skill `laravel-ui-auditor`.

## Archivos

- `resources/views/panel/cashier/index.blade.php`: organización responsive, filas y resumen.
- `resources/views/panel/cashier/partials/mobile-options.blade.php`: diálogos de presentación.
- `resources/views/panel/cashier/consignments.blade.php`: ubicación responsive del acceso existente.
- `resources/css/cashier-pos.css`: espacio flexible para productos, navegación, controles, reflow y diálogos.
- `resources/js/pos-mobile-ui.js`: traslado de nodos, navegación y adaptación del editor de cantidad existente.
- `resources/js/cashier-pos.js`: conexión con el ciclo de vida/viewport y transición de diálogos.
- `tests/Browser/pos-mobile-connected.test.mjs`: aceptación conectada con datos sintéticos.

## Verificación

**60 combinaciones** de las 10 resoluciones y carritos de 0, 1, 2, 5, 20 y 50 partidas, con nombres y presentaciones largos, cantidades de 123 y precios altos. Sin desbordamiento horizontal de la página, listado de altura cero, último producto inaccesible ni solapamiento entre el listado y checkout. Cero excepciones JavaScript.

| Resolución | Distribución | Altura desplazable observada | Resultado |
|---|---|---|---|
| 320 × 568 | Catálogo / carrito | 194–221 px | Pasó |
| 375 × 667 | Catálogo / carrito | 311–320 px | Pasó |
| 360 × 800 | Catálogo / carrito | 444–453 px | Pasó |
| 390 × 844 | Catálogo / carrito | 497–497 px | Pasó |
| 430 × 932 | Catálogo / carrito | 585–585 px | Pasó |
| 412 × 915 | Catálogo / carrito | 568–568 px | Pasó |
| 768 × 1024 | Catálogo / carrito | 677–677 px | Pasó |
| 1024 × 768 | Dos paneles | 218–218 px | Pasó |
| 1366 × 768 | Dos paneles | 218–218 px | Pasó |
| 1920 × 1080 | Dos paneles | 520–520 px | Pasó |

El objetivo de 60% es orientativo: no se fijó una altura porcentual para forzarlo. Por ejemplo, a 390 × 844 el listado dispone de aproximadamente 497 px; en la pantalla más pequeña se priorizan controles táctiles y legibilidad (212 px frente a los 0 px originales).

Interacciones comprobadas: cantidad válida e inválida, contexto con valores actuales, Escape y foco, diálogos sin apilar, controles originales después de redimensionar, conservación de búsqueda/filtros/cliente/código/carrito y scroll, cuatro modalidades, recuperación pendiente, bloqueo por precio pendiente, señal de descuento, resumen promocional, texto al 200%, tamaño XL, cantidades y cobro alcanzables, viewport reducido con campo enfocado y estados offline/online.

La promoción activa se representa con una cotización congelada **solo para verificar su presentación**, sin atribuirle validación comercial. Los carritos voluminosos son muestras de interfaz que no se envían a confirmar. Se desactivó la retención durante esas muestras para no persistir productos inventados.

- **PHPUnit:** 40 pruebas / 469 aserciones aprobadas (`PosScopedAccessTest`, `PosMixedCheckoutTest`, `PosDraftTest`), SQLite en memoria.
- **Node:** 44 pruebas aprobadas de layout, viewport, descuentos, consignaciones, operaciones, borradores, arranque y escaneo del carrito.
- **Vite:** build aprobado en directorio temporal. Persiste la advertencia de tamaño del bundle principal, presente antes de este trabajo.
- `node --check` y comprobación de espacios de los archivos modificados aprobados.

El runner conectado usa una fixture nueva de `seed-hybrid-consignments.php`, SQLite y almacenamiento privados en `/private/tmp`, sesión y CSRF reales, servidor loopback y Chrome headless. Su manifiesto se pasa como argumento y nunca se incorpora a las evidencias. Debe ejecutarse con un servidor exclusivo en 8804 y con el manifiesto/symlink de build apuntando al build temporal actual; reiniciar ese servidor después de cambiar el symlink evita usar la caché de rutas del build anterior. Se espera la actualización efectiva del viewport y un frame antes de medir.

## Evidencias

- [Antes, 320 × 568](evidencia-2026-12-20/antes-320x568.png)
- [Después, 320 × 568](evidencia-2026-12-20/despues-320x568.png)
- [Después, 390 × 844](evidencia-2026-12-20/despues-390x844.png)
- [Tablet vertical](evidencia-2026-12-20/despues-768x1024.png)
- [Tablet horizontal, dos paneles](evidencia-2026-12-20/despues-1024x768.png)
- [Texto 200%, importe y cobro alcanzables](evidencia-2026-12-20/texto-200-320x568.png)
- [Mediciones e interacciones](evidencia-2026-12-20/resultados.json)

## Límites y conservación

Chrome emula las resoluciones; no sustituye la aceptación en Safari/iPhone físico, safe areas de hardware, teclado nativo ni lector de pantalla real. El teclado se comprobó mediante foco, reducción del viewport y pruebas del adaptador VisualViewport, sin afirmar una prueba física de iOS.

No se ejecutaron migraciones sobre bases del negocio, ni se modificaron modelos, controladores, endpoints, contratos API o Flutter. La comparación SHA-256 contra el inventario previo confirmó que los únicos archivos preexistentes modificados por esta tarea son las cuatro vistas/estilos/controlador Alpine indicados. Se agregaron el módulo visual, el partial, el runner y esta documentación. Los cambios previos quedaron conservados. No se crearon commits ni se publicó o modificó producción.
