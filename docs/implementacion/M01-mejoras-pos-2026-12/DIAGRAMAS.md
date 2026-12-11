# Diagramas — mejoras POS

## 1. Navegación

```mermaid
flowchart LR
  Modulos[Mis módulos] --> POS[Punto de venta]
  POS --> Catalogo[Catálogo interno]
  POS --> Carrito[Venta actual]
  POS --> Recuperar[Venta pendiente]
  POS --> Suspendidas[Ventas suspendidas]
  Carrito --> Precio[Editar precio]
  Carrito --> Presentacion[Cambiar presentación]
  POS --> Solicitudes[Solicitudes públicas]
  POS --> Config[Catálogo público y entrega: administrador]
  Modulos --> Comercial[Comercial: cuenta y entregas]
  Comercial --> Valoracion[Asignar precios pendientes]
```

## 2. Consignación sin precio

```mermaid
flowchart TD
  Partida[Artículo identificado y autorizado] --> Precio{Precio disponible?}
  Precio -->|Sí| Conservar[Conservar precio de la presentación]
  Precio -->|No| Pendiente[Precio e importe nulos]
  Pendiente --> Solo[Habilitar únicamente consignación]
  Solo --> Identidad{Cliente o responsable identificado?}
  Identidad -->|No| Corregir[Solicitar identificación]
  Identidad -->|Sí| Validar[Validar temporada, permisos, documentos y stock]
  Conservar --> Validar
  Validar --> Confirmar[Confirmación transaccional e idempotente]
  Confirmar --> Movimiento[Registrar entrega física y conciliaciones existentes]
  Confirmar --> Estado[Valoración pendiente o parcial; importe conocido]
```

## 3. Valoración diferida

```mermaid
flowchart TD
  Detalle[Entrega confirmada en consignación] --> Permiso{Permiso prices sobre la cuenta?}
  Permiso -->|No| Denegar[Denegar servidor]
  Permiso -->|Sí| Capturar[Capturar uno o varios precios faltantes y motivo]
  Capturar --> Version[Validar revisión e idempotencia]
  Version --> Bloquear[Bloquear cuenta, entrega y partidas]
  Bloquear --> Guardar[Valorar partidas nulas y registrar auditoría]
  Guardar --> Resumen[Recalcular importe conocido y estado de valoración]
  Resumen --> Temporada[Actualizar proyección de temporada, conservando abonos]
  Guardar --> Preservar[Conservar recibo original, stock y matriz global]
```

## 4. Persistencia por dispositivo

```mermaid
flowchart LR
  Web[UUID persistente del navegador] --> Header[X-POS-Device]
  Flutter[UUID persistente de instalación] --> Header
  Sesion[Usuario autenticado] --> Scope[Propietario y dispositivo]
  Header --> Scope
  Scope --> Acceso[Permisos y punto de venta autorizado]
  Acceso --> Activa[Clave activa única]
  Activa --> Revision[Guardado por revisión y request_id]
  Revision --> BD[(pos_drafts y partidas)]
  Legado[Carrito sin device_id] --> Explicito[Reclamación explícita del propietario]
  Explicito --> BD
```

## 5. Recuperación al entrar

```mermaid
flowchart TD
  Entrar[Entrar al POS] --> Consultar[Consultar carrito del usuario y dispositivo]
  Consultar --> Existe{No vacío y editable?}
  Existe -->|No| Trabajo[Continuar sesión]
  Existe -->|Sí| Modal[Tienes una venta pendiente]
  Modal --> Continuar[Continuar venta anterior]
  Modal --> Suspender[Conservar suspendida y abrir otra]
  Modal --> Confirmacion{Confirmar descarte?}
  Modal --> Cancelar[Volver a módulos sin cambiar borrador]
  Confirmacion -->|Sí| Auditar[Cancelar borrador y conservar auditoría]
  Confirmacion -->|No| Modal
  Continuar --> Trabajo
  Suspender --> Trabajo
  Auditar --> Trabajo
```

## 6. Ciclo de suspendidas

```mermaid
stateDiagram-v2
  [*] --> Abierta
  Abierta --> Suspendida: suspender
  Suspendida --> Abierta: restaurar sin otra activa
  Abierta --> CobroPendiente: confirmar solicitud
  CobroPendiente --> Confirmada: confirmación servidor
  CobroPendiente --> Abierta: rechazo comercial conocido
  Abierta --> Cancelada: descarte confirmado
  Suspendida --> Cancelada: descarte confirmado
  Confirmada --> [*]
  Cancelada --> [*]
```

## 7. Solicitud pública

```mermaid
stateDiagram-v2
  [*] --> Recibida
  Recibida --> EnRevision: tomar o asignar responsable
  EnRevision --> PendienteInformacion
  PendienteInformacion --> EnRevision
  EnRevision --> RevisionConfirmada: revisión administrativa autorizada
  RevisionConfirmada --> Preparando: preparar un borrador suspendido
  Preparando --> Lista
  Lista --> Completada: recogida revisada
  Lista --> EntregaAutorizada: autorización independiente
  EntregaAutorizada --> Completada
  EnRevision --> Rechazada
  Recibida --> Cancelada
  Preparando --> Cancelada
```

