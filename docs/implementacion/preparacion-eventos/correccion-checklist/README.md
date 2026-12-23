# Corrección funcional del checklist de equipos

Petición leída íntegramente desde el adjunto «CORRECCIÓN FUNCIONAL PRIORITARIA — PREPARACIÓN DE EVENTOS». Trabajo local sobre Laravel y Flutter existentes, sin publicación, commits ni modificación de la base operativa.

## Causa raíz demostrada

`EventRequirementService::blueprints` conserva los equipos existentes en `equipments`. Al generar requerimientos `equipment`, busca opcionalmente un producto por `legacy_equipment_id`; si todavía no hay correspondencia, `event_requirements.product_id` queda nulo y la identidad legítima sigue en `snapshot.metadata.legacy_equipment_id`.

`resources/js/event-preparation.js` condicionaba tanto «Listo» como el campo de cantidad a `r.product_id`. En ese caso mostraba únicamente «No hay» y «Cambiar producto». Además, `EventPhysicalPreparation::save` rechazaba `ready` cuando no encontraba un `Product`, incluso si el equipo heredado sí existía. Mostrar un botón por sí solo no podía resolverlo. Las rutas reales usan Blade como contenedor y el módulo JS para las partidas; no había otro condicional Livewire que corrigiera esa decisión.

La preparación física ya tenía tabla, revisión, huella, auditoría e idempotencia. Se reutilizaron. No se creó otro catálogo, estado de stock, equipo ficticio ni producto para rellenar una referencia ausente.

## Cambios y reglas

- Equipo heredado válido por cantidad: se puede preparar sin producto asociado ni NFC, registrar parcial, completar, modificar, desmarcar, reportar/corregir faltante y guardar observación. El identificador de equipo se conserva en la copia histórica.
- Cantidad 3 de 5: preparado3, pendiente2, estado visible Parcial. Solo una cantidad completa cuenta como partida completa. La cantidad original no se sobrepasa; un extra debe seguir el flujo con motivo. La declaración de sustitución física previa se conserva para revisión, sin convertirla en reserva autorizada.
- `preparation_state` aditivo: pending, partial, prepared, missing, unassigned, incident. `status` conserva el contrato previo pending/ready/unavailable: ready registra cantidad declarada; no significa por sí solo que toda la partida esté completa. Clientes nuevos y resúmenes usan cantidad/estado calculado. Cambios de origen y sustituciones sin resolver no completan el progreso.
- Activos individualizados: selección manual del catálogo autorizado o captura de códigos/series existentes, además de lectura QR/NFC. El servidor valida producto, cantidad entera de identidades, ubicación autorizada, condición, custodia, retención de entrega y selección incompatible en otra preparación. No se exige identificación individual a un recurso administrado por cantidad.
- La selección física no es una nueva reserva contable ni una entrega; disponibilidad se valida al guardar y de nuevo en los procesos canónicos de salida. Se conservaron reservas, surtido, pase, entrega, recepción, consumo y devolución como conceptos separados.
- Una referencia genérica todavía sin resolver mantiene la acción principal visible, deshabilitada con motivo y acceso a seleccionar una referencia compatible. Un equipo heredado real sí permite el avance manual. Finalizar/salir conserva las restricciones de inventario y asignación existentes; registrar preparado no las omite.
- Autoguardado de cantidad/observación, borrador por usuario/evento/partida, revisión optimista y UUID original en reintentos. Doble pulsación no duplica registro ni auditoría. El backend serializa mediante `InventoryTransaction` y la tabla de checklist conserva su unicidad por requerimiento.
- Progreso general y por categoría incluyen equipos/herramientas/consumibles y componentes de kits. Se cuentan completas, parciales, por completar, faltantes, referencias sin asignar e incidencias. Los indicadores se superponen de forma explícita: «por completar» incluye parciales/faltantes.
- Consultar existencia carga a petición la proyección autorizada existente; no convierte «sin registro» en cero ni realiza conteos/movimientos.
- Kit físico: se conserva el préstamo único por salida. Desde preparación se puede abrir directamente la salida vinculada para seleccionar/revisar su kit, contenido esperado/real, condición y faltantes anteriores. No se añade el kit como otro producto ni se duplican componentes por evento.
- Flutter muestra los mismos estados, pendientes, observaciones y activos; captura cantidades con entrada directa, +/− y completa, y conserva el outbox existente. Referencias pendientes y códigos manuales usan las mismas validaciones del servidor.

## Archivos de la corrección

Laravel:

- `app/Services/Inventory/EventPhysicalPreparation.php`: identidad heredada, cantidades, estados/progresos, observaciones y selección autorizada de activos.
- `app/Http/Controllers/API/OperationalInventoryController.php`: validación de notas/identidades en contrato previo y operaciones con acuse; consulta de opciones.
- `routes/inventory_api.php`: GET autorizado de opciones por evento/requerimiento.
- `resources/js/event-preparation.js`: acción principal por capacidad, captura parcial/manual, observación, opciones de activos, existencia y vínculo a kit.
- `resources/js/event-operations-workspace.js`: entrada directa a salida desde preparación, con autorización del servicio al consultar.
- `resources/css/event-preparation.css`: estados parciales/incidencias, observaciones y controles táctiles.
- `tests/Feature/Inventory/EventPreparationUxTest.php`: cinco regresiones nuevas, más las pruebas existentes.
- `tests/Browser/preparation-checklist.test.mjs`, `seed-preparation-checklist.php`: recorrido real sintético de equipos.
- `tests/Browser/event-preparation.test.mjs`: progreso anterior ahora conserva una sustitución como pendiente de revisión.
- `tests/Browser/serve-event-operations.php`: recursos temporales aislados por fixture para no mezclar manifiestos de distintas compilaciones.

Flutter:

- `lib/features/employee/material_control/data/material_control_repository.dart`: acepta y almacena el contrato de opciones de preparación, manteniendo validación de respuestas.
- `lib/features/employee/material_control/presentation/event_operation_detail.dart`: progreso, parciales, observaciones, selección compatible y captura manual de identidad.
- `lib/features/employee/material_control/presentation/event_operation_form.dart`: controles de cantidad reutilizados solo donde se solicitan.
- `test/features/event_operations_widgets_test.dart`: regresión de herramienta parcial y controles sin NFC.
- `test/features/event_preparation_connected_test.dart`: lectura de lo guardado por el panel y confirmación mediante HTTP/outbox reales.

Sin migración ni dependencia nueva para esta corrección. Campos nuevos viven en el snapshot existente y la API es aditiva. Se aplicaron los estándares TejuinoLabs de datos/concurrencia, autorización por ámbito, compatibilidad, arquitectura Laravel/Flutter y pruebas de comportamiento.

## Contrato aditivo

GET `/api/events/{event}/preparation?physical_only=1` devuelve por partida `can_prepare`, `assignment_reason`, `legacy_equipment_id`, `preparation_state`, `preparation_block_reason`, `pending_quantity`, `tracks_individual_assets`, `selected_asset_ids`, `prepared_assets`, `notes` y `category`; en raíz, `summary` y `categories`. También actualiza el resumen por lotes del tablero.

GET `/api/events/{event}/preparation/items/{requirement}/options` requiere `events.prepare`, evento/requerimiento propios del ámbito; responde `products`, `assets` y nota explicativa. Los candidatos provienen de `EventPreparationOverview`/`ProductMatcherService`, sin crear otra política de compatibilidad. Opciones pueden incluir existencias desconocidas: eso permite revisar/registrar físicamente, no reservar sin comprobación.

POST anterior `/api/events/{event}/preparation/items/{requirement}` conserva `Idempotency-Key`, `status`, `expected_fingerprint`, producto/cantidad opcionales. Añade `notes` (máximo2000), `asset_ids` o `asset_codes` (sin mezclar), máximo200, distintos y validados. Preparar parcial usa `status:ready,quantity:"3.000"`, y el servidor calcula partial. `pending` desmarca; `unavailable` registra faltante. La ruta equivalente del panel conserva sesión y CSRF.

POST `/api/events/{event}/preparation/operations/capture` conserva UUID, versión del evento e items por requerimiento, ahora con notas e identidades. Su acuse UUID sigue siendo requisito del outbox. Permisos/ámbito se revisan en servidor. No se cambia el contrato de recepción de cargas.

Ejemplo por cantidad, usando la huella y clave reales de la lectura:

```json
{"status":"ready","quantity":"3.000","notes":"Tres herramientas separadas; faltan dos","expected_fingerprint":"SHA256 vigente"}
```

Ejemplo individualizado:

```json
{"status":"ready","quantity":"1.000","asset_codes":["TOOL-MANUAL-1"],"expected_fingerprint":"SHA256 vigente"}
```

## Aceptación ejecutada

