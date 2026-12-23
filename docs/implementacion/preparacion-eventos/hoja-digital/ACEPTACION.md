# Aceptación local: hoja digital

Fecha: 2026-12-18. Datos sintéticos y bases SQLite temporales; ninguna operación contra producción. Backend PHP8.5/Laravel12, Flutter3.44.7/Dart3.12.2. No hubo recorrido táctil en teléfono físico. Las evidencias distinguen automatización conectada, pruebas de contrato y verificaciones que aún necesitan entorno real.

## Resultado de verificación

| Verificación ejecutada | Resultado |
|---|---|
| Laravel focalizado: hoja digital, preparación UX, salidas, API técnico y milestone móvil | 111 pruebas, 1475 aserciones, todas pasan |
| Laravel completo | 916 pruebas, 11077 aserciones; 909 pasan y 7 fallan por problemas previos de clasificación/promociones |
| Flutter completo | 252 aprobadas, 3 omitidas por depender de fixture conectado; estos recorridos se ejecutaron por separado con su fixture |
| Widgets operativos | 6 aprobados; incluye hoja digital con revisión vacía y almacén sin acción de firma |
| Flutter analyze | 34 avisos previos, 0 errores; no se añadieron exclusiones para ocultarlos |
| Android debug | APK compilado |
| iOS simulador arm64 | `BUILD SUCCEEDED`, sin firma de distribución |
| PHP Pint | 91 archivos verificados/formateados |
| Vite | Compilación temporal usada por recorrido conectado; advertencia de tamaño del bundle existente |
| Migraciones sobre copia temporal | Huella física idéntica antes/después/repetición, 20 unidades, 0 movimientos inventados, 1 salida ambigua reportada |
| Navegador Chrome real | Misma hoja validada e historial en escritorio, iPad y móvil; sin desbordamiento horizontal |
| PDF real | Generado desde ambas revisiones, renderizado e inspeccionado; QR rasterizado decodificado a ruta autenticada de revisión |
| Higiene | `git diff --check` en ambos repositorios, sin errores |

Los siete fallos completos coinciden con los reproducidos sobre HEAD80dafa8 sin estos cambios: `PosCameraScannerTest` (1), `ProductIdentificationTest` (3), `DynamicPromotionsTest` (2), `ProductAdminCatalogTest` (1). Son clasificación no pirotécnica/publicación y selector de promociones. No se alteraron esas reglas para volver verde esta entrega. La suite completa no se declara aprobada.

## Matriz de los 24 casos solicitados

Abreviaturas: HT = `EventTechnicianSheetTest`; EPU = `EventPreparationUxTest`; EDO = `EventDepartureOperationsTest`; conectado = `digital_technician_sheet_connected_test.dart` y navegador real sobre la misma API temporal. Los tests conectados usan `HttpMaterialControlApi`, Dio, Hive y outbox reales, con actor/token sintético del router de pruebas. No equivalen a una sesión Passport desde UI en un dispositivo físico.

| # | Caso | Evidencia y alcance |
|---|---|---|
| 1 | Login de almacén en Flutter | HT prueba credenciales e identidad/capacidades devueltas; conectado usa ese rol y repositorio Flutter. Emisión del token está sustituida en Feature y el conectado usa token de fixture; login táctil/dispositivo pendiente |
| 2 | Consultar pendientes | HT backlog/permiso de consulta; conectado consulta preparación; pantalla y filtros nativos integrados |
| 3 | Iniciar desde celular | Fase `prepare` del conectado inicia mediante repositorio Flutter y servidor real |
| 4 | Equipo por cantidad | Flutter captura radio sin identidad individual; EPU cubre equipo manual sin `product_id` |
| 5 | Parciales | Primera fase guarda 1 de 3 radios; widget muestra parcial y controles de cantidad |
| 6 | Panel ve avance | Navegador `event-operations.test.mjs prepare` encuentra el parcial de Flutter |
| 7 | Continuar desde Laravel | Ese navegador completa el resto y finaliza sobre las mismas partidas |
| 8 | Flutter consulta cambios web | Fase `review` vuelve a leer preparación finalizada y entregas |
| 9 | Finalizar primer llenado | Panel finaliza; HT valida sello, estado y autor, sin recepción implícita |
| 10 | Notificar técnico | Persistencia/destino y dedupe comprobados por pruebas de operación; push de proveedor desactivado, entrega física del push pendiente |
| 11 | Login del técnico | HT valida contrato de credenciales/identidad y conectado cambia a técnico responsable; mismo límite de UI/token que caso1 |
| 12 | Abrir hoja | Lectura real de nueva API desde Flutter y nueva sección interactiva web |
| 13 | Cantidades independientes | Cantidades recibidas nulas antes de revisar; Flutter declara 2 de 3; widget nuevo verifica cantidad inicial vacía |
| 14 | Diferencia | Conectado registra diferencia de un radio conservando declaración de almacén |
| 15 | Almacén consulta | Relectura desde cuenta de almacén muestra diferencia y notas separadas |
| 16 | Corregir/nueva revisión | Almacén corrige solo un ítem con motivo; se conserva revisión de las demás partidas |
| 17 | Confirmar | Técnico verifica tres; estado derivado validado, servidor confirma |
| 18 | PDF | PDF descargado por API después de ambas revisiones; HT verifica notas de ambas partes y conciliación; documento adjunto renderizado |
| 19 | Historial | Conectado encuentra corrección anterior; navegador abre historial autorizado |
| 20 | Sin descuentos duplicados | Reintento con mismo UUID/cuerpo de salida; radios finales15, lentes17, consumibles18 desde20; sin movimiento antes de salida |
| 21 | Denegar técnico ajeno | Conectado y HT rechazan acceso del técnico3; también comprueban separación de caché por cuenta |
| 22 | Offline/sincronización | Outbox prueba timeout, reinicio, UUID/cuerpo exactos, borradores, aislamiento, conflicto expreso y evidencia cifrada; widgets prueban borrador al cerrar. Conectado confirma servidor. No se simuló corte de radio de un dispositivo físico |
| 23 | Solo partida afectada | Conectado conserva `verified_revision=1` de la no afectada; HT prueba cambio físico y cambio del requerimiento original sin descartar las demás confirmaciones |
| 24 | Multievento/kit compartido | Salida con eventos545/546 y un kit incompleto; segunda lectura/revisión reutiliza componentes ya revisados sin duplicarlos |

