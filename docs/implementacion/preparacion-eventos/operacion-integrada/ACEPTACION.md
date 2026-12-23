# Aceptación y reproducción local

Fecha: 18 diciembre 2026. Datos ficticios, SQLite nuevo en `/private/tmp`, almacenamiento/llaves temporales y Chrome con perfil aislado. No se usó la base operativa ni se migró producción. Las pruebas de dominio no equivalen a validar concurrencia del motor MySQL/MariaDB ni hardware NFC real.

## Resultados ejecutados

| Verificación | Resultado observado |
|---|---|
| Suite Laravel completa | 901 pruebas, 10864 aserciones, 7 fallos preexistentes, 0 errores nuevos |
| Aceptación Laravel focalizada final | 66 pruebas, 684 aserciones, todas pasan (incluye sesión/ACL del QR y ausencia de tablas vacías en acuses históricos, verificadas tras la suite completa) |
| Comparación de los fallos contra HEAD `80dafa8` | Misma selección: 66 pruebas, 467 aserciones y los mismos 7 fallos, en checkout temporal por archivo git sin modificar el árbol activo |
| Pint de PHP de esta entrega | Pasa; cambios previos de importación de precios excluidos del formato |
| Vite | Pasa; módulo de operaciones separado 52.93 kB, bundle principal 603.02 kB con aviso de tamaño >500 kB |
| Flutter suite completa | 250 pruebas pasan; 1 omitida por ausencia deliberada de variable de fixture conectado |
| Flutter recorrido conectado explícito | 1 pasa contra la misma API utilizada por panel, con repositorio/HTTP/outbox reales |
| Flutter widgets de operación | 4 pasan: NFC/manual/cancelación/revocación, texto ampliado/temas, captura vacía y borrador, detalle real en teléfono/iPad |
| Flutter análisis | 0 errores, 34 avisos previos (estilo, depreciaciones y declaración no utilizada); ninguno en los archivos nuevos de operación |
| Android debug | APK compilada, `assembleDebug` final 32.3 s |
| iOS Simulator arm64 | `xcodebuild` termina BUILD SUCCEEDED, sin firma/publicación |
| Navegador preparación | 8 combinaciones escritorio/iPad vertical-horizontal/teléfono y claro/oscuro; no overflow, controles accesibles, sustitución y captura persistentes, sin movimiento de inventario |
| Navegador salida conectada | Entrega mediante panel y detalle final en escritorio/iPad/móvil, sin overflow |
| Carrera HTTP con 4 workers | Mismo saldo/versión, última unidad: respuestas [409,200]; reintento UUID coincide, no doble transferencia/recolección |
| Simulación de migraciones | Mismo hash antes/después/repetición; 20.000 unidades; 1 histórico ambiguo reportado, 0 movimientos de custodia inventados |
| Documentos | Tres PDF multipágina reales, texto español, saldo autorizado 5300−1500=3800, revisión antigua inmutable; PDFKit renderiza y ZXing decodifica QR rasterizado |

La build Flutter iOS genérica con ambas arquitecturas falló en el script de Flutter que esperaba una sola arquitectura. Se compiló correctamente el destino arm64 mediante Xcode. No se declara probado x86_64, dispositivo físico, firma de distribución ni App Store. Android conserva advertencias existentes de compatibilidad futura de Gradle/Kotlin; no se actualizaron herramientas ajenas al alcance.

### Siete fallos previos reproducidos

No se ocultaron ni se modificaron las reglas comerciales para hacerlos pasar:

1. `Authorization/PosCameraScannerTest::test_scanner_cart_lookup_requires_explicit_non_pyrotechnic_classification_and_no_document_review`.
2. `ProductIdentificationTest::test_read_only_identity_is_independent_of_sales_prices_and_stock`.
3. `ProductIdentificationTest::test_unknown_ambiguous_and_inactive_identifiers_do_not_create_or_modify_records`.
4. `ProductIdentificationTest::test_non_pyrotechnic_classification_is_explicit_permission_protected_and_never_changes_identifiers`.
5. `DynamicPromotionsTest::test_products_unknown_regulated_or_requiring_documents_are_excluded`.
6. `DynamicPromotionsTest::test_promotion_workspace_renders_only_the_requested_task`.
7. `Products/ProductAdminCatalogTest::test_bulk_publication_is_independent_from_product_activation_and_is_idempotent`.

