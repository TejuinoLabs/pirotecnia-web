# Punto de venta: rediseño web y Flutter

Implementación local del 5 de diciembre de 2026. Ruta web: `/cashier`; aplicación existente: `/pos`. Este documento describe el resultado actual y complementa los documentos anteriores de presentaciones, resolución de precios e impresión.

## Diagnóstico

La pantalla anterior reutilizaba demasiados controles administrativos dentro del área de venta. El encabezado, formularios del cliente y barra inferior reducían el espacio del catálogo. Las presentaciones y tarifas competían visualmente; el carrito y el cobro compartían demasiadas acciones. La accesibilidad existente ampliaba componentes, pero necesitaba una distribución que mantuviera alcanzables catálogo, carrito, modales y comprobantes con texto grande.

Se conservaron los endpoints de cajero, catálogo canónico de presentaciones, permisos de ubicación, precios, inventario, consignaciones, conciliación, cancelaciones, auditoría e idempotencia. No se reconstruyeron las operaciones comerciales.

## Resultado

- Terminal con identidad San Rafael, punto de venta, usuario, accesibilidad de una pulsación, pantalla completa y menú secundario. El usuario aparece en el menú cuando el espacio del encabezado es reducido.
- Catálogo y carrito con desplazamiento independiente; distribución aproximada 70/30 en escritorio y tablet horizontal. En pantallas pequeñas se alterna catálogo/carrito manteniendo visible el importe acumulado.
- Búsqueda mientras se escribe, limpieza, códigos mediante lector de teclado, grupos comerciales y categorías. Se preservan paginación, protección frente a respuestas atrasadas e imágenes diferidas.
- Fotografía o placeholder, nombre, botones de presentaciones físicas, precio destacado y tarifas separadas. Cantidades y advertencias conservan sus reglas existentes.
- Preferencias por usuario: Estándar, Accesible y XL; texto, imágenes, tarjetas, botones, columnas adaptadas, tema claro/oscuro y alto contraste. Persisten con la clave existente `pos.accessibility.{usuario}`. El modo estándar es el valor inicial para usuarios sin preferencia guardada.
- Los ajustes visuales no consultan el catálogo, alteran el carrito ni reinician el borrador. Se aplican también a diálogos, cliente, errores, cobro, historial y comprobantes.
- Cliente en un panel secundario opcional. Si no se captura nombre, se envía `Venta al público`; las validaciones obligatorias del servidor siguen vigentes.
- Cobro independiente en efectivo: importe, recibido, pago exacto, sugerencias, faltante y cambio. Una respuesta perdida conserva el mismo cuerpo y UUID para recuperar el comprobante.
- Comprobante con recibido/cambio cuando estén disponibles, PDF existente, impresión, nueva venta e historial. Los comprobantes antiguos siguen siendo compatibles.

No se añadió una caja ficticia ni favoritos: no existían como capacidades del POS y no eran necesarios para este cambio.

## Arquitectura y archivos

### Laravel

| Archivo | Responsabilidad |
|---|---|
| `resources/views/panel/cashier/index.blade.php` | Terminal, catálogo, carrito, cliente, ajustes, cobro y comprobante usando una sola vista |
| `resources/css/cashier-pos.css` | Variables visuales, presets, temas, distribución adaptable, enfoque, reducción de movimiento e impresión; estilos limitados al POS |
| `resources/js/pos-preferences.js` | Normalización centralizada de preferencias locales |
| `resources/js/cashier-pos.js` | Estado de presentación, categorías, preferencias, enfoque de diálogos y cobro sobre el flujo existente |
| `app/Services/Products/ProductPresentationCatalog.php` | Categorías y búsqueda por categoría sobre el catálogo canónico |
| `app/Services/Cashier/CashierService.php` | Compatibilidad del catálogo anterior y validación autoritativa de efectivo/cambio |
| `tests/Feature/Authorization/CashierResolutionTest.php` | Efectivo insuficiente, cambio, repetición idempotente y categorías |
| `tests/Feature/Authorization/AuthorizationTest.php` | Contrato de la nueva raíz del terminal y conservación del panel |
| `tests/Feature/Events/EventCancellationTest.php` | Fecha fija dentro de la semana para evitar un fallo dependiente del día al ejecutar la suite |
| `tests/Browser/cashier-accessibility.html` | Blade real y runtime Livewire/Alpine instalado, con API simulada y datos ficticios |
| `tests/Browser/run-inventory-constraints.mjs` | Runner Chrome existente, ampliado con comprobación opcional Tab/Escape/enfoque |
| `tests/Browser/verify-pos-layouts.mjs` | Matriz reproducible de siete tamaños y tres modos |

