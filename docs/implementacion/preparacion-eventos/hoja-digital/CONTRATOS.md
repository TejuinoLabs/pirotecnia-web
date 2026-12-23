# Contratos y archivos de la hoja digital

## Rutas

Prefijo API `/api`, autenticación existente y respuestas privadas; la proyección también está registrada bajo `/inventory/operations/` para el panel con sesión/CSRF. El servicio aplica pertenencia, ámbitos de almacén y permiso por acción, incluidos archivos y replay.

| Método | Ruta relativa | Uso |
|---|---|---|
| GET | `events/{event}/preparation?physical_only=1` | Checklist y huella vigente por partida; conserva contrato anterior |
| POST | `events/{event}/preparation/items/{requirement}/capture` | Captura idempotente por partida para sincronización móvil |
| GET | `events/{event}/technician-sheet` | Ambas revisiones, permisos efectivos y estado derivado |
| GET | `events/{event}/technician-sheet/history` | Historial paginado y autorizado |
| POST | `events/{event}/technician-sheet/preparation/{origin}/attachments` | Evidencia privada del primer llenado |
| POST | `events/{event}/technician-sheet/handoff-items/{origin}/attachments` | Evidencia privada de la entrega/revisión |
| GET | Las dos rutas de archivos anteriores con sufijo `/{attachment}` | Descarga privada; metadatos incluidos en la proyección de la hoja |
| GET web | `/events/{event}/technician-sheet` | Sección interactiva de la hoja; no una descarga directa |

Se reutilizan `events/{event}/preparation/operations/{action}`, `event-departures/{departure}/{action}` (`receive`, `correct_delivery`, pase y salida), documentos, kits, recolecciones y demás contratos descritos en [operación integrada](../operacion-integrada/CONTRATOS.md). No hay otro endpoint que confirme inventario al marcar Listo.

Captura por partida (UUID nuevo para una intención nueva; mismo UUID y payload al reintentar la misma):

```json
{
  "request_id": "e3e01e0a-0f45-48c5-bbaf-27feb74fdbdc",
  "status": "ready",
  "quantity": "2.000",
  "notes": "Falta un radio",
  "expected_fingerprint": "<sha256 de 64 caracteres recibido del servidor>"
}
```

Admite `product_id`, `asset_ids` o `asset_codes` según las reglas existentes; cantidades de hasta tres decimales, notas hasta 2000 caracteres. La respuesta contiene `data` con preparación actual y `operation_id` igual al UUID aceptado. Se usa la huella de esa partida, no una versión global que haga competir partidas independientes. El endpoint anterior conserva su contrato; el nuevo traduce conflictos de negocio de captura a HTTP409.

La hoja devuelve `data.event`, `sheet` (folio, estado, versión, revisión de almacén, progreso de ambos), `requirements`, `handoffs.items` (cantidades independientes, notas, autores, fechas, revisiones, diferencia, `can_review`, evidencias), salida, kits, saldo solo autorizado, `allowed_actions` y advertencias. Las cantidades recibidas nulas son pendientes; nunca se completan con las entregadas. `sheet.version` incorpora versiones de preparación, salida y evidencias.

Recepción reutiliza `receive` con `expected_version`, `handoff_id` e `items` explícitos (`item_id`, `quantity`, `condition`, `notes`, identidades cuando correspondan). Corrección incluye motivo y solo las partidas afectadas. Versiones anteriores quedan en auditoría; no se altera una confirmación no afectada.

HTTP401: falta sesión; HTTP403/404: acción o recurso fuera del alcance; HTTP409: fuente modificada, versión/UUID en conflicto, requiere intervención; HTTP422: entrada inválida. El cliente no convierte automáticamente un UUID con contenido distinto en otra escritura. Los archivos usan versión y confirmación exacta, sin rutas públicas. Consultar también los códigos de error de operación integrada.

## Capacidades

Las siguientes claves tienen prefijo `events.preparation.`:

| Claves | Compatibilidad con permiso anterior |
|---|---|
| `view`, `start`, `edit`, `quantities`, `availability`, `shortages`, `notes`, `equipment`, `kits`, `extras`, `finalize`, `history`, `documents` | `events.prepare` |
| `deliver`, `differences` | `inventory.dispatch` |
| `collect`, `intake` | `inventory.return` |