La clasificación no pirotécnica/catálogo/promociones y un selector esperado de promociones ya discrepaban en HEAD. Siguen pendientes fuera de esta ampliación. La aceptación global de regresión no se declara verde.

## Matriz de los 16 casos

Pruebas de Laravel en `tests/Feature/Inventory/EventDepartureOperationsTest.php` (EDO) y `EventPreparationUxTest.php` (EPU). Flutter en `test/features/event_operations_{outbox,widgets,connected}_test.dart`. Nombres abreviados abajo corresponden al método `test_…` del archivo.

| Caso | Estado | Prueba y evidencia |
|---|---|---|
| 01 Carga y permisos | Verificado | EPU reproduce controlador InventoryAccess, acceso real permitido/denegado, vacío y 503 seguro; EDO `scoped_warehouse_cannot_open_another_warehouse_order_collection_asset_or_documents` |
| 02 Preparación y cambios | Verificado | EPU filtros/paquete/extra/huellas; EDO `finalizing_an_extra_preserves_the_original_confirmed_picking`; navegador ready/faltante/sustitución/recarga sin stock |
| 03 Tres eventos/una salida | Verificado | EDO `three_events_share_one_order_and_other_responsibles_cannot_be_mixed` y `three_events_share_two_radios_and_finishing_one_event_does_not_reclaim_the_kit`; un préstamo/dos radios, otro responsable rechazado |
| 04 Inventario | Verificado | EDO `release_converts_one_reservation_and_retries_do_not_repeat_physical_movements`, `intake_separates_good_and_quarantined_stock_and_combined_operation_is_atomic`; reserva/preparación/salida/recolección/útil/cuarentena conciliados |
| 05 Recepción independiente | Verificado | EDO `mismatch_is_preserved_and_no_physical_stock_moves_before_independent_agreement`, `partial_delivery_preserves_the_remaining_verified_reservation`, `identified_handoff_holds_one_unit_and_receiver_must_verify_its_code` |
| 06 Días distintos | Verificado | EDO `collection_and_next_day_partial_intake_keep_the_actual_custodians` y operación conjunta; recorrido panel/Flutter confirma fechas, custodia y saldos |
| 07 Transferencia | Verificado | EDO `transfer_holds_custody_and_prevents_competing_collection_until_acceptance`, `high_value_transfer_requires_an_additional_authorization_and_expired_proposals_release_holds`; aceptación parcial, rechazo y kit completo en escenarios integrados |
| 08 Kit incompleto | Verificado | EDO `kit_snapshot_distinguishes_prior_shortage_from_new_pending_return`; esperado4/existente3/devuelto2 separa 1 previo y 1 nuevo; plantilla editada no cambia copia |
| 09 Individualización | Pendiente físico | EDO `individualizing_and_replacing_tags_preserves_physical_stock_and_identity`, mantenimiento y transferencias heredadas pasan; QR/NDEF/manual resuelven mismo ID por API; widgets deduplican. Falta etiqueta NFC física y escaneo de papel |
| 10 Concurrencia | Verificado en SQLite | Carrera HTTP real con cuatro procesos y prueba de retenciones: una de dos incompatibles confirma. Repetir con motor de staging antes de activar allí |
| 11 Sin conexión | Verificado automatizado | Ocho pruebas outbox: timeout tras commit, UUID reiniciado, dependencia 409, cuentas aisladas, acuse inválido, sustitución explícita y evidencia AES persistente. Pruebas no simulan movimiento oficial antes del acuse; falta desconexión física de dispositivo |
| 12 Alertas | Verificado servidor | Reloj controlado, escaneo repetido, escalamiento/expiración/prórroga, deduplicación y atribución del tramo al recolector. Push real desactivado, pendiente de servicio controlado |
| 13 Corte/conciliación | Verificado | EDO `historical_cut_is_immutable_after_a_next_day_intake`, `collection_extension_cancels_due_alerts_and_closed_order_preserves_commercial_status`, `reports_preserve_stock_and_loss_requires_authorized_reconciliation`; corte conserva huella |
| 14 Documentos | Verificado software | EDO `real_pdfs_keep_the_authorized_balance_spanish_and_immutable_revisions`, `all_three_documents_render_many_pages_without_empty_or_uncompiled_tables`, `printed_revision_qr_requires_a_current_session_and_resource_permission`; muestras PDF y QR rasterizado decodificado |
| 15 Interfaces | Pendiente dispositivo | Chrome y Flutter widgets pasan teléfono/iPad/escritorio, teclado/foco, temas y texto200%; cuatro widgets y capturas adjuntas. No equivale a recorrido táctil en iPad físico ni cámara/NFC real |
| 16 Regresión | Fallido previo | Suite completa: 894/901 pasan; los siete fallos idénticos ya estaban en HEAD. Flujos añadidos pasan. Guardas de retorno anterior y whitelist de rutas móviles conservan compatibilidad |