## Recorrido conectado y evidencias

Salida sintética **SAL-261218-0WCVQVVY**, eventos545/546, kit **KIT-RT7AOLMQIA**. Almacén inicia desde Flutter y captura parcial → panel continúa, finaliza y entrega → técnico declara2de3 → almacén corrige → técnico verifica3 → PDF/historial → revisión del segundo evento con kit compartido → pase y salida idempotente.

Balance esperado y obtenido: radios20−3 exclusivos−2 del kit=15; lentes20−3=17; consumibles20−2=18. No hubo custodia antes de la confirmación física. La recepción independiente no sustituye el pase ni mueve existencias por sí sola.

Evidencias sintéticas conservadas: [recorrido](evidencia/recorrido-conectado.json), [migración](evidencia/migracion.json), [navegador](evidencia/navegador.json), [hoja iPad](evidencia/hoja-ipad.png), [hoja móvil](evidencia/hoja-movil.png), [hoja escritorio](evidencia/hoja-escritorio.png), [PDF validado](evidencia/hoja-validada.pdf). El PDF de Feature es otro escenario sintético de evento1; no se confunde con el folio del recorrido conectado. No se adjuntan manifiestos, llaves, tokens, perfiles de navegador ni bases SQLite.

## Reproducción segura

Utilizar el PHP8.5 de Herd. Preparar storage temporal y llaves Passport sintéticas según la [guía existente](../operacion-integrada/ACEPTACION.md). Para pruebas unitarias/Feature:

```sh
export PSR_PHP='/Users/sergiolopez/Library/Application Support/Herd/bin/php85'
env APP_ENV=testing APP_DEBUG=false DB_CONNECTION=sqlite DB_DATABASE=:memory: CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync MAIL_MAILER=array LARAVEL_STORAGE_PATH=/private/tmp/psr-engineering-audit/storage APP_CONFIG_CACHE=/private/tmp/psr-engineering-audit/no-config-cache.php "$PSR_PHP" -d memory_limit=768M vendor/bin/phpunit --cache-directory /private/tmp/psr-sheet-tests
"$PSR_PHP" tests/Browser/rehearse-event-operation-migrations.php
```

Para repetir conectado, siempre crear un fixture nuevo; las fases mutan esa base desechable:

1. Compilar Vite a `/private/tmp/psr-event-operations-build` con `npm run build -- --outDir /private/tmp/psr-event-operations-build`.
2. Ejecutar `tests/Browser/create-event-operations-fixture.php` y conservar en `PSR_EVENT_FIXTURE_MANIFEST` la ruta de manifiesto temporal que imprime. Nunca apuntarlo a `.env` ni publicarlo.
3. Ejecutar `tests/Browser/seed-technician-sheet.php` con PHP8.5 y esa variable. Ya incluye la semilla de operaciones; no ejecutarlas dos veces.
4. Levantar servidor loopback dedicado con la misma variable: `"$PSR_PHP" -S 127.0.0.1:8797 tests/Browser/serve-event-operations.php`.
5. En Flutter, establecer `PSR_SHEET_FIXTURE_MANIFEST` a esa ruta y `PSR_SHEET_PHASE=prepare`; ejecutar `.fvm/flutter_sdk/bin/flutter test test/features/digital_technician_sheet_connected_test.dart`.
6. En Laravel ejecutar `node tests/Browser/event-operations.test.mjs http://127.0.0.1:8797 /private/tmp/psr-digital-sheet-ui prepare`.
7. En Flutter repetir el test con `PSR_SHEET_PHASE=review` y el mismo manifiesto. Espera la preparación del paso6, no se puede invertir el orden.
8. En Laravel ejecutar `node tests/Browser/technician-sheet.test.mjs http://127.0.0.1:8797 /private/tmp/psr-digital-sheet-ui` y detener el servidor al terminar.

Comprobaciones Flutter ejecutadas desde su repositorio:

```sh
.fvm/flutter_sdk/bin/flutter test
.fvm/flutter_sdk/bin/flutter analyze
.fvm/flutter_sdk/bin/flutter build apk --debug
xcodebuild -workspace ios/Runner.xcworkspace -scheme Runner -configuration Debug -sdk iphonesimulator -destination 'generic/platform=iOS Simulator' ARCHS=arm64 ONLY_ACTIVE_ARCH=YES CODE_SIGNING_ALLOWED=NO build
```

## Límites abiertos

Pendiente validar dispositivos físicos Android/iOS, cámara/NFC reales, notificaciones push reales, sesión táctil completa y migración/carreras sobre MySQL/MariaDB equivalente al servidor. El build iOS usa arm64 explícito por configuración del entorno de simulador; no es un archivo de distribución firmado. Estos límites y los fallos/avisos previos impiden afirmar aceptación productiva completa, aunque el recorrido conectado y las nuevas regresiones de software pasan localmente.
