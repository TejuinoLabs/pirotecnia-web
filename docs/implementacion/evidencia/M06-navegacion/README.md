# Evidencia de navegación y Configuración

2026-12-07 · EN_VALIDACION. Capturas del Blade y bundle reales con SQLite en memoria, usuario administrador ficticio y permisos sembrados únicamente en esa base aislada. No se modificó la base del negocio. Las páginas anteriores se capturaron desde las plantillas/bundle previos al cambio (`b54bc68`); son comparación visual, sin introducir código anterior en la aplicación final.

| Verificación | Resultado |
|---|---|
| Suite PHP completa | 478 pruebas, 4929 aserciones, aprobada |
| Pruebas nuevas de navegación HTTP | 6 pruebas: enlaces de administrador y perfiles sembrados, permisos/denegaciones individuales, membresía/revocación, consultas y rutas activas, Configuración |
| Suite Node | 51 pruebas aprobadas; 2 nuevas sobre preferencias corruptas y apertura del grupo actual |
| Chrome escritorio 1280×800 | 19 aserciones + teclado nativo, recarga de preferencias y cambio de ancho |
| Chrome tablet vertical 768×1024 | 16 aserciones + Tab/Shift+Tab/Escape nativos |
| Chrome tablet horizontal 1024×768 | 19 aserciones + teclado, recarga y cambio de ancho |
| Chrome teléfono 390×844 | 16 aserciones + Tab/Shift+Tab/Escape nativos |
| Productos real, API simulada, 1280×800 | 25 aserciones + Tab/Enter/Escape; tabla a 276 px, 28,8 % del área útil, 7 filas completas, sin desbordamiento horizontal |
| Inventario real, stock simulado, 390×844 | 28 aserciones aprobadas |
| Vite / Pint / diff | Build y formato de PHP aprobados; `git diff --check` sin incidencias |

La navegación comprueba grupos vacíos, POS prioritario, enlace activo único, sincronización de cambio de sección, controles ampliados, texto al 200 %, tooltip al foco, desplazamiento del menú sin mover la cuenta, tamaños 256/72/0 px, fondo inerte, foco inicial/restauración y persistencia. El menú móvil se prueba abierto y cerrado; al cambiar a móvil desde escritorio se conserva la preferencia de escritorio.

[Resultados estructurados](resultados.json).

## Capturas comparativas

- [Menú anterior en Productos](antes-menu-1280x800.png).
- [Configuración anterior](antes-configuracion-1280x800.png).
- [Menú y Configuración rediseñados](despues-1280x800.png).
- [Tablet vertical](tablet-vertical-768x1024.png).
- [Tablet horizontal](tablet-horizontal-1024x768.png).
- [Teléfono con panel abierto](telefono-390x844.png).
- [Regresión visual de Productos](productos-1280x800.png).

Inspección visual de las imágenes: Configuración deja de presentar trece tarjetas sobredimensionadas con contadores para mostrar parámetros en seis grupos compactos, sin los tres módulos operativos repetidos. Se mantiene la identidad azul/rosa del sistema y el estado activo se indica con texto, borde e icono. No hay recorte del panel ni solapamiento de la cuenta con las opciones desplazables. Algunas imágenes de página completa son más altas que el viewport inicial; el panel fijo conserva el alto del viewport. Las anotaciones PASS pertenecen al instrumento de prueba.

## Reproducción

Desde la raíz del repositorio:

```sh
npm run build
php tests/Browser/render-panel-navigation.php
node tests/Browser/run-inventory-constraints.mjs /private/tmp/psr-panel-navigation.html 1280x800 /private/tmp/navegacion.png panel-navigation
node tests/Browser/run-inventory-constraints.mjs /private/tmp/psr-panel-navigation.html 768x1024 /private/tmp/navegacion-tablet.png panel-navigation
node tests/Browser/run-inventory-constraints.mjs /private/tmp/psr-panel-navigation.html 1024x768 /private/tmp/navegacion-tablet-horizontal.png panel-navigation
node tests/Browser/run-inventory-constraints.mjs /private/tmp/psr-panel-navigation.html 390x844 /private/tmp/navegacion-telefono.png panel-navigation
php -d memory_limit=512M vendor/bin/phpunit
node --test tests/Browser/*.test.mjs
```

El ejecutor inicia Chrome instalado en macOS con perfil temporal y lo elimina al terminar; `CHROME_BIN` permite indicar otro binario. Primero configura el viewport y después navega para evitar medir un estado inicial con ancho incorrecto. Las capturas se toman después de terminar las transiciones.

Pendiente: aceptación de operadores, Safari/iPad/teléfono físicos y lector de pantalla. La emulación de tamaño y el teclado de Chrome no certifican esos entornos. El build informa el aviso de tamaño del bundle de aplicación de aproximadamente 503 kB; se conserva el esquema de carga existente y no se añade una dependencia.