## Recorrido conectado

Panel real con JS compilado contra API temporal: prepara eventos 545/546, crea salida y asigna kit incompleto, entrega real sin mover custodia antes de verificar. Flutter utiliza `HttpMaterialControlApi`, `HttpClient`/Dio, autenticación y outbox existentes contra la misma API; el test usa tokens de fixture exclusivamente en router de pruebas, no Passport productivo ni una UI móvil física.

Folios: salida **SAL-261218-ZR9AXTGG**, entrega **ENT-QGXSR5TPLF**, transferencia **TRC-S3DPESGNQVHU**, recolección **REC-EGFZCD7FBOOX**, ingreso **ING-BSIR8GFDDRWJ**. Kit físico **KIT-9DNUVIEXND**. Datos aleatorios de la prueba, no referencias productivas.

Secuencia: técnico A verifica → almacén emite pase/libera → A propone un radio a B → B acepta → almacén recoge un radio y dos lentes de A → congela corte del día18 → reloj día19 → ingresa lo recogido.

| Recurso | Esperado al terminar | Observado |
|---|---|---|
| Radios útiles almacén | 20−2+1 = 19 | 19.000 |
| Lentes útiles almacén | 20−3+2 = 19 | 19.000 |
| Radio con B | 1 | 1.000 |
| Lentes con A | 1 | 1.000 |
| Consumibles no conciliados con A | Una línea de cada evento | 2 líneas de 1.000 |
| Recolector tras ingreso completo de esa recolección | 0 | 0 |
| Corte día18 después de ingreso día19 | Misma huella | Sin cambios |

Ver [JSON conectado](evidencia/recorrido-conectado.json), [carrera](evidencia/concurrencia.json), [migraciones](evidencia/migraciones.json), [iPad](evidencia/salida-ipad.png), [móvil](evidencia/salida-movil.png) y [entrega](evidencia/entrega-escritorio.png). Estos archivos no contienen llaves de aplicación/Passport ni el manifiesto temporal.

## Comandos de verificación

Ejecutados desde Laravel con PHP de Herd 8.5 (el PHP por defecto de este equipo es otra versión):

```sh
export PSR_PHP='/Users/sergiolopez/Library/Application Support/Herd/bin/php85'
env APP_ENV=testing APP_DEBUG=false DB_CONNECTION=sqlite DB_DATABASE=:memory: CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync MAIL_MAILER=array LARAVEL_STORAGE_PATH=/private/tmp/psr-engineering-audit/storage APP_CONFIG_CACHE=/private/tmp/psr-engineering-audit/no-config-cache.php "$PSR_PHP" -d memory_limit=768M vendor/bin/phpunit --cache-directory /private/tmp/psr-event-operations-tests
npm run build -- --outDir /private/tmp/psr-event-operations-build
"$PSR_PHP" tests/Browser/rehearse-event-operation-migrations.php
```