### Flutter, repositorio hermano

- `lib/features/pos/pos_model.dart`: preferencias compatibles, categorías y efectivo opcional dentro de la captura idempotente existente.
- `lib/features/pos/pos_screen.dart`: terminal adaptable, temas, presets, presentaciones, panel del cliente y pago accesible.
- `test/features/pos/pos_redesign_test.dart`: persistencia aislada por usuario y efectivo/reintento inmutable.
- `test/features/pos/pos_test.dart`, `pos_resolution_test.dart` y tres goldens: adaptación y regresiones del POS completo.

No se añadieron dependencias ni migraciones. El efectivo se conserva dentro del JSON del comprobante existente.

## Contrato de efectivo

`POST /api/cashier/sales` admite `cash_received_cents` como entero positivo opcional. El servidor calcula el total con sus propios precios, comprueba la cotización y rechaza efectivo insuficiente antes de guardar la venta. El comprobante incluye `cash_received_cents` y `change_cents` cuando el cliente los envía.

La opción es compatible con clientes anteriores. El efectivo y UUID forman parte de la solicitud congelada; un reintento no modifica el importe ni crea un cobro adicional. La salida del diálogo se bloquea durante una operación incierta hasta recuperar su resultado.

Los productos sin precio permiten asignación temporal, guardado autorizado o precio pendiente. El precio pendiente impide confirmar, no preparar el carrito. Un producto con precio y sin control de stock se agrega directamente; una falta real de inventario controlado conserva la advertencia y conciliación existentes. Crear presentaciones ordinarias activas no exige marcar manualmente revisión documental; las restricciones de otros flujos permanecen en sus servicios.

## Verificación

- PHP 8.5: **368 pruebas, 3701 aserciones**, suite completa. Se ejecutó PHPUnit directamente con `memory_limit=512M`; el valor local de 128 MB resulta insuficiente para toda la suite.
- Flutter: **207 pruebas** de la suite completa; incluye 79 casos del POS y sus capturas de referencia. Análisis del módulo y sus pruebas sin incidencias.
- Compilación Vite de producción y seis pruebas de búsqueda en JavaScript.
- Matriz Chrome: 1920×1080, 1440×900, 1366×768, 1194×834, 1024×768, 834×1194 y 390×844; Estándar, Accesible y XL. 137 aserciones por ejecución horizontal y 136 por ejecución vertical/móvil.
- Navegador: presentaciones, cantidades, productos sin precio/stock, búsqueda, preferencias, contraste, etiquetas, foco inicial, precio pendiente, PDF simulado, cobro, cambio y recuperación de solicitud inmutable.
- Texto del navegador al 200 % sin desbordamiento horizontal del terminal; áreas del catálogo desplazables. Flutter prueba escalado del sistema hasta 3.2, además de los presets.
- Eventos de teclado enviados por Chrome: Tab al botón Limpiar; apertura de ajustes; Escape y restauración del enfoque.
- Compilaciones locales: APK Android debug e iOS Simulator arm64, sin firma de distribución.

Las capturas usan datos ficticios y el runtime real de la interfaz. Las pruebas de servicios usan la base aislada de pruebas. No se modificaron existencias ni ventas reales.

