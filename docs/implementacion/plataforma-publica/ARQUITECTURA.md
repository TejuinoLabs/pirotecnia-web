# Plataforma pública y portal de clientes

> Antecedente del alcance parcial. La especificación vigente, su implementación y sus límites están en [prompt completo](prompt-completo/IMPLEMENTACION.md) y [diagramas actualizados](prompt-completo/DIAGRAMAS.md).
Fecha: 2026-12-11. Especificación: adjunto «Public Website and Customer Portal» del propietario.

## Auditoría previa y decisiones

Laravel 12, PHP 8.5, Livewire 4, Alpine 3, Tailwind 4; autenticación web por sesión y autorización central `AuthorizationService`. No se encontraron AGENTS.md aplicables ni la skill `tejuinolabs-engineering-standards`. Se reutilizan laravel-expert y laravel-ui-auditor.

Existen sitio editorial, CMS con versiones/aprobaciones, medios privados con publicación explícita, catálogo público, solicitudes de productos y seguimiento por token. Clientes (`clients`), cuentas (`users`), eventos (`events`), ventas y contratos ya son entidades canónicas. No existe portal de clientes ni vínculo uniforme entre clientes y eventos heredados. No se inferirá titularidad por nombre, teléfono o correo.

El propietario confirmó: vinculación de cuenta a cliente por administrador; calendario público de disponibilidad revisada, sin detalles operativos ni reserva automática. Los contenidos regulatorios requieren evidencia y aprobación del CMS. Correos y días habituales siguen pendientes; no se inventan. Los medios se cargan desde el panel.

## Fases de implementación

1. Extender el CMS existente y cargar los datos corporativos como borradores auditados, sin reemplazar contenido editado ni publicar automáticamente.
2. Recibir solicitudes de servicios de eventos con idempotencia, consentimiento y seguimiento privado; vincularlas a clientes/eventos existentes mediante revisión autorizada.
3. Publicar disponibilidad editorial y habilitar portal con autenticación existente y acceso explícito/revocable a registros canónicos.
4. Incorporar métricas agregadas, panel operativo y pruebas funcionales, de autorización y visuales.

## Límites y riesgos

Las migraciones son aditivas; no transforman eventos, clientes, ventas o contratos históricos. Las solicitudes no crean reservas, eventos, pagos ni contratos automáticamente. La disponibilidad publicada no equivale a capacidad operativa ni confirma contratación. Los roles existentes conservan autorización del servidor; el cliente autenticado no recibe permisos del ERP por acceder al portal.

Los eventos visibles requieren concesión explícita al cliente. Revocar un vínculo elimina acceso futuro desde el portal; los enlaces de contrato ya emitidos conservan su mecanismo existente y no sustituyen al portal autenticado. El seguimiento anónimo solo muestra estados y fecha solicitada, sin PII ni documentos. Las métricas cuentan vistas agregadas, no visitantes únicos; no guardan IP, cookies, usuarios ni URLs con parámetros.

```mermaid
flowchart LR
  Web[Sitio público y catálogo] --> CMS[Revisiones publicadas del CMS]
  Web --> Solicitud[Solicitud de servicio]
  Solicitud --> Revision[Revisión autorizada]
  Revision --> Clientes[Clientes existentes]
  Revision --> Eventos[Eventos existentes]
  Admin[Administrador] --> Acceso[Vínculos de acceso revocables]
  Portal[Portal autenticado] --> Acceso
  Acceso --> Clientes
  Acceso --> Eventos
  Portal --> Contrato[Contrato existente]
  Web --> Metricas[Métricas diarias agregadas]
```

## Navegación

```mermaid
flowchart TD
    Inicio[Inicio institucional] --> Catalogo[Catálogo existente]
    Inicio --> Formulario[Solicitar evento]
    Inicio --> Calendario[Fechas revisadas]
    Inicio --> Cuenta[Mi cuenta]
    Formulario --> Seguimiento[Seguimiento por enlace privado]
    Cuenta --> Login[Login existente]
    Login --> Solicitudes[Mis solicitudes]
    Login --> MisEventos[Eventos autorizados]
    MisEventos --> PDF[Contrato PDF existente]
    Panel[Panel administrativo] --> Bandeja[Solicitudes del sitio]
    Panel --> Editorial[CMS existente]
    Editorial --> Corp[Borradores corporativos]
    Panel --> Permisos[Accesos y revocaciones]
    Panel --> RevisionFechas[Revisar disponibilidad]
    Panel --> Estadisticas[Métricas agregadas]
```

