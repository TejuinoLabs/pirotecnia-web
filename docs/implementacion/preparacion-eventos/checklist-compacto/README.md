# Checklist compacto de preparación

Implementación local del 18 de diciembre de 2026, sobre la preparación física y la [hoja digital existente](../hoja-digital/README.md). Sin migraciones nuevas ni escrituras sobre la base de negocio para esta tarea. Los recorridos de aceptación mutan exclusivamente SQLite sintético bajo `/private/tmp`.

## Cambios y causas raíz

| Problema | Causa verificada | Corrección |
|---|---|---|
| Encabezado, documentos e instrucciones repetidos | Blade dibujaba encabezado y contexto general; JS añadía otro resumen y dos tarjetas de documentos. El espaciado `space-y` se sumaba al `gap` del grid | Un encabezado operativo y un menú de documentos; se retira el contexto duplicado y el margen doble solo en preparación |
| Responsable aparentemente perdido | `employee_event` registra personal del evento; `responsible_technician_id` identifica al responsable de la salida. La vista solo consultaba el segundo | Se reutiliza el equipo activo ya relacionado para el modal y se muestra que falta confirmar responsable. Una coincidencia se precarga. El responsable explícito y sus horarios también se precargan. No se convierte silenciosamente a un ayudante en receptor de custodia |
| Preparado y a la vez pendiente de inventario | Son hechos distintos: una declaración física completa no crea saldo, reserva ni picking. La interfaz los mezclaba en textos de cabecera y tarjetas | Indicadores independientes de preparación, inventario, responsable, salida y revisión del técnico. Inventario se consulta con la proyección existente en una lectura separada; no añade consultas de stock a la captura física |
| Equipo manual que parecía necesitar otra asignación | Mostrar referencias/acciones sin jerarquía confundía vinculación de inventario con capacidad de captura manual. La capacidad válida está en `can_prepare` y `tracks_individual_assets`, no en comprobar únicamente `product_id` | El checklist usa las capacidades del servidor. Equipo manual preparado no muestra Vincular; el individualizado ofrece selección manual de unidades y conserva validación de identidades |
| Demasiados formularios y acciones a la vista | Cada partida dibujaba cantidad, observación, sustitución, faltante, desmarcado e identidades simultáneamente | Filas por categoría; cantidad directa para parciales, confirmación rápida, estado compacto para preparados y acciones contextuales. Observaciones en modal/panel nativo |
| Decimales y marcadores sin significado | Interpolación directa de valores persistidos de precisión fija y unidades heredadas | Formateadores de presentación JS/Dart, con pruebas de decimales significativos y marcadores exactos. No cambian nombres ni precisión almacenada |
| Scroll/foco al guardar | Cada autoguardado volvía a ejecutar la carga completa de la vista | La respuesta del mismo servicio actualiza solo la fila guardada, resumen y contadores. Las demás filas conservan sus nodos; se restaura el foco de captura. Los modales existentes siguen recargando los datos al cerrar para reflejar cambios de permisos/estado |

La lista muestra estados físicos reales; las alertas de inventario no se convierten en faltantes físicos. Se conservan los controles de reservas, protección de stock, permisos, revisión del técnico y salida. El panel de pendientes identifica artículos por nombre, sin exponer IDs internos; los identificadores continúan en el detalle técnico/auditoría. Los pendientes de inventario aparecen como revisión necesaria, sin impedir el primer llenado físico.

## Interfaz y acciones

- Folio de preparación, evento, fecha, responsable y hora; hoja digital y documentos centralizados. El modal conserva técnico y horarios existentes.
- Estados independientes y panel de pendientes plegable con acceso a la partida, asignación, horario o consulta de existencias. Si hay filtros activos, Revisar partida los limpia antes de llevar al artículo.
- Búsqueda antes de la lista y chips Todos, Pendientes, Preparados, Parciales, Faltantes y Por revisar con contadores. Búsqueda/filtro conservados por usuario y evento.
- Filas sencillas de aproximadamente72px en escritorio; cantidades editables y textos largos crecen naturalmente. Controles de44px como mínimo, foco visible, menús nativos y cierre con Escape. Sin recortes de nombres.
- Para preparados se muestran estado/cantidad; edición, sustitución, faltantes, desmarcado, observaciones y consulta permanecen en el menú según capacidades. El icono de observaciones permite consultarlas. Consulta sin edición no muestra un formulario de guardado.
- Barra inferior compacta con Agregar, guardado y Finalizar; safe area y espacio final de scroll. Al enfocar una cantidad deja de superponerse; el modal nativo de Flutter ajusta el espacio del teclado.
- Flutter reutiliza el repositorio, outbox, controladores y permisos actuales: categorías, filtros, filas compactas, observaciones y edición en bottom sheet, selección manual/QR/NFC para activos. No duplica reglas de inventario.

## Verificación ejecutada

