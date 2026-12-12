# Contrataciones confirmadas y aprobación de solicitudes web — PUB-34

Decisión del propietario, 2026-12-12: las contrataciones capturadas desde el panel son confirmadas; una solicitud de la landing requiere aprobación o rechazo visible desde Eventos.

## Uso

1. Al guardar una contratación nueva desde el formulario administrativo queda `confirmed`, con auditoría. Se cubren Livewire, la captura administrativa operativa y la API heredada. Se conservan las validaciones de contrato, seguridad, permisos y anticipo configurado.
2. Eventos muestra la bandeja **Solicitudes de la landing**, con distintivo **Pendiente de aprobación**, fecha, cliente, ocasión y acciones. Su paginación es independiente del rango de la agenda para no ocultar solicitudes futuras. Solo usuarios con `events.manage` pueden consultar esta bandeja y decidir.
3. **Aprobar y crear evento** abre el formulario existente con nombre, teléfono, fecha, hora y recinto recibidos. Abrirlo no aprueba nada. El administrador revisa la información y completa el contrato real; no se inventan paquetes, importes ni ubicaciones faltantes. **Aprobar y crear evento confirmado** guarda y vincula un único evento confirmado.
4. **Rechazar** pide confirmación explícita, actualiza la solicitud conservando historial y no crea un evento ni reserva inventario. La referencia privada existente refleja el nuevo estado.
5. Una confirmación repetida sobre un evento ya confirmado responde correctamente sin duplicar efectos, para mantener compatibilidad con clientes internos que confirmaban después de crear.

## Disponibilidad y registros anteriores

El semáforo mantiene la fuente canónica: eventos confirmados, fecha comercial de México y umbrales configurados (predeterminados: amarillo desde 1, rojo desde 3). Una solicitud sin aprobar no aumenta ese conteo. Los ajustes manuales del calendario conservan su prioridad.

Para las contrataciones anteriores guardadas como `pending`, Eventos muestra **Confirmar N contrataciones anteriores** dentro del rango consultado. Se excluyen eventos vinculados a solicitudes web. La acción requiere `events.manage`, registra cada transición y procesa el lote atómicamente (hasta 200 registros). Reintentar un evento ya confirmado no duplica la operación. No se modifican registros reales al desplegar el código ni mediante consultas GET; se requiere ejecutar la acción después de revisar la agenda.

## Arquitectura y garantías

- `WebsiteEventRequest` sigue siendo la única fuente de las solicitudes. No se crean eventos operativos provisionales a partir de datos públicos incompletos.
- `WebsiteEventApproval` centraliza consulta, preparación, aprobación y rechazo; reutiliza `WebsitePlatformService::review` para historial, revisión y notificaciones existentes.
- La aprobación toma bloqueo de la solicitud y valida su revisión. Una pestaña antigua, solicitud rechazada, vencida o ya convertida no puede crear otro evento.
- Livewire mantiene bloqueados el ID y la revisión de origen. La creación, confirmación y vinculación comparten transacción. Si falla el anticipo u otro control de confirmación, se revierte también la creación y la solicitud permanece pendiente.
- `AdminEventService::transition` conserva permisos, restricciones por almacén, reglas financieras, conciliación y auditoría; las confirmaciones nuevas reutilizan esa transición. Errores de confirmación se muestran en el formulario.
- No se alteran esquemas, importes históricos, existencias ni el diseño de la landing.

## Diagramas

```mermaid
flowchart TD
    Panel[Captura administrativa] --> Datos[Revisión de contrato y validaciones existentes]
    Landing[Solicitud de la landing] --> Pendiente[Solicitud pendiente en Eventos]
    Pendiente -->|Rechazar| Historial[Estado rechazado e historial]
    Pendiente -->|Aprobar y crear| Formulario[Formulario existente con datos precargados]
    Formulario --> Datos
    Datos -->|Guardar válido| Confirmado[Evento confirmado]
    Confirmado --> Vincular[Vincular solicitud si existe]
    Confirmado --> Semaforo[Conteo de disponibilidad]
    Datos -->|Falla| Revertir[Revertir creación y conservar solicitud pendiente]
```

```mermaid
classDiagram
    EventController --> WebsiteEventApproval
    EventForm --> WebsiteEventApproval
    EventForm --> AdminEventService
    CreateEvent --> AdminEventService
    OperationalInventoryController --> AdminEventService
    WebsiteEventApproval --> WebsiteEventRequest
    WebsiteEventApproval --> WebsitePlatformService
    WebsitePlatformService --> AuditService
    PublicAvailability --> Event
```

```mermaid
flowchart LR
    Cliente --> Solicitar[Solicitar evento sin confirmarlo]
    Gestor[Usuario con events.manage] --> Revisar[Revisar solicitudes en Eventos]
    Gestor --> Aprobar[Aprobar mediante captura del contrato]
    Gestor --> Rechazar[Rechazar con historial]
    Gestor --> Regularizar[Confirmar contrataciones anteriores revisadas]
```

## Pruebas y aceptación

- `WebsiteEventApprovalTest`: alta administrativa confirmada, 1 evento amarillo / 5 rojos, solicitud visible sin evento ni reserva, precarga, aprobación y vínculo, reintento sin duplicados, rechazo autorizado/versionado, atomicidad de regularización excluyendo solicitudes web y reversión al fallar un anticipo requerido.
- Regresión de capturas Livewire, API operativa y API heredada: todas guardan eventos confirmados.
- Regresión de edición, asignaciones, cancelación, reapertura, inventario, contratos, portal y privacidad.
- `tests/Browser/event-approval.test.mjs`: ocho escenarios (bandeja y aprobación) en escritorio 1280×800, iPad vertical/horizontal y teléfono. Verifica distintivos, acciones, foco, regularización visible y ausencia de desbordamiento de página. Capturas en `evidencia/`.
- Los escenarios visuales usan exclusivamente `/private/tmp/psr-website-platform.sqlite`; preparar con `seed-website-platform.php` y `seed-event-approval.php`, servir con `serve-website-platform.php`. El segundo seed imprime el ID sintético de solicitud; puede indicarse al runner mediante `PSR_WEBSITE_REQUEST_ID`. No son scripts de producción.

Suite completa: **630 pruebas / 6,568 aserciones**, sin fallos. Pruebas enfocadas de aprobación: 5 / 51 aserciones. Compilación Vite, Blade y `git diff --check` correctos. Implementación local; despliegue y regularización de contrataciones reales pendientes de operación.