## Evidencia y límites

El paquete de evidencia incluye tres capturas web anteriores, 21 posteriores, vistas adicionales de cobro/carrito/resolución y comparaciones de goldens Flutter. Abrir `index.html` tras descomprimirlo.

Las verificaciones son automatizadas en Chrome headless y widgets Flutter. No se probó hardware físico, lector comercial, VoiceOver ni TalkBack. Las etiquetas, controles nativos y manejo del enfoque preparan esos recorridos, pero la validación con tecnologías asistivas y usuarios con debilidad visual debe realizarse en los equipos de operación. El zoom comprobado es ampliación de texto al 200 %, no una sesión manual de zoom en Safari. No hubo prueba de carga con miles de productos ni despliegue de producción.

## Reproducción y despliegue

Web:

```sh
php -d memory_limit=512M vendor/bin/phpunit
npm ci --include=dev
npm run build
node --test tests/Browser/live-search.test.mjs
node tests/Browser/verify-pos-layouts.mjs
node tests/Browser/run-inventory-constraints.mjs './cashier-accessibility.html?mode=xl&theme=light&contrast' 390x844 /tmp/pos-keyboard.png keyboard
```

Desplegar conjuntamente PHP, Blade y **todo `public/build` con su manifiesto**; no basta publicar el código fuente JavaScript. En este proyecto los assets compilados están ignorados por Git. Después ejecutar `php artisan view:clear` y `php artisan view:cache`, y actualizar cualquier caché de aplicación/CDN que entregue los assets anteriores. Si la plataforma usa workers persistentes, reiniciarlos mediante su proceso habitual. Verificar `/cashier` con un usuario autorizado, ubicación y una venta de prueba controlada. No se requiere migración por este rediseño.

Flutter: usar el SDK fijado en `.fvm/flutter_sdk`; ejecutar `flutter test` y `flutter analyze lib/features/pos test/features/pos`. Generar y distribuir las versiones firmadas mediante el proceso existente. El APK debug y la compilación del simulador son evidencias locales, no paquetes para publicar en tiendas.

## Ajuste del buscador con teclado de iPad — 5 de diciembre de 2026

El terminal se ajusta al alto y desplazamiento del `VisualViewport`: el teclado de Safari puede reducir el área visible sin reducir la ventana de diseño. `resources/js/pos-viewport.js` observa esos cambios, foco y orientación, y elimina sus escuchas al salir del POS. El zoom por gesto no se interpreta como apertura del teclado.

El buscador permanece fuera del desplazamiento de resultados. El texto actual también se muestra debajo del campo, para poder leerlo aunque el cursor desplace horizontalmente una búsqueda larga. **Limpiar** mantiene el foco y **Listo** permite ocultar el teclado. Mientras se escribe con el teclado abierto se ocultan temporalmente el encabezado y los filtros secundarios y se compactan las imágenes, conservando los controles de productos y el carrito. El diálogo de efectivo también queda dentro del área visible cuando se escribe en él.

Validación específica: 12 pruebas JavaScript; pruebas del Blade real con Alpine/Livewire en iPad horizontal 1194×834 (Estándar), iPad vertical 834×1194 (XL), tablet 1024×768 (Accesible), móvil 390×844 y escritorio 1440×900. Las pruebas simulan reducción/desplazamiento del viewport, scroll, conservación del texto, limpieza, foco, carrito y cobro. Se comprobó también la vista compilada y la separación del diseño administrativo. No se validó un teclado físico de iPad ni Safari en un dispositivo real.

Para desplegar este ajuste se necesitan la vista Blade y los nuevos assets: ejecutar `npm run build` y publicar **todo `public/build` con su manifiesto**, junto con `resources/views/panel/cashier/index.blade.php`. Limpiar/recompilar vistas conforme al proceso habitual. No requiere migraciones ni una actualización de Flutter.
