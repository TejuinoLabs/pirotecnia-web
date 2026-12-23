# Seleccionar una partida y escribir su cantidad

Cambio local del POS web, 22 de diciembre de 2026.

## Comportamiento

- Un tap en el nombre o fondo de una partida del carrito la selecciona. Una sola partida queda resaltada con fondo suave y borde lateral; no se usa checkbox.
- El foco pasa directamente al campo de cantidad y selecciona su contenido. Escribir `12` reemplaza la cantidad anterior por doce unidades comerciales de esa presentación; no suma doce ni modifica otras partidas.
- El campo usa teclado numérico en móvil y permite edición nativa. El foco ocurre dentro del gesto del tap para permitir que el navegador móvil abra el teclado. No se capturan dígitos globalmente ni se interfieren búsquedas, precios o diálogos.
- Se conservan los controles −/＋ y el menú de opciones. El nombre también es un botón accesible por teclado, con estado `aria-pressed`; la cantidad tiene nombre accesible e indicador de foco.
- La cantidad se aplica mientras se escribe mediante `setCardQuantity`, con las validaciones y el guardado habituales. Se mantienen enteros de 0 a 999999: cero retira la partida, como en el editor existente. Vaciar temporalmente el campo no borra el producto; al perder foco restaura la última cantidad aplicada. Las cantidades inválidas muestran el error habitual y no modifican el carrito.
- Si aumentar requiere resolver precio o existencia, se usa el flujo de resolución existente. No se omiten bloqueos por cobro, cuenta, conflicto, recuperación o diálogo de precio.
- La selección es visual y local: se limpia al cambiar de cuenta o retirar la partida. No se agrega al contrato del servidor.

## Identidad de las partidas

La edición respeta `line_uuid` al consultar la cantidad, agregar unidades, abrir resolución y aplicar el resultado. Dos partidas de la misma presentación pueden conservar precios/notas diferentes; editar la segunda no modifica la primera. El cálculo de existencia de una resolución excluye solo la partida editada y sigue contando las demás.

## Verificación

- 51 pruebas JavaScript dirigidas aprobadas (8 nuevas de selección, cantidades, identidad y validaciones; resto de cuentas, recuperación y presentación).
- 57 pruebas PHP / 505 aserciones aprobadas: `PosAccountsTest`, `PosDraftTest`, `CashierResolutionTest`, usando la base aislada de pruebas.
- Chrome con sesión y CSRF reales sobre SQLite ficticio: taps de ratón y táctiles, escritura nativa de `12` y `3` sobre partidas diferentes, selección única, ausencia de checkbox y ausencia de desbordamiento en 1440, 390 y 320 px.
- Cantidades confirmadas mediante lectura del servidor y conservadas tras recargar y abrir la misma cuenta. La selección visual no se restaura como dato de la cuenta.
- Evidencia temporal: `/private/tmp/psr-pos-cart-selection/results.json` y capturas `selection-1440.png`, `selection-390.png`, `selection-320.png`.
- `npm run build` aprobado, con el aviso existente de bundle mayor a 500 kB. `git diff --check` aprobado.

Estándares TejuinoLabs aplicados: cambios incrementales, un dueño para el estado compartido, autorización y validación existentes, identidad estable de partidas, preservación de datos y regresión de operaciones POS. Sin dependencias, migraciones, cambios de permisos, commits o despliegue. La prueba móvil usa Chrome con emulación táctil; no constituye ensayo en Safari/iPhone físico.