Además, `events.sheet.view` y `events.sheet.review` derivan de `mobile.receive`. Son 19 capacidades registradas. Un permiso granular puede concederse sin el antiguo; `view` sin edición funciona como consulta. La expansión de compatibilidad no vence denegaciones explícitas: negar una capacidad la retira; negar el permiso antiguo retira sus capacidades derivadas incluso para perfiles amplios. No se escriben concesiones automáticas nuevas sobre roles personalizados.

El rol de almacén ya existía (`warehouse_manager`), con ámbito de almacén obligatorio. Los técnicos requieren pertenencia efectiva al evento y ser su responsable para la recepción. La identidad autenticada firma sus actos; no existe selector para suplantar al otro responsable.

## Offline y notificaciones

El repositorio móvil existente conserva snapshots, borradores y outbox por cuenta. Cada captura del checklist usa una cola por ruta de partida; error incierto conserva UUID/cuerpo, conflicto conserva captura y exige comparación/corrección expresa. Una corrección aceptada crea otra intención con nuevo UUID. Evidencias pendientes siguen cifradas y aisladas. Ni notificación ni lectura de caché autorizan una salida o cambian custodia.

Se reutiliza el servicio de notificaciones; asignación, finalización, entrega/revisión, diferencias, corrección y nueva revisión abren el registro operativo. Dedupe por acción, evento, revisión y destinatario. Devoluciones conservan los avisos de operación integrada. Los tests no envían push real.

## Archivos de esta ampliación

Backend Laravel:

- `app/Services/Events/EventTechnicianSheet.php`: proyección, estados, diferencias, historial, invalidación afectada, notificaciones.
- `app/Http/Controllers/{API,Panel}/EventTechnicianSheetController.php`, `routes/{inventory_api,web}.php`: entradas autorizadas.
- `app/Services/Authorization/{PreparationPermissions,PermissionCatalog,AuthorizationService}.php`, `AuthorizationBoundary`, `config/authorization.php`: capacidades y compatibilidad.
- `EventPhysicalPreparation`, `EventPreparationOperations`, `EventPreparationConfirmation`, `EventPreparationBoard`: primer llenado, sello, filtros, permisos y procedencia.
- `EventHandoffService`, `EventDepartureService`, `EventCollectionService`: segunda revisión, correcciones y guardas de inventario.
- `EventOperationEvidenceController`, `MobileAttachmentService`: autorización y versiones de evidencia.
- `EventPdfDocument`, `EventOperationDocumentService`, `resources/views/pdf/event-operations/{digital-sheet,requirements,document}.blade.php`: proyección, preliminar/validada y revisiones.
- `resources/js/{event-technician-sheet,event-preparation,inventory-panel}.js`, vistas de inventario y eventos: hoja interactiva y acceso.
- Migración `2027_01_10_000001_extend_digital_technician_sheet.php`.
- `tests/Feature/Inventory/EventTechnicianSheetTest.php` y regresiones existentes; `tests/Browser/{seed-technician-sheet.php,technician-sheet.test.mjs,rehearse-event-operation-migrations.php}`.

Flutter, bajo `lib/features/employee/material_control/`:

- `presentation/event_preparation_checklist.dart`: captura nativa por partida y autoguardado.
- `presentation/event_technician_sheet_view.dart`: segunda revisión independiente y consulta de ambas.
- `presentation/{event_operation_detail,event_operations_screen}.dart`: integración, filtros y navegación.
- `data/material_control_repository.dart`: contratos de hoja, captura y evidencias, reemplazo explícito de conflictos.
- Navegación autorizada y detalle de evento existentes: acceso según permisos, conservando eventos/ganancias.
- `test/features/{digital_technician_sheet_connected,event_operations_widgets}_test.dart`: recorrido conectado y regresión de interfaz.

El directorio de trabajo contiene también cambios de tareas previas; este inventario describe la ampliación y sus puntos de integración, no pretende atribuirle todo el diff local.
