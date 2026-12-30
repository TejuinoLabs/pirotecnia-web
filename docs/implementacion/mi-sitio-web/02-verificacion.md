# Verificación de Mi sitio web

## Entorno y aislamiento

PHP 8.5.10, Laravel 12, PHPUnit 13, SQLite en memoria y Chrome headless. Las pruebas de navegador renderizan Blade, Alpine, estilos compilados y la landing real con registros sintéticos. El servidor de prueba solo escucha en loopback; las respuestas de persistencia de navegador se simulan. La persistencia y autorización reales se verifican por separado mediante pruebas Feature. Los fixtures nunca cargan información operativa.

## Comandos reproducibles

```bash
php -d memory_limit=512M vendor/bin/phpunit --no-progress \
  tests/Feature/Website/WebsiteManagerTest.php \
  tests/Feature/Website/WebsiteCmsTest.php \
  tests/Feature/Website/EncryptionIntegrityTest.php \
  tests/Feature/Website/CommercialOrganizerTest.php \
  tests/Feature/Website/WebsiteCustomerPlatformTest.php \
  tests/Feature/Website/WebsitePlatformTest.php \
  tests/Feature/Website/PublicWebsitePageTest.php \
  tests/Feature/Events/WebsiteEventApprovalTest.php
npm run build
php tests/Browser/render-website-manager.php
node tests/Browser/website-manager.test.mjs
```

Pint se ejecutó sobre los archivos PHP de esta implementación. `git diff --check` no detectó errores de espacios. No se agregaron dependencias ni se ejecutaron commits o despliegues.

## Cobertura

Las pruebas verifican resumen real, 18 editores, colecciones sin formulario vacío, revisión/aprobación/publicación independientes, conservación de la versión pública al editar, idempotencia y conflicto de payload, medios privados, derechos explícitos, cargas repetidas sin copias, referencias históricas, video normalizado, reordenamiento completo/revisiones obsoletas, semana por día y prioridad temporal, reutilización comercial y separación de permisos. La suite de cifrado reproduce MAC inválido y la envoltura real de Blade, saneamiento de logs, respuestas seguras y bloqueo de escritura.

Chrome comprueba nueve pantallas en **360, 390, 768, 1024, 1440 y 1920 px**: resumen, portada, información general, servicios, galería, biblioteca, horarios, editor semanal y revisión aprobada. Verifica desbordamiento, campos, navegación adaptativa, jerarquía de acciones y ausencia de errores de ejecución. Además comprueba vista previa inmediata sin POST, valores reordenables, copia de horarios, foco/Escape del diálogo de salida, recuperación con el mismo UUID y cambio de acción al editar una revisión aprobada. El selector multimedia y el fallo/reintento individual de cargas se verifican a 390 y 1440 px.

La matriz y las interacciones observadas se conservan en [resultados.json](evidencia/resultados.json). No representan una prueba manual en dispositivos físicos ni una auditoría completa con lector de pantalla.

## Evidencia visual

La referencia anterior está en `docs/implementacion/sitio-web-publico/evidencia/cms-v2/despues/`, obtenida previamente con fixtures aislados. La evidencia actual incluye:

| Flujo | Escritorio | Móvil |
| --- | --- | --- |
| Resumen | [1440](evidencia/1440-overview.png) | [390](evidencia/390-overview.png) |
| Portada | [1440](evidencia/1440-hero.png) | [390](evidencia/390-hero.png) |
| Información general | [1440](evidencia/1440-general.png) | [390](evidencia/390-general.png) |
| Servicios | [1440](evidencia/1440-services.png) | [390](evidencia/390-services.png) |
| Galería | [1440](evidencia/1440-gallery.png) | [390](evidencia/390-gallery.png) |
| Biblioteca | [1440](evidencia/1440-library.png) | [390](evidencia/390-library.png) |
| Semana | [1440](evidencia/1440-hours-editor.png) | [390](evidencia/390-hours-editor.png) |
| Revisión aprobada | [1440](evidencia/1440-approved.png) | [390](evidencia/390-approved.png) |
| Selección multimedia | [1440](evidencia/1440-biblioteca-selector.png) | [390](evidencia/390-biblioteca-selector.png) |
| Error individual de carga | [1440](evidencia/1440-carga-reintento.png) | [390](evidencia/390-carga-reintento.png) |

También se conservan capturas del diálogo de cambios sin guardar y del guardado pendiente. Los archivos muestran exclusivamente contenido ficticio.

## Resultados y límites

La regresión final pasó **119 pruebas y 1,172 comprobaciones**. Pint pasó sobre los 21 archivos seleccionados; el build y la matriz Chrome de 54 escenarios también pasaron. La comprobación `up/down` pasó en un esquema MySQL desechable, además de las migraciones SQLite de las pruebas. Esto no equivale a una prueba de concurrencia de carga real en producción.

El build pasa con el aviso existente de un bundle principal superior a 500 kB. No se hicieron cambios de partición global de bundles en este refactor. Las respuestas HTTP de carga en Chrome son simuladas; la creación real de archivos y sus referencias se cubre en Feature. No se probaron proveedores externos con credenciales reales.