## Flujo y aislamiento

```mermaid
flowchart TD
    Visitante[Visitante envía datos y consentimiento] --> Validar[Validación, CSRF y límite de frecuencia]
    Validar --> UUID{UUID existente}
    UUID -->|Mismo cuerpo| Recuperar[Devolver la misma solicitud]
    UUID -->|Cuerpo diferente| Conflicto[Conflicto sin sobrescritura]
    UUID -->|Nuevo| Guardar[Guardar recepción cifrada]
    Guardar --> Revisar[Revisión autorizada con control de versión]
    Revisar --> Vincular[Vincular cliente y evento existentes]
    Vincular --> Autorizar[Conceder acceso explícito al evento]
    Autorizar --> Portal[Consultar mediante sesión activa]
    Portal --> Vigente{Cliente y vínculo vigentes}
    Vigente -->|Sí| Proyectar[Mostrar proyección del evento o PDF]
    Vigente -->|No| Denegar[Denegar sin datos ajenos]
```

## Componentes y relaciones

```mermaid
classDiagram
    WebsitePlatformController --> WebsitePlatformService
    WebsitePlatformAdminController --> WebsitePlatformService
    WebsitePlatformAdminController --> CorporateWebsiteSeed
    CorporateWebsiteSeed --> WebsiteContentService
    WebsiteContentService --> WebsiteContent
    PublicWebsiteService --> WebsiteContent
    WebsiteContent --> WebsiteRevision
    WebsitePlatformService --> WebsiteEventRequest
    WebsitePlatformService --> AuthorizationService
    WebsitePlatformService --> AuditService
    WebsiteEventRequest --> User : usuario opcional
    WebsiteEventRequest --> Clients : vinculación revisada
    WebsiteEventRequest --> Event : evento existente
    User --> WebsiteCustomerLink : concesión revocable
    WebsiteCustomerLink --> Clients
    Clients --> WebsiteEventAccess : concesión revocable
    WebsiteEventAccess --> Event
```

`WebsiteCustomerLink` y `WebsiteEventAccess` representan relaciones de acceso persistidas, no nuevos modelos de dominio ni fuentes de verdad de clientes o eventos. Las consultas usan las tablas existentes; no se añaden clases Eloquent innecesarias para esas relaciones simples.

## Casos de uso

```mermaid
flowchart LR
    Visitante((Visitante)) --> Informacion[Consultar información publicada]
    Visitante --> Consultar[Consultar fechas revisadas]
    Visitante --> Solicitar[Solicitar servicio profesional]
    Visitante --> Seguir[Seguir solicitud con enlace privado]
    Cliente((Cliente autenticado)) --> Propias[Consultar solicitudes propias]
    Cliente --> Eventos[Consultar eventos autorizados]
    Cliente --> Contrato[Consultar contrato existente]
    Responsable((Responsable autorizado)) --> Atender[Revisar y vincular solicitudes]
    Admin((Administrador autorizado)) --> Editar[Preparar, revisar y publicar contenido]
    Admin --> Disponibilidad[Revisar disponibilidad editorial]
    Admin --> Acceso[Conceder y revocar acceso]
    Admin --> Metricas[Consultar métricas agregadas]
```

## Correspondencia de rutas

| Ruta anterior | Resultado |
| --- | --- |
| `/` | Conservada; extiende la proyección del CMS sin publicar borradores |
| `/catalogo` | Conservado catálogo y carrito de solicitud, exclusivamente precio público |
| `/pedido/{token}` | Conservado seguimiento de solicitudes de productos |
| `/settings/website` | Conservado editor; secciones corporativas y acceso a herramientas nuevas |
| `/panel/events` | Conservado módulo operativo de eventos, sin duplicarlo |
| `/contratos/{token}` | Conservados enlaces de contrato existentes y sus reglas |
| Login, logout y legales | Rutas conservadas; cuenta sin permisos ERP llega al portal |
| Sin equivalente anterior | `/eventos/solicitar`, `/eventos/seguimiento/{token}`, `/disponibilidad`, `/mi-cuenta` y `/panel/website` |
