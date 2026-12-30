# Verificación y evidencia

## Entorno y estándares

PHP 8.5.10, Laravel 12, PHPUnit 13, SQLite en memoria, MySQL local y Chrome headless. Se aplicaron las normas TejuinoLabs de arquitectura Laravel, seguridad/datos, accesibilidad, pruebas y refactorización incremental, además del skill `laravel-ui-auditor`.

Las pruebas HTTP utilizan la base de pruebas y `Storage::fake`. Los renderers de navegador verifican SQLite en memoria antes de migrar y almacenan sus medios en un directorio temporal. Las imágenes contienen una advertencia visible de recurso sintético. No se cargan personas, clientes ni material audiovisual real.

## Comandos

```bash
php -d memory_limit=512M vendor/bin/phpunit --no-progress \
  tests/Feature/Website/PackageShowcaseTest.php \
  tests/Feature/Website/CommercialOrganizerTest.php \
  tests/Feature/Website/PublicWebsitePageTest.php \
  tests/Feature/Website/WebsiteManagerTest.php \
  tests/Feature/Website/WebsiteCmsTest.php \
  tests/Feature/Website/WebsiteCustomerPlatformTest.php \
  tests/Feature/Website/WebsitePlatformTest.php \
  tests/Feature/Website/EncryptionIntegrityTest.php \
  tests/Feature/Events/WebsiteEventApprovalTest.php \
  tests/Feature/Packages/PackageListingTest.php \
  tests/Feature/Packages/PackageProfileBuilderTest.php
npm run build
php tests/Browser/render-package-showcase.php
php tests/Browser/render-package-showcase.php /private/tmp/psr-experiences-before http://127.0.0.1:18477 before
node tests/Browser/package-showcase.test.mjs
```

Pint se ejecutó sobre los archivos PHP de la tarea. Los scripts JavaScript pasan `node --check`; se comprueba también `git diff --check`. No se añadieron herramientas ni dependencias de pruebas.

## Matriz de navegador

El navegador carga Blade, componentes, estilos y JavaScript reales sobre un servidor de fixtures en loopback. Las respuestas JSON simuladas se generan con el controlador real y se verifican por separado mediante Feature. Las solicitudes del reproductor externo se interceptan con HTML silencioso sintético; no se descargan videos ni música.

Se verifican 48 combinaciones: ocho escenarios en **360, 390, 768, 1024, 1440 y 1920 px**. Se añaden cuatro comprobaciones de navegación móvil/tableta: **52 escenarios de la matriz**.

| Escenario | Escritorio | Móvil |
| --- | --- | --- |
| Sin fichas publicadas | [1440](evidencia/1440-empty.png) | [390](evidencia/390-empty.png) |
| Una ficha | [1440](evidencia/1440-one.png) | [390](evidencia/390-one.png) |
| Varias fichas | [1440](evidencia/1440-multiple.png) | [390](evidencia/390-multiple.png) |
| Sin imágenes | [1440](evidencia/1440-no-images.png) | [390](evidencia/390-no-images.png) |
| Con video | [1440](evidencia/1440-video.png) | [390](evidencia/390-video.png) |
| Categoría sin resultados | [1440](evidencia/1440-no-results.png) | [390](evidencia/390-no-results.png) |
| Comparación | [1440](evidencia/1440-comparison.png) | [390](evidencia/390-comparison.png) |
| Detalle | [1440](evidencia/1440-detail.png) | [390](evidencia/390-detail.png) |

Se comprueban desbordamientos, controles dentro de pantalla, número de columnas, ausencia de reproductores antes de solicitarlos, visibilidad contextual, filtro sin recarga, URL, límite de tres, retirada y limpieza, comparación de dos fichas, carga/error/reintento, imagen alternativa, Escape/foco y menú contextual. Se agregan comprobaciones de espacio para el pie, galería ampliable y movimiento reducido. El detalle de la ejecución está en [resultados.json](evidencia/resultados.json).

Se calcularon ocho contrastes de texto/controles representativos; cumplen 4.5:1 para texto y 3:1 para el foco sobre navegación oscura. Véase [contraste.json](evidencia/contraste.json). Esto no equivale a una certificación completa de WCAG ni a pruebas con todos los lectores de pantalla.

## Comparación antes y después

Las capturas de referencia se renderizan desde snapshots de las plantillas anteriores de listado, tarjeta y encabezado, con los mismos datos sintéticos y la base compartida de estilos. Permiten comparar estructura e interacción; no son un archivo congelado de todos los assets históricos. El adjunto de la solicitud no contenía capturas adicionales.

| Vista | Antes | Después |
| --- | --- | --- |
| Escritorio, varias fichas | [Antes](evidencia/1440-before-multiple.png) | [Después](evidencia/1440-multiple.png) |
| Móvil, varias fichas | [Antes](evidencia/390-before-multiple.png) | [Después](evidencia/390-multiple.png) |
| Escritorio, vacío | [Antes](evidencia/1440-before-empty.png) | [Después](evidencia/1440-empty.png) |
| Móvil, vacío | [Antes](evidencia/390-before-empty.png) | [Después](evidencia/390-empty.png) |

## Backend, migración y límites

`PackageShowcaseTest` cubre fichas publicadas/ocultas, tipos dinámicos/Todos, vacíos diferenciados, modalidades de precio y cero, límite y duplicados del comparador, ficha retirada, medios, detalle y galería, relacionados, canonical/slug, sitemap, preselección del organizador, edición del panel y permisos, portada configurable y consultas/paginación. Las pruebas existentes conservan la autorización de publicación, privacidad, conversión comercial, disponibilidad y reglas de paquetes operativos.

Se ensayaron `up`, `down` y el bloqueo de rollback con campos utilizados en un esquema desechable MySQL, copiando únicamente su estructura. DB y Schema se comprobaron contra ese esquema antes del ensayo. La prueba sobre esquema vacío no mide tiempos de bloqueo con volumen productivo.

La lectura del entorno local confirmó respuesta 200, página comercial renderizada, migración registrada y conteos de paquetes/eventos/ventas/fichas sin cambios. En ese momento no existían fichas comerciales de paquetes publicadas; se muestra el estado de propuesta personalizada. No se publicaron datos de ejemplo para llenar el escaparate.

El build mantiene el aviso previo de bundle principal mayor a 500 kB; los assets nuevos del escaparate se cargan como entradas separadas en las páginas que los necesitan. La prueba usa viewports emulados y video interceptado; no verifica servicios externos, dispositivos físicos ni una sesión manual con lector de pantalla. Los proveedores que bloqueen reproducción conservan su enlace original como alternativa.

La regresión final pasó **138 pruebas y 1,388 comprobaciones**. El build, los 52 escenarios de la matriz Chrome y las interacciones adicionales también pasaron. Pint verificó los diez archivos PHP de la tarea. No se hicieron commits, push ni despliegues.
