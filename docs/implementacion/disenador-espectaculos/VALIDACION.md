# Validación — 2026-12-31

Entorno observado: PHP 8.5.10, Laravel 12.53, Livewire 4.2, Vite 7.3.8, Imagick/ImageMagick 7 y GD disponibles. Se aplicaron los estándares TejuinoLabs de Laravel, datos/concurrencia, seguridad y pruebas, más el skill `laravel-expert`.

## Resultados dirigidos

| Verificación | Resultado |
|---|---|
| `php vendor/bin/phpunit tests/Feature/Shows/ShowDesignerTest.php` | 8 pruebas, 177 aserciones correctas |
| `PSR_RUN_MYSQL_TESTS=1 php vendor/bin/phpunit tests/Integration/ShowDesignerMysqlTest.php` | 1 prueba, 12 aserciones correctas; esquema MySQL InnoDB desechable |
| `node --test tests/Browser/show-designer.test.mjs` | 11 pruebas correctas |
| Chrome automatizado con base SQLite sintética | Creación desde listado, recursos GIF reales, cuatro instancias, bloques simultáneos, giro de 25°, deshacer/rehacer, reproducción/pausa, búsqueda temporal reproducible píxel a píxel, guardado y recarga |
| Resoluciones de navegador | 1440, 820 y 390 px, sin desbordamiento horizontal; presentación sin controles administrativos |
| Pint sobre archivos PHP nuevos del módulo | Correcto |
| `npx vite build` | Correcto; advertencia de chunk principal mayor de 500 kB |

Las pruebas PHP verifican los 16 recursos iniciales y sus reintentos, rechazo de GIF inválidos y dimensiones abusivas, permisos, aprobación, alcance de eventos, UUID ajenos, instancias de recursos inactivos, historial, duplicación y plantillas. También reconstruyen varios fotogramas recortados y comparan los píxeles con la composición de referencia de Imagick para detectar desplazamientos o pérdida de transparencia.

La prueba MySQL recorre la cadena de migraciones y enfrenta dos procesos con la misma revisión esperada. Solo uno guarda; el otro recibe 409. Existen dos revisiones totales y una sola pista, sin ventas ni movimientos/asignaciones/preparación física creados.

Las pruebas JavaScript cubren reloj y velocidades, pausa, bucle, selección de fotogramas, transformaciones inversas, orígenes, grupos, identificadores, bloqueos, distribución, validación de valores no finitos y cuadrícula, solicitud congelada tras error de red y cambios mientras un guardado está pendiente. La caché también se prueba con precargas concurrentes, reutilización, descarte y rechazo por presupuesto de memoria.

## Regresión ampliada y comparación

Una ejecución ampliada de 85 pruebas terminó con 83 correctas y dos fallos fuera del diseñador. Ambos se reprodujeron en una copia temporal del commit base `3d1ef254`, sin los cambios de esta entrega:

- `PanelNavigationTest::test_settings_has_only_support_options_and_preserves_all_routes`: el grupo existente `integrations` no está incluido en el arreglo esperado.
- `AuthorizationTest::test_warehouse_catalog_management_does_not_remove_regulated_controls`: el endpoint existente de productos devuelve 200 donde la prueba espera 403.

No se alteraron esas reglas o expectativas como parte del diseñador. La suite ampliada no se declara completamente verde. La verificación aislada del módulo y la prueba MySQL sí finalizaron correctamente.

## Activación local y conservación de datos

Se activó únicamente la migración aditiva del diseñador en Herd, después de comprobar URL `.test`, MySQL de loopback y ausencia de URL alternativa de conexión. Se prepararon 16 recursos privados con el servicio del módulo y se comprobó el permiso del administrador existente; no se crearon usuarios ni se modificaron claves.

