# Fase 4 — Eventos y almacén

Implementación local sobre los dos repositorios existentes. El documento maestro se leyó completo y la bitácora situaba esta entrega después de fase 3. No se inició fase 5, no se activaron cuentas reales, no se aplicaron migraciones a la base habitual y no hubo commits, publicación ni cambios en producción.

## Resultado y reutilización

Se conservan autorización, asignaciones, preparación física, hoja técnica, acuses, salidas agrupadas, kits, custodia, recolección, ingresos, incidencias, nómina y sus tablas de movimientos existentes. `EventAccess` resuelve el evento real o todos los eventos de una salida desde sus relaciones. Una concesión completa debe cubrir cada acción; no se suman límites ni se convierten permisos acotados en globales. Se consultan vigencia, denegaciones y estado actual de la cuenta incluso con un modelo de usuario previamente cargado.

Las listas se filtran antes de contar/paginar. El contexto seleccionado intersecta el recurso autorizado y no funciona como concesión. El resolvedor HTTP solo admite objetos conocidos; no existe una alternativa genérica que convierta cualquier GET en autorizado. Los servicios principales de preparación, recepción y custodia también reciben explícitamente el recurso, de modo que sus comprobaciones no dependen exclusivamente del menú o del transporte.

`EventPermissions` distingue consultar, asignar personal, cambiar paquete, reprogramar, registrar anticipo, cambiar precios, editar contrato, consultar rentabilidad, solicitar/aprobar cancelación y aprobar cambios posteriores a preparación. Coordinación conserva asignación, horario, extras y edición operativa sin adquirir finanzas por `events.manage`. La compatibilidad amplia de los usuarios legados se conserva hasta su migración autorizada; no se activó esa migración.

Las facultades adicionales `inventory.entries.record`, `inventory.quantities.change`, `inventory.loss.record`, `inventory.transfers.manage`, `inventory.kits.manage`, `inventory.identities.manage` e `inventory.import` separan entradas/conteos, bajas, traslados, catálogo de kits, etiquetas e importación. Complementan los requisitos de negocio existentes: revisión regulada, solicitud/aprobación de ajustes, recepción de compras, existencias, ubicación, evidencia y concurrencia. No sustituyen esas validaciones ni habilitan módulos pendientes de fases posteriores.

## Cambios y aprobación independiente

Se agrega únicamente `event_change_requests`: sobre de solicitud y revisión, no otro evento, inventario, contrato o libro financiero. Web (`/panel/events/{event}/changes`) y app (`events/{event}/change-requests`) consumen el mismo servicio. Los campos y las opciones de paquetes/tipos se obtienen de las facultades actuales. Antes del cierre de preparación el panel puede guardar un cambio autorizado; la app usa la solicitud revisable. Una cancelación en modo acotado siempre pasa por solicitud y autorización de otra identidad.

La revisión vuelve a comprobar las facultades vigentes del solicitante y del autorizador. El contenido solicitado se liga a una huella del evento, personal, paquete, requerimientos, preparación y captura física. Un cambio intermedio produce `EVENT_CHANGE_STALE`; una edición directa posterior a preparación produce `EVENT_CHANGE_APPROVAL_REQUIRED`. La revisión y la aplicación son transaccionales. El API usa el servicio de idempotencia existente, conserva UUID y confirma `operation_id`; revocar el permiso impide recuperar un resultado de escritura desde su caché. El rechazo y la aplicación conservan solicitante, revisor, motivo y auditoría.

Aprobar no suprime los conflictos históricos del servicio actual: si existe evidencia técnica incompatible o una entrega pendiente de conciliación, la operación sigue bloqueada. No se crean movimientos físicos para resolver un cambio de contrato o un cobro.

## Datos y separación de responsabilidades