| Prueba | Resultado |
|---|---|
| Laravel: EventPreparationUxTest, EventTechnicianSheetTest y EventDepartureOperationsTest | 82 pruebas, 929 aserciones aprobadas; incluye equipo asignado frente a responsable explícito sin suplantación automática |
| Flutter completo | 254 aprobadas, 3 omitidas que requieren fixture conectado específico |
| Flutter focalizado: widgets operativos y formateador | 8 aprobadas; incluye teléfono/tableta con texto200%, observaciones ocultas/contextuales, revisión independiente y controles de cantidad |
| Flutter analyze | 34 avisos previos, sin errores nuevos; no se agregaron exclusiones |
| Formateador JS | Prueba Node aprobada: 1.000→1, 1.500→1.5, 0.001 y decimales grandes conservados, singular/plural y marcadores exactos |
| Vite | Build temporal aprobado; persiste advertencia de bundle superior a500kB |
| Compilaciones móviles | Android debug e iOS simulador arm64 compilados, sin distribución ni firma productiva |
| PHP Pint y diff | Formato aplicado a archivos PHP afectados y `git diff --check` limpio |
| Navegador real | 2/10/30/100 partidas en escritorio, iPad horizontal, iPad vertical y teléfono; sin desbordamiento horizontal. Texto200% verificado también en iPad |

El navegador opera contra Laravel real, con JS compilado, sesión/CSRF y base sintética. La autenticación de ese fixture sustituye al usuario para pruebas; no acredita login táctil en dispositivo. Conserva hashes de saldos y compara cantidades de movimientos, reservas y picking antes/después.

Recorrido probado: parcial3de5→4de5, se conservan las demás filas→modal de observaciones con dato anterior→edición y relectura→responsable ya asignado al evento precargado→guardar hora y volver a abrir con la misma hora→búsqueda persistente tras recarga→unidad manual con un toque→activo individual por código manual→faltante→pendiente→filtro con contador→PDF real descargable→historial mediante enlace directo. También se finaliza desde la UI un evento con inventario pendiente y se comprueba que la última partida de cien queda accesible sobre la barra. No cambia stock, reservas ni picking durante el recorrido.

Se conservan [resultados JSON](evidencia/aceptacion-ui.json), [escritorio](evidencia/preparacion-escritorio.png), [iPad horizontal](evidencia/preparacion-ipad-horizontal.png), [iPad vertical](evidencia/preparacion-ipad-vertical.png), [teléfono](evidencia/preparacion-movil.png), [100 partidas](evidencia/preparacion-100-escritorio.png) y [texto ampliado](evidencia/texto-ampliado-ipad.png). Solo datos sintéticos, sin manifiestos, tokens, claves ni bases de datos.

## Archivos de esta tarea

Laravel/web:

- `resources/js/event-preparation.js`: composición compacta, filas, menús, pendientes, filtros, guardado parcial y modales.
- `resources/js/preparation-format.js`: formato reutilizable de cantidades, unidades y fechas.
- `resources/css/event-preparation.css`: estilos acotados al checklist y responsive.
- `resources/views/panel/inventory/operations.blade.php`: encabezado único y espaciado sin duplicar.
- `resources/js/event-technician-sheet.js`: acceso directo al historial, evitando duplicar su sección al repetir acción.
- `app/Services/Inventory/EventPreparationOperations.php`: equipo ya relacionado al evento en el contrato; se conservan autorización, identidad y responsable explícito.
- `tests/Feature/Inventory/EventTechnicianSheetTest.php`: regresión de personal/responsable.
- `tests/Browser/{preparation-format.test.mjs,seed-preparation-redesign.php,preparation-redesign.test.mjs}`: formato y aceptación conectada de volúmenes/acciones.

Flutter:

- `lib/features/employee/material_control/presentation/{event_preparation_checklist,event_operation_detail,preparation_format}.dart`.
- `test/features/{event_operations_widgets,preparation_format}_test.dart`.

El workspace contiene cambios anteriores aún sin commit. Esta lista delimita la refactorización actual, sin atribuirle el resto del diff.

## Reproducir aceptación

Desde Laravel, PHP8.5 de Herd:

```sh
npm run build -- --outDir /private/tmp/psr-event-operations-build
# Crea siempre un fixture NUEVO; imprime su ruta de manifiesto.
"$PSR_PHP" tests/Browser/create-event-operations-fixture.php
# Establecer PSR_EVENT_FIXTURE_MANIFEST con la ruta temporal impresa.
"$PSR_PHP" tests/Browser/seed-preparation-checklist.php
"$PSR_PHP" tests/Browser/seed-preparation-redesign.php
"$PSR_PHP" -S 127.0.0.1:8797 tests/Browser/serve-event-operations.php
# En otra terminal, con el mismo manifiesto:
node tests/Browser/preparation-redesign.test.mjs http://127.0.0.1:8797 /private/tmp/psr-preparation-redesign-ui
node --test tests/Browser/preparation-format.test.mjs
```

La utilidad rechaza bases fuera de `/private/tmp`; no ejecutar contra la base local de negocio ni un servidor público. Detener el servidor al terminar. Los comandos completos de PHPUnit aislado y Flutter están en la [aceptación de hoja digital](../hoja-digital/ACEPTACION.md); en esta tarea no se repitió la suite Laravel completa, cuyo último resultado documentado incluye siete fallos previos ajenos a preparación.

Pendientes de entorno real: cámara/NFC y teclado iOS en hardware físico, VoiceOver/TalkBack, push real y sesión completa en dispositivo. Las pruebas de accesibilidad automatizadas y de texto ampliado no sustituyen una revisión con lector de pantalla. No se publicó ni se modificó producción.