La primera ejecución guardó el respaldo de esquema/permisos pero no produjo un resumen válido de tablas operativas porque la enumeración devolvía nombres calificados. Esa evidencia se marcó como incompleta. Se corrigió la comprobación para enumerar exclusivamente el esquema conectado y exigir cobertura mínima. El reintento idempotente verificó **123 tablas operativas**, con conteos y SHA-256 idénticos antes/después y sin duplicar los 16 recursos. Esta comparación corresponde al reintento, no se presenta como un hash previo a la primera migración. La independencia de la instalación inicial respecto a inventario se sustenta además en la migración aditiva, servicios y pruebas aisladas.

Respaldos, detalles de tablas y comprobantes locales están en archivos privados bajo `/private/tmp`, con directorios 0700 y archivos 0600. No se agregan registros del negocio, credenciales ni esos respaldos al repositorio. No se ejecutó despliegue a producción.

## Evidencia y reproducción

La carpeta [evidencia](evidencia/) contiene capturas y `web.json` sin información de clientes reales. Los nombres y cuentas del navegador son sintéticos.

Para repetir la prueba de navegador:

1. Compilar Vite a `/private/tmp/psr-show-designer-build` mediante `npx vite build --outDir /private/tmp/psr-show-designer-build --emptyOutDir`.
2. Ejecutar `PSR_EVENT_BUILD_PATH=/private/tmp/psr-show-designer-build php tests/Browser/create-show-designer-fixture.php` y guardar el JSON devuelto en un archivo temporal. El generador usa una base nueva y almacenamiento de pruebas; no importa la conexión del negocio.
3. Servir la fixture en `127.0.0.1:8797` con `PSR_EVENT_FIXTURE_MANIFEST` apuntando al archivo `manifest` generado: `php -S 127.0.0.1:8797 tests/Browser/serve-event-operations.php`.
4. Ejecutar `node tests/Browser/show-designer-e2e.mjs /ruta/al/json-temporal`. El runner necesita Chrome local y crea/elimina su propio perfil temporal.

La prueba MySQL requiere el opt-in indicado y permisos locales para crear/eliminar exclusivamente un esquema aleatorio `psr_hybrid_test_*`. No ejecutarla sobre un servidor remoto.

No se realizaron pruebas físicas de dispositivos ni exportación de video. No hay garantía de fluidez con 240 efectos distintos en todos los equipos: ese número es el límite de edición, sujeto también al presupuesto de atlas.

## Refactor posterior del espacio fullscreen

- `node --test tests/Browser/show-workspace.test.mjs tests/Browser/show-designer.test.mjs`: **19 pruebas correctas**. Incluye sincronización nativa, rechazo/ausencia de API, alternativa CSS, restauración de `inert`/scroll/foco, destrucción durante una solicitud, ciclo de Tab, preferencias acotadas y precisión del inspector.
- Regresión PHP: **8 pruebas, 177 aserciones correctas**. Se conservaron servicios y autorización del diseñador; no se modificó el esquema.
- `show-workspace-e2e.mjs`: edición nativa y expansión CSS; Escape y transiciones repetidas; importación válida e inválida dentro del fullscreen; giro mediante campo, slider y asa; atajos de duplicar/deshacer; selección múltiple y precisión; minimización del timeline con scroll/selección/cabezal intactos; preferencias tras recarga; presentación sin detener el reloj; texto al 200 %; resoluciones 1440/820/390 px sin desbordamiento horizontal. Sin excepciones de consola.
- También se verificó que seleccionar un bloque de un diseño aprobado no cambie el documento ni lo devuelva a borrador. Se ajustó la finalización de gestos temporales para diferenciar selección de movimiento real.
- Vite compiló correctamente, con la advertencia existente del chunk principal mayor de 500 kB. `git diff --check` y comprobaciones de sintaxis JavaScript correctas.

Evidencia del refactor: [resultado.json](evidencia/pantalla-completa/resultado.json), [edición nativa](evidencia/pantalla-completa/edicion-nativa.png), [pantalla estrecha](evidencia/pantalla-completa/edicion-390.png) y [texto ampliado](evidencia/pantalla-completa/texto-200.png). La evidencia usa información sintética; los conteos y el hash de inventario permanecieron iguales durante la prueba. No se hicieron migraciones ni despliegues para este refactor.