## 8. Notificaciones

```mermaid
sequenceDiagram
  participant Cliente
  participant Catalogo as API pública
  participant BD
  participant POS as Web o Flutter
  Cliente->>Catalogo: Solicitud con UUID y consentimiento
  Catalogo->>BD: Transacción: solicitud cifrada y notificaciones durables
  Catalogo-->>Cliente: Referencia, sin venta confirmada
  loop Cada 5 segundos, durante sesión activa
    POS->>Catalogo: Bandeja autenticada y contador
    Catalogo->>BD: Consultar solicitudes persistidas
    Catalogo-->>POS: Contador y página de registros
  end
  POS->>POS: Actualizar contador y sonido si está habilitado
  POS->>Catalogo: Tomar solicitud con revisión
  Catalogo->>BD: Bloquear y asignar responsable
```

## 9. Estados comerciales independientes

```mermaid
flowchart TD
  Operacion[Entrega comercial] --> Estado[Estado operativo: borrador, pendiente o confirmada]
  Operacion --> Valoracion[Estado de precio: pendiente, parcial o valorada]
  Operacion --> Dinero[Abonos y saldo de temporada]
  Valoracion --> Conocido[Importe confirmado conocido y partidas pendientes]
  Dinero --> Liquidacion[Entregado valorado menos devoluciones menos abonos]
  Conocido --> Liquidacion
  Liquidacion --> Cierre{Sin precios, incidencias ni conciliaciones pendientes?}
  Cierre -->|Sí| Snapshot[Cierre autorizado con snapshot]
  Cierre -->|No| Revision[Continuar revisión]
```

## 10. Relaciones

```mermaid
erDiagram
  users ||--o{ pos_drafts : propietario
  inventory_locations ||--o{ pos_drafts : contexto
  pos_drafts ||--o{ pos_draft_items : contiene
  pos_drafts ||--o| pos_checkouts : confirma
  products ||--o{ product_presentations : presenta
  product_presentations ||--o{ price_list_items : precios_por_tipo
  client_types ||--o{ price_list_items : tipo_real
  pos_checkouts ||--o{ commercial_operations : documentos
  commercial_operations ||--o{ commercial_lines : entrega
  commercial_seasons ||--o{ commercial_operations : temporada
  products ||--o| public_catalog_entries : autorizacion_publica
  public_catalog_requests o|--o| pos_drafts : prepara_una_vez
  users ||--o{ public_catalog_requests : responsable
  users ||--o{ notifications : avisos
  pos_drafts {
    string uuid
    int owner_id
    string device_id
    string active_device_key
    int revision
  }
  commercial_lines {
    int operation_id
    int quantity_milli
    int unit_price_cents_nullable
    int amount_cents_nullable
  }
  public_catalog_requests {
    string uuid
    string reference
    string customer_encrypted
    json items
    json delivery_quote
    int revision
  }
```

## 11. Clases y responsabilidades

```mermaid
classDiagram
  class CashierController
  class PosDraftService {
    current()
    open()
    save()
    suspend()
    resume()
    claim()
    confirm()
  }
  class PosDraftPresenter {
    present()
  }
  class PosPriceService {
    offer()
    defaultClientTypeId()
  }
  class PosCustomerService {
    search()
    phoneKey()
    save()
  }
  class DeferredPricingService {
    assign()
  }
  class OperationService
  class SeasonService
  class PublicCatalogService {
    catalog()
    receive()
    review()
    assign()
    convert()
    reviewDelivery()
  }
  class DeliveryFeeService {
    quote()
    reviewedQuote()
  }
  CashierController --> PosDraftService
  CashierController --> PosCustomerService
  PosDraftService --> PosDraftPresenter
  PosDraftService --> PosPriceService
  DeferredPricingService --> OperationService
  OperationService --> SeasonService
  PublicCatalogService --> PosDraftService
  PublicCatalogService --> PosPriceService
  PublicCatalogService --> DeliveryFeeService
```

## 12. Secuencia de confirmación y valoración

```mermaid
sequenceDiagram
  actor Vendedor
  participant UI as POS web o móvil
  participant Borrador as PosDraftService
  participant Checkout as PosCheckoutService
  participant Operacion as OperationService
  participant Valorar as DeferredPricingService
  participant BD
  Vendedor->>UI: Confirmar consignación con precio pendiente
  UI->>Borrador: Guardar UUID, revisión, partidas y responsable
  Borrador->>BD: Guardado optimista por dispositivo
  UI->>Borrador: Confirmar misma operación
  Borrador->>Checkout: Validar y crear entrega única
  Checkout->>Operacion: Entrega con precios nulos reales
  Operacion->>BD: Movimiento físico, líneas y recibo inmutable
  Checkout-->>UI: Comprobante e importe conocido
  Vendedor->>Valorar: Precios faltantes, revisión, UUID y motivo
  Valorar->>BD: Bloquear y valorar; auditar
  Valorar-->>UI: Nuevo importe conocido; mismos pagos y movimientos
```
