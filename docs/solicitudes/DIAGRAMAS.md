# Flujos de solicitudes y POS

## Ciclo del cliente

```mermaid
flowchart LR
  A[Carrito privado] -->|Enviar solicitud| C[Recibida]
  A -->|Pedir ayuda explícita| B[Borrador compartido]
  B -->|Cliente envía a revisión| C
  C --> D[Revisión administrativa]
  D --> E[Confirmada]
  D --> F[Información pendiente o rechazo]
  E --> G[Preparación y revisiones de entrega]
  G --> H[Finalizada]
```

## Propuesta y aceptación

```mermaid
flowchart TD
  O[Original inmutable] --> P[Propuesta versionada con motivo]
  P --> R[Cliente revisa antes y después]
  R -->|Pide cambios| P
  R -->|Acepta versión exacta| A[Aceptación con fecha]
  A -->|Productos o tarifa cambian| I[Invalidar aceptación y autorización de entrega]
  I --> P
  A --> V[Revisiones y permisos administrativos independientes]
```

## Arquitectura del borrador compartido

```mermaid
flowchart LR
  CP[Carrito privado cliente] -->|Ayuda explícita| S[Solicitud individual]
  CE[Cliente verificado] --> C[Interfaz de colaboración]
  EM[Empleado autorizado] --> C
  C --> API[CollaborationController]
  API --> R[RequestCollaboration]
  R --> DB[(Snapshots y actividades cifradas)]
  POS[Carrito POS por cuenta y dispositivo] --> PS[Servicios POS existentes]
  SU[Ventas suspendidas] --> PS
  R -. sin acceso a carritos privados .-> PS
```

La línea discontinua representa una frontera: sincronizar no llama checkout.

## Sincronización privada

```mermaid
sequenceDiagram
  participant C as Cliente verificado
  participant A as API privada
  participant D as Base de datos
  participant E as Empleado
  C->>A: SSE con sesión y cursor
  A->>D: Consultar versión
  A-->>C: revision o heartbeat; cerrar respuesta
  E->>A: Proponer con revisión y UUID
  A->>D: Bloquear solicitud y colaboración
  A->>D: Guardar versión y actividad; commit
  A-->>E: Estado guardado
  C->>A: Reconectar SSE tras 2,5 segundos
  A-->>C: revision nueva
  C->>A: GET estado autorizado
  A-->>C: Comparación y actividad
```

## Conflictos y reintentos

```mermaid
flowchart TD
  L[Captura local] --> U[Enviar revisión y UUID]
  U -->|Misma versión| G[Guardar una vez]
  U -->|Respuesta perdida| T[Reintentar misma UUID y contenido]
  T --> G
  U -->|409| C[Conservar captura y mostrar actualización remota]
  C -->|Decisión explícita| R[Usar versión guardada]
  C -->|Conservar captura| N[Revisar sobre nueva versión]
  N --> U
  G --> S[Sincronizado]
```

## Notificaciones

```mermaid
flowchart LR
  E[Solicitud o respuesta] --> DB[(Aviso persistente por usuario)]
  DB --> C[Contadores cada cinco segundos]
  C --> V[Aviso visual sin modal]
  C --> L[Web Lock entre pestañas]
  L -->|Gesto y permiso| A[Audio o aviso del navegador]
  V --> R[Marcar leído]
  R --> I[Solicitud conserva su estado]
  DB --> T[Scheduler detecta espera sin responsable]
  T -->|Clave por período| DB
```

## Búsqueda POS

```mermaid
flowchart LR
  I[Input con foco estable] --> D[Debounce 150 ms]
  D --> A[Cancelar transporte anterior]
  A --> API[API de caja autorizada]
  API --> P[Permisos evaluados una vez por respuesta]
  P --> S[ProductSearch y ranking existente]
  S --> R[Relaciones con columnas necesarias]
  R --> J[Serializar resultados acotados]
  J --> G[Comprobar generación actual]
  G --> V[Actualizar resultados sin remontar input]
```

## Relaciones

```mermaid
erDiagram
  PUBLIC_CATALOG_REQUESTS ||--o| PUBLIC_REQUEST_COLLABORATIONS : contexto
  PUBLIC_CATALOG_REQUESTS ||--o{ PUBLIC_REQUEST_ACTIVITIES : historial
  PUBLIC_CATALOG_REQUESTS ||--o{ PUBLIC_REQUEST_ACCESS_CHALLENGES : verifica
  USERS o|--o{ PUBLIC_REQUEST_ACTIVITIES : autor_empleado
  USERS ||--o{ NOTIFICATIONS : destinatario
  PUBLIC_REQUEST_COLLABORATIONS {
    int request_id
    int revision
    text original_snapshot
    text snapshot
    int proposal_revision
    int accepted_revision
    int customer_read_revision
    datetime accepted_at
  }
  PUBLIC_REQUEST_ACTIVITIES {
    int request_id
    int revision
    uuid operation_id
    string payload_hash
    text payload
  }
```

## Permisos y estados independientes

```mermaid
flowchart TD
  C[Sesión de cliente con acceso temporal a solicitud] --> CC[Comentar, proponer, aceptar propuesta del equipo]
  U[Empleado con sales.record_own] --> R[Leer solicitud y canal privado]
  U --> A{Sin responsable o asignada a él}
  A -->|Sí| P[Comentar, pedir información, proponer]
  A -->|No| B[403; reasignación por flujo autorizado]
  CC --> V[Estado de aceptación independiente]
  P --> V
  V --> G[Guardas de propuesta vigente y borrador enviado]
  G --> AD[Permisos y revisiones administrativas existentes]
  N[Leer aviso] --> NL[Solo estado de lectura]
  S[Conexión o desconexión] --> SL[Solo estado de sincronización]
```