- La captura de almacén y la declaración del técnico siguen siendo registros distintos de la misma hoja, compartidos por web, Flutter y PDF. Corregir una partida invalida su revisión, conservando la otra evidencia.
- El responsable recibe y confirma; un ayudante con asignación vigente puede consultar su captura, sin confirmar por el responsable. Sus ganancias se limitan a su empleado y a los eventos autorizados; comprobantes que mezclen eventos no autorizados se rechazan completos.
- Una persona con almacén y técnico puede preparar su propio evento. No puede también confirmar recepción si selló el primer llenado. Entregador y receptor continúan siendo distintos.
- Supervisión puede consultar e iniciar revisión/investigación de incidencias; no modifica cantidades, persona declarada, atribución económica ni importes. La determinación posterior conserva la facultad independiente existente.
- Entregar, recibir, emitir pase, liberar salida, transferir custodia, recoger e ingresar físicamente permanecen separados. Una recolección cambia custodio y deja saldo en tránsito; solo el ingreso utilizable aumenta disponibilidad. Se probaron reintentos, ingreso parcial y kit compartido.
- Las respuestas operativas eliminan precios, costos, salarios, contratos y enlaces financieros. El saldo por cobrar queda reservado al responsable autorizado o finanzas. Los PDF operativos sin cobro utilizan una variante de caché distinta: cambiar responsable no reutiliza un PDF con saldo. Se rechaza un enlace de PDF utilizado por otra identidad autenticada.

Los enlaces cifrados de PDF ya instalados conservan apertura en navegador externo sin cabeceras, revalidando la identidad y la asignación que los originaron. Continúan siendo enlaces de capacidad: no deben compartirse. No se presenta esa compatibilidad como autenticación nueva de un navegador anónimo.

## Archivos

La lista exacta por repositorio se conserva en [evidencia de verificación](evidencia/fase-4-verificacion.json). Las modificaciones funcionales son 59 archivos Laravel/fixtures/pruebas/vistas y ocho Dart/pruebas; se preservaron los cambios previos de fase 3 y todos los Markdown anteriores. La documentación de esta fase y las capturas se enumeran por separado en la evidencia.

Laravel: `EventAccess`, `EventPermissions`, `EventChanges`, controladores de cambios y migración nuevos; integración en catálogo/roles/contextos, frontera de autorización, preparación/hoja/salidas/custodia/incidencias/kits/identidad/traslados/CSV, proyecciones de evento y PDF, ganancias, vistas y rutas existentes. Nuevas regresiones en `EventScopedAccessTest`; aceptación adicional en los tests existentes de hoja y salidas. El fixture `seed-event-scoped-access.php` solo admite SQLite desechable heredando las protecciones del constructor existente. El selector del test de navegador se actualizó para omitir botones de preparación ya deshabilitados.

Flutter: autorización y hints por contexto sin modificar permisos planos; estado global, repositorio/cola y pantallas de operación existentes; nuevo `EventChangesView` y pruebas `event_access_phase4_test.dart`. Se reutiliza `OperationField` para fechas, importes y opciones. No se añadieron dependencias ni cambios nativos.

## Verificación local

PHP 8.5.10 / Laravel 12.53.0, SQLite en memoria o archivo temporal guardado bajo `/private/tmp`, correo array y almacenamiento de pruebas. Flutter 3.44.7 / Dart 3.12.2. Los resultados finales y límites están en la bitácora y JSON, no se sustituyen por resultados de fases anteriores. El barrido ejecutó 551 pruebas / 6235 aserciones con cinco fallos previos; después del último endurecimiento de las proyecciones se ejecutaron 77 pruebas / 705 aserciones sin fallos.

Comando de la regresión Laravel (con el prefijo aislado documentado en la bitácora):

```sh
php85 -d memory_limit=768M vendor/bin/phpunit tests/Feature/Authorization tests/Feature/Inventory tests/Feature/Events tests/Feature/Mobile tests/Feature/Admin/AdminIntegrationTest.php tests/Feature/Technicians tests/Feature/Products/ProductCsvTest.php --cache-directory /private/tmp/psr-phase4-tests
```

Flutter y web:

