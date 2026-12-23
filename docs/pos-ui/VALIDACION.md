# Medición de aprovechamiento del espacio

Los conteos corresponden a tarjetas/partidas **completamente visibles**, no a elementos parcialmente cortados. Un cero inicial no significa ausencia de productos: la configuración superior o el pie dejaban solo una fracción visible.

Se utilizó la misma muestra comercial sintética: 20 referencias, precios de $0.50 a $100000.00, una imagen de prueba y productos con distinta cantidad de presentaciones. Las cuentas de prueba pueden crecer entre ejecuciones; su número no aumenta la altura de la barra. El nombre largo se prueba además en la matriz de estados. Las capturas se obtuvieron del componente real, no de un mock de diseño.

| Resolución | Productos completos antes → después | Partidas completas antes → después | Cabecera + cuentas / altura |
|---|---:|---:|---:|
| 1920×1080 | 10 → 18 | 1 → 8 | 11.3% |
| 1366×768 | 0 → 8 | 0 → 4 | 15.8% |
| 1024×768 | 0 → 6 | 0 → 4 | 15.8% |
| 1080×810 | 0 → 6 | 0 → 5 | 15.0% |
| 1180×820 | 3 → 9 | 0 → 5 | 14.8% |
| 1194×834 | 3 → 9 | 0 → 5 | 14.6% |
| 1366×1024 | 4 → 12 | 0 → 8 | 11.9% |
| 768×1024 | 3 → 9 | 3 → 7 | 11.9% |
| 360×800 | 1 → 2 | 2 → 4 | 13.2% |
| 390×844 | 1 → 3 | 2 → 5 | 12.6% |
| 430×932 | 1 → 6 | 2 → 6 | 11.4% |

Cabecera normal: 55.2 → 53 px. Barra completa de cuentas: 90.5 → 68.6 px en escritorio; cada pestaña mide 58 px de alto. En móvil la barra con selector mide 53 px. Se mantiene la suma de cabecera y cuentas por debajo de 18% en los once casos medidos.

Se verificó mediante bounding boxes que el total termina antes del inicio del botón de cobro, que el botón queda dentro del viewport normal y que ningún precio visible ocupa varias líneas o desborda su caja. El catálogo y el carrito tienen regiones separadas de scroll; la matriz de estados comprueba que desplazar una no modifica la otra ni mueve la página.

## Matriz de aceptación

| Escenarios del documento | Evidencia ejecutada |
|---|---|
| 1–4: carritos vacío, 1, 5 y 20 | `pos-ui-states`, imágenes `carrito-*`, sin duplicar formularios. |
| 5–7: 4, 10 y 20 cuentas | `pos-ui-accounts`, pestañas 58 px, activa visible, teclado Alt+2 y Alt+B. |
| 8–10: nombre largo, sin imagen y con imagen | Nombre largo en estados; muestra con una miniatura SVG y resto sin contenedor vacío. |
| 11–13: 1, 3 y 5 presentaciones | Fixture real; selector adicional y retorno del foco comprobados. |
| 14–15: importes grandes y pendientes | $100000.00 completo en retícula; revisión/pendingPrice real y señal de importe parcial. |
| 16–17: descuentos y promociones | Descuento por método existente; código UX10 aprobado por motor real y persistido en el fixture. |
| 18–19: crédito y consignación | Etiquetas correctas; modalidad mixta disponible; no se realizaron cobros reales. |
| 20: error de sincronización | Estado UNPROTECTED y error de respaldo visibles; regresiones de continuidad conservadas. |
| 21: modo accesible | Preferencias existentes, screenshot y controles disponibles. |
| 22: teclado virtual | Viewport enfocado reducido a 390×430; búsqueda y resultados siguen visibles. Simulación, no iOS. |
| 23: orientación | 390×844 → 844×390 y regreso; mismos controles y sin consultas nuevas de catálogo. |
| 24: cuentas rápidas | Selección entre cuentas y regreso conservan UUID de partidas. |
| 25: zoom/texto | Fuente raíz 125% y preferencia de texto 150%; se verifica reflow sin overflow horizontal. No representa todos los modos de zoom de Safari. |

Se conservaron los estados de bloqueo y validación existentes. Las capturas con errores y ampliación no forman parte de los conteos de densidad normal.

## Reejecución local

1. Ejecutar `php tests/Browser/seed-pos-ux.php` con PHP 8.5. El seed compartido solo crea SQLite privada temporal; el manifest contiene credenciales ficticias y no debe publicarse.
2. Compilar con `npm run build -- --outDir /private/tmp/psr-pos-ux-build`.
3. Servir `tests/Browser/serve-user-access.php` en 127.0.0.1:8804 con `POS_MULTI_ACCOUNTS_ENABLED=true`, `POS_ACCOUNT_TOKENS_ENABLED=true` y `PSR_ACCESS_FIXTURE_MANIFEST` apuntando al manifest privado.
4. Ejecutar `node tests/Browser/pos-ui-layout.test.mjs <manifest> after`, `pos-ui-states.test.mjs <manifest>` y `pos-ui-accounts.test.mjs <manifest>`. Para obtener un antes nuevo es necesario usar el código previo a esta refactorización; el script no simula la interfaz anterior.
5. Los resultados de trabajo quedan en `/private/tmp/psr-pos-ux-*`; en esta carpeta solo se copió evidencia sintética sin credenciales.

Los scripts de aceptación de navegador requieren ejecutar Chrome fuera del sandbox de procesos, pero únicamente usan el servidor y las bases locales aisladas.