Usar storage temporal preparado con directorios Laravel y llaves Passport sintéticas para suites que las exijan; no copiar secretos de negocio. En este equipo esa preparación existía en `/private/tmp/psr-engineering-audit/storage`. Para recorrido reproducible desde cero, la utilidad siguiente sí genera sus propias carpetas y llaves aisladas.

En Flutter:

```sh
.fvm/flutter_sdk/bin/flutter analyze --no-pub
.fvm/flutter_sdk/bin/flutter test --no-pub --reporter expanded
.fvm/flutter_sdk/bin/flutter build apk --debug --no-pub
xcodebuild -workspace ios/Runner.xcworkspace -scheme Runner -configuration Debug -sdk iphonesimulator -destination 'generic/platform=iOS Simulator' ARCHS=arm64 ONLY_ACTIVE_ARCH=YES CODE_SIGNING_ALLOWED=NO build
```

El análisis no es completamente limpio por avisos previos; no se usaron exclusiones para ocultarlos. Resultado final: 34 avisos, 0 errores; no se cambiaron módulos ajenos para silenciarlos. No iniciar la app con URL productiva para repetir aceptación.

## Reproducir fixture, panel y Flutter

1. Compilar Vite al directorio temporal anterior. Ejecutar `"$PSR_PHP" tests/Browser/create-event-operations-fixture.php`; devuelve solo rutas de manifiesto/base nuevos. Guardar la ruta `manifest` como `PSR_EVENT_FIXTURE_MANIFEST` en todas las terminales de este recorrido. El manifiesto contiene llaves sintéticas y no debe adjuntarse ni publicarse.
2. Ejecutar `"$PSR_PHP" tests/Browser/seed-event-operations.php` con esa variable. Ambas utilidades rechazan destinos no temporales; crean datos ficticios sobre esquema nuevo, nunca sobre `.env` de negocio.
3. En terminal dedicada: `"$PSR_PHP" -S 127.0.0.1:8797 tests/Browser/serve-event-operations.php`. Router exclusivo de pruebas, loopback, SQLite temporal y actor ficticio; no instalarlo en un servidor público ni reutilizarlo para autenticación normal.
4. En Laravel: `node tests/Browser/event-operations.test.mjs http://127.0.0.1:8797 /private/tmp/psr-event-connected-ui prepare`. Usa panel real y CSRF, no desactiva el middleware.
5. En Flutter, misma variable de manifiesto: `.fvm/flutter_sdk/bin/flutter test --no-pub --reporter expanded test/features/event_operations_connected_test.dart`. Debe ejecutarse una vez por fixture nuevo: realiza operaciones reales sobre esa base desechable y cambia su reloj para ingreso al día siguiente.
6. En Laravel: `node tests/Browser/event-operations.test.mjs http://127.0.0.1:8797 /private/tmp/psr-event-connected-ui inspect` y `node tests/Browser/event-preparation.test.mjs http://127.0.0.1:8797 /private/tmp/psr-event-operations-ui`. El segundo solo reinicia el checklist del evento ficticio544 para comprobar persistencia; no toca stock.
7. Carrera opcional en el mismo fixture: `"$PSR_PHP" tests/Browser/seed-event-concurrency.php` una vez; levantar otra terminal con `PHP_CLI_SERVER_WORKERS=4 "$PSR_PHP" -S 127.0.0.1:8798 tests/Browser/serve-event-operations.php`; ejecutar `node tests/Browser/event-operations-concurrency.test.mjs`. Compiten solicitudes reales, no llamadas secuenciales disfrazadas de concurrencia.
8. Conservar únicamente evidencias sintéticas necesarias y detener ambos servidores temporales. Nunca subir manifiestos, llaves, SQLite ni perfiles de Chrome al repositorio.

## Límites que siguen abiertos

No se afirma aceptación física de NFC/cámara, iPad táctil, push real ni MySQL/MariaDB; consultar guía de hardware y activación gradual en IMPLEMENTACION. No hubo despliegue, firma de distribución ni cambio en producción. Los siete fallos previos y avisos de análisis/bundle siguen visibles para su corrección separada.
