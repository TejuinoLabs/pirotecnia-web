# Arquitectura y flujos

## Identidad comercial y verificación

```mermaid
sequenceDiagram
  participant C as Cliente invitado o registrado
  participant V as WebsiteVerification
  participant R as CustomerIdentityResolver
  participant D as Clientes e índice de contactos
  C->>V: Correo y solicitud de código
  V-->>C: Código de un uso por canal existente
  C->>V: Código ligado a su sesión y propósito
  V->>R: Prueba de control válida
  R->>D: Buscar HMAC normalizado
  alt Varios clientes o vínculo conflictivo
    R-->>C: Elegibilidad pendiente de revisión
  else Contacto sin conflicto e índice listo
    R-->>C: Identidad reutilizable sin crear cuenta
  end
```

## Segmentación dinámica

```mermaid
flowchart LR
  V[Ventas completadas] --> I[Índice de partidas elegibles]
  X[Partidas reguladas o desconocidas] --> E[Excluidas]
  A[Cuenta y cliente comercial] --> F[Hechos actuales]
  G[Grupos autorizados] --> F
  U[Usos anteriores] --> F
  I --> F
  F --> S[CustomerSegmentEvaluator]
  S --> R[Cumple o no cumple con explicación privada]
```

## Esquema de condiciones

```mermaid
flowchart TD
  B[Constructor visual] --> T[Validación de campos tipos y operadores]
  T --> N{Nodo}
  N --> Y[Grupo Y: cumplen todas]
  N --> O[Grupo O: cumple alguna]
  N --> H[Hoja: campo comparación valor período]
  Y --> N
  O --> N
  H --> F[Hechos normalizados del servidor]
  F --> R[Resultado determinista]
  T -->|Esquema inválido| X[Error en español]
```

## Ciclo de la promoción

```mermaid
stateDiagram-v2
  [*] --> Borrador
  Borrador --> Programada: Publicar con inicio futuro
  Borrador --> Activa: Publicar vigente
  Programada --> Activa: Llega el inicio
  Activa --> Pausada: Pausar
  Programada --> Pausada: Pausar
  Pausada --> Activa: Publicar vigente
  Activa --> Vencida: Llega el fin
  Programada --> Vencida: Fin alcanzado
  Vencida --> Programada: Nueva versión y fechas futuras
```

## Publicación

```mermaid
flowchart LR
  C[Configuración versionada] --> P[Estado fechas y ubicación]
  P --> Q[Clasificación explícita vigente]
  Q --> D[Proyección pública sin datos privados]
  D --> L[Landing y banners]
  D --> K[Catálogo y carrito]
  D --> A[Cuenta]
  Q -->|No elegible o vencida| X[No publicar]
```

## Evaluación y cálculo

```mermaid
flowchart TD
  C[Carrito y contexto autorizado] --> S[Precios presentaciones y costos del servidor]
  S --> E[Excluir regulados desconocidos y costos no acreditados]
  E --> R[Reglas segmentos canal y horarios]
  R --> U[Límites y códigos]
  U --> P[Prioridad y política de acumulación]
  P --> M[Cálculo entero y margen mínimo]
  M --> A[Estimación visible]
  A --> F[Confirmación: reevaluar con bloqueos]
  F --> V[Venta existente y snapshot histórico]
```

## Canje

```mermaid
stateDiagram-v2
  [*] --> ElegibilidadPendiente: Sin prueba suficiente
  ElegibilidadPendiente --> Estimado: Identidad o beneficio público válido
  Estimado --> Estimado: Cambia carrito o configuración
  Estimado --> Confirmado: Venta confirmada en transacción
  Estimado --> [*]: Carrito abandonado sin consumo
  Confirmado --> Confirmado: Reintento idempotente
  Confirmado --> Cancelado: Cancelación total de venta
  Cancelado --> [*]: Conserva registro y uso limitado consumido
```

## Entidades

```mermaid
erDiagram
  clients ||--o{ promotion_contacts : contactos
  clients o|--o{ promotion_identities : resuelve
  clients ||--o{ promotion_group_members : grupos
  promotion_segments }o--o{ promotions : reglas_referenciadas
  products ||--o| promotion_items : clasificacion
  promotions ||--|{ promotion_versions : versiones
  promotions ||--o{ promotion_redemptions : usos
  sales ||--o{ promotion_redemptions : confirma
  sales ||--o| promotion_purchases : hecho_elegible
  promotion_identities o|--o{ promotion_purchases : historial
  promotion_identities o|--o{ public_catalog_requests : verifica
  promotions ||--o{ promotion_evaluations : diagnostico_sin_identidad
```