```sh
.fvm/flutter_sdk/bin/flutter test --no-pub test/features/event_access_phase4_test.dart test/core/authorization test/features/employee_menus_test.dart test/features/event_operations_outbox_test.dart test/features/material_control_test.dart test/features/receipt_test.dart test/features/event_progress_test.dart test/features/pos
.fvm/flutter_sdk/bin/flutter analyze --no-pub <los ocho archivos Dart de la evidencia>
.fvm/flutter_sdk/bin/flutter build apk --debug --no-pub
npm run build -- --outDir /private/tmp/psr-phase4-build --emptyOutDir
node --test tests/Browser/access-context.test.mjs tests/Browser/authorization-panel.test.mjs tests/Browser/preparation-format.test.mjs
```

La aceptación conectada construye un fixture nuevo mediante `create-event-operations-fixture.php` con `PSR_EVENT_BUILD_PATH`; ejecuta `seed-event-scoped-access.php` con su manifiesto privado y arranca `serve-event-operations.php` únicamente en `127.0.0.1:8797`. No copiar el manifiesto a documentación: contiene llaves efímeras. Sobre el mismo fixture se ejecutan, en orden:

1. Flutter `digital_technician_sheet_connected_test.dart`, variables `PSR_SHEET_FIXTURE_MANIFEST` y `PSR_SHEET_PHASE=prepare`.
2. Chrome `event-operations.test.mjs http://127.0.0.1:8797 /private/tmp/psr-phase4-connected-ui prepare`.
3. El test Flutter anterior con `PSR_SHEET_PHASE=review`.
4. Chrome `technician-sheet.test.mjs http://127.0.0.1:8797 /private/tmp/psr-phase4-sheet-ui`.

Se observaron dos identidades, diferencia real de cantidades, corrección de una partida, nueva revisión, historial conservado, prohibición del técnico ajeno, un kit compartido, existencia final esperada de 15 radios y reintento con el mismo UUID sin duplicación. El panel mostró la hoja validada y sus capturas. Las pruebas de custodia acotada comprobaron recolección e ingreso parcial; la prueba de pago completo conservó la recolección pendiente.

Las capturas automáticas verifican anchos de 1440, 768 y 390 píxeles sin desbordamiento horizontal medido. El fixture sin red externa no reproduce completamente las fuentes de iconos del shell; las capturas no certifican el acabado visual del dispositivo ni accesibilidad nativa.

## Activación, compatibilidad y reversión

La migración `2026_12_18_230000_create_event_change_requests_table.php` es aditiva y solo se ejecutó mediante las migraciones de fixtures/RefreshDatabase. La base habitual permanece intacta. Antes de habilitar estas pantallas en un entorno real se necesita aplicar la migración con el procedimiento del proyecto, registrar el catálogo y revisar las concesiones. Los seeders preservan roles ya configurados: no escriben nuevas facultades sobre una personalización existente. En cuentas acotadas, editar requiere las facultades nuevas explícitas; mantener `events.manage` no recupera las de coordinación.

No hay bandera nueva ni conversión automática de personas. Los contratos móviles previos, rutas existentes, cola, UUID y captura compartida se conservan. Para revertir una activación, retirar las concesiones nuevas y dejar los registros/auditoría disponibles; no volver indiscriminadamente a modo legado. Coordinar la versión móvil antes de retirar endpoints. No eliminar la tabla con solicitudes reales pendientes o historia sin respaldo y conciliación. El `down` es DDL de rollback, no una herramienta de consolidación.

Aplicados core de gobierno, seguridad, concurrencia/datos y Git; Laravel autorización/datos; Flutter arquitectura, red/offline y UI/pruebas; workflow NEW_FEATURE, checklists FEATURE/SECURITY/MOBILE y habilidades Laravel/Flutter. Se validó acceso directo y multirrol. No se probaron producción, SMTP/push externos, MySQL nativo/carreras entre procesos sobre MySQL, iOS ni dispositivos físicos. Los cinco fallos encontrados en el barrido son un subconjunto exacto de los ocho previos documentados; no se declara verde la aplicación completa.

Siguiente fase: **5 — POS, sucursales, caja y finanzas**, solo mediante otra solicitud. Detenerse al entregar esta fase.