| Caso solicitado | Evidencia y resultado |
|---|---|
| Herramienta de una unidad | PHP y navegador: equipo sin product_id preparado, guardado y recargado |
| Parcial de cinco herramientas | PHP, navegador y Flutter: 3 preparadas / 2 pendientes / Parcial |
| Completar un parcial | Navegador: Listo pasa a5; Flutter real completa de3 a5 |
| Desmarcar herramienta | PHP/navegador: vuelve a pendiente y no borra observación histórica |
| Reportar faltante | PHP/navegador: estado missing y contador de faltantes |
| Corregir faltante | Captura posterior elimina faltante, conserva parcial correcto |
| Cantidades sin NFC | Equipo heredado y formulario Flutter no muestran requisito de NFC |
| Seleccionar individualizado | Clic en catálogo manual, código/serie guardados; rechaza unidad ocupada/dañada/otra preparación |
| Kit incompleto | `EventDepartureOperationsTest::test_kit_snapshot_distinguishes_prior_shortage_from_new_pending_return` y revisión/cierre existentes pasan; copia esperado4/existente3/devuelto2 distingue diferencia previa/nueva |
| Recargar/reabrir | Navegador conserva cantidades, observaciones e identidad en GET real |
| Consultar desde Flutter | Test conectado lee las 3 unidades/nota/activo del panel, confirma5 y reinicia caché Hive |
| Doble pulsación | Navegador y PHP: una revisión; mismo UUID devuelve resultado sin duplicar auditoría |
| Preparar sin doble descuento | Hash de stock y conteos de movimientos/reservas/picking iguales antes/después de ambos clientes |
| Restricciones legítimas | Permisos, ámbito, estado, huella obsoleta, identificación, cantidades y finalización verificadas |
| Progreso incluye equipo | Productos completos no dejan listo el evento mientras equipo parcial; categorías y resumen del tablero coherentes |

Verificación realizada: 102 pruebas Laravel / 1358 aserciones aprobadas; suite Flutter 251 aprobadas y 2 conectadas omitidas sin manifiesto; recorrido conectado ejecutado explícitamente y aprobado. Vite y Android/iOS Simulator compilan. Flutter analyze conserva 34 avisos anteriores, sin errores ni avisos nuevos de esta corrección. Vite mantiene el aviso de tamaño de bundle. Las pruebas usan SQLite y selección manual real; no acreditan NFC físico ni concurrencia en MySQL.

Resultados finales y limitaciones en [verificación](evidencia/verificacion.json). Capturas: [iPad](evidencia/checklist-ipad.png), [móvil](evidencia/checklist-movil.png), [escritorio](evidencia/checklist-escritorio.png); [recorrido de navegador](evidencia/checklist.json) y [lectura/confirmación Flutter](evidencia/flutter-preparation.json). Todos los nombres, teléfonos e identificadores de estas evidencias son ficticios.

## Reproducción aislada

1. Compilar Vite con `npm run build -- --outDir /private/tmp/psr-checklist-build`.
2. `PSR_EVENT_BUILD_PATH=/private/tmp/psr-checklist-build php85 tests/Browser/create-event-operations-fixture.php` genera una base nueva y devuelve la ruta de manifiesto; exportarla como `PSR_EVENT_FIXTURE_MANIFEST`. No compartir manifiesto/llaves.
3. `php85 tests/Browser/seed-preparation-checklist.php` y servidor loopback `php85 -S 127.0.0.1:8797 tests/Browser/serve-event-operations.php` con esa variable.
4. `node tests/Browser/preparation-checklist.test.mjs http://127.0.0.1:8797 /private/tmp/psr-checklist-ui` ejecuta interacción real del panel y deja parcial3 de5.
5. En Flutter, exportar la misma ruta como `PSR_CHECKLIST_FIXTURE_MANIFEST` y ejecutar `.fvm/flutter_sdk/bin/flutter test --no-pub --reporter expanded test/features/event_preparation_connected_test.dart`. Completa el parcial real y comprueba hashes de inventario/caché. Para repetir, primero ejecutar el recorrido de navegador que reinicia solo el checklist sintético.
6. Detener servidor temporal al terminar. No ejecutar estos routers/seeders en un sitio público.

Verificación PHP ejecutada con Herd PHP8.5, SQLite `:memory:`, `APP_ENV=testing`, caché/sesión array y almacenamiento temporal aislado. Selección: `EventPreparationUxTest`, `EventDepartureOperationsTest`, `Mobile/TechnicianMobileApiTest`, `Mobile/MobileMilestoneTest`. No se repitió aquí la suite comercial completa: sus siete fallos previos están documentados en la entrega anterior; no fueron ocultados ni corregidos cambiando reglas ajenas.
