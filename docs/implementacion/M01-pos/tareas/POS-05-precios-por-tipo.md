# POS-05 / POS-16 — Precio por presentación y tipo real

- Estado: PARCIAL global; matriz/contado implementados y probados; selección de cliente registrado y relación persistente cliente→tipo aún pendientes.
- Fecha: 2026-12-06. Canales: Laravel/web/Flutter. Sin commit ni despliegue.
- Dependencias: ClientType real, ProductPresentation y permisos existentes ampliados con capacidades específicas.

## 1. Problema anterior

El POS utilizaba tarifas unit/package/wholesale_package/distributor sin consultar el tipo de cliente. price_lists y price_list_items existían vacíos y sin integración. Un vendedor necesitaba products.manage para negociar un precio de la venta.

## 2. Alcance

Se consultan IDs/nombres de client_types, sin fijar catálogo ni tipo predeterminado. El tipo se selecciona explícitamente en el carrito; si existen tipos configurados el borrador no puede confirmarse sin selección. Cambiarlo marca todas las partidas pendientes y recupera sus precios de referencia para revisión; no hereda excepciones manuales. No modifica el tipo persistente de un cliente registrado (DP-03 no activada).

PosPriceService reutiliza price_lists y price_list_items, con client_type_id nullable e índice único (client_type_id, product_presentetion_id), conservando la errata histórica del campo. No crea tipos/listas por puesto. Filas nuevas identificadas por client_type_id almacenan price en **centavos MXN enteros**; filas históricas con tipo null conservan su valor/significado y no se convierten ni se usan como fallback de una combinación nueva. La columna price se amplía a bigint sin transformar importes históricos.

Configuración única por presentación física/tipo. Las tarifas legadas distintas de unit siguen disponibles para precio manual explícito; no generan automáticamente otra combinación de matriz ni equivalencias. Para guardar su configuración permanente se crea/selecciona una presentación física por el flujo existente. No se convierte cantidad a otro precio por volumen.

Cuando falta precio, captura temporal o guardado explícito con products.manage. Ese guardado solo completa una combinación ausente; no sobrescribe otra ya configurada. Para un producto autónomo crea únicamente su presentación/metadatos con la identidad de inventario existente, sin duplicar products ni movimientos. El alta rápida incorpora save_price explícito: web/app usan false por defecto; conserva el importe solo en la venta. Si se solicita permanente exige permiso y guarda la combinación del tipo seleccionado.

## 3. Criterios

- [x] Tipos reales/dinámicos y precio correcto por combinación, igual entre puestos.
- [x] Ausencia no sustituye precio de otro tipo, tarifa o presentación.
- [x] Índice único e idempotencia impiden combinaciones duplicadas.
- [x] Captura temporal/override no cambia catálogo; guardar permanente exige permiso.
- [x] Cambio de tipo invalida precios manuales para revisión explícita.
- [x] Venta guarda tipo ID/nombre, referencia, aplicado y origen sin reinterpretar ventas históricas.
- [ ] Cliente registrado con pertenencia única a tipo y selección en POS: pendiente de integrar la identidad de cliente actual (Clients/users).
- [ ] Precio cero autorizado, descuentos y equivalencias físicas: no se habilitan por suposición.

## 4. Código, permisos y contrato

- PosPriceService::{context,offer,saveMissing}; CashierService usa el mismo resolvedor para cobro y catálogo; PosDraftPresenter lo usa al recuperar/revisar.
- GET /cashier/context acepta client_type_id real, devuelve client_types y selected_client_type_id. Sin tipo conserva compatibilidad del contrato legado; el POS nuevo pide selección explícita.
- POST /cashier/prices añade client_type_id; exige products.manage. Con tipo solo llena precio ausente y devuelve presentation_id, client_type_id y decimal string. PRICE_ALREADY_CONFIGURED evita sobrescribir.
- POST /cashier/catalog-capture añade client_type_id y save_price. La respuesta indica price_saved y unit_price para volver al carrito sin obligar a repetir la captura. El valor inicial es cotización, no autoridad para confirmar contra un catálogo cambiado.
- sales.price.override permite al perfil cashier modificar el precio **solo de la venta** con expected_unit_price y auditoría. products.manage conserva administración de catálogo.
- sales.catalog.capture permite al perfil cashier alta básica identificada y presentación nueva. No habilita editar un producto existente, costos, flags legales o el catálogo administrativo. ProductPresentationCatalog solo admite esta capacidad para creación desde el método interno POS, con id null; los controladores administrativos mantienen products.manage.
- operational_sale_items añade client_type_id/name, reference_unit_price y price_origin; recibo conserva instantánea. Las migraciones no reconstruyen ventas pasadas.

## 5. Flujo

```mermaid
flowchart TD
    A[Elegir tipo real] --> B[Buscar presentacion elegida]
    B --> C{Existe precio de esa combinacion}
    C -- Si --> D[Mostrar cotizacion]
    C -- No --> E[Captura explicita]
    E --> F{Guardar permanente autorizado}
    F -- Si --> G[Insertar combinacion unica ausente]
    F -- No --> H[Precio temporal de esta venta]
    D --> I[Servidor valida referencia y precio]
    G --> I
    H --> I
    I --> J[Instantanea historica en partida y recibo]
```

## 6. Clases

```mermaid
classDiagram
    CashierController --> PosPriceService
    CashierService --> PosPriceService
    PosDraftPresenter --> PosPriceService
    PosPriceService --> ProductPresentationCatalog
    PosPriceService --> ProductCatalogGrouping
    PosPriceService --> Fixed
    PosCatalogCaptureService --> PosPriceService
    InventoryAccess --> AuthorizationService
    AuthorizationService --> PermissionCatalog
```

## 7. Casos de uso

```mermaid
flowchart LR
    V[Vendedor autorizado] --> A([Elegir tipo y presentacion])
    V --> B([Capturar precio faltante solo para venta])
    V --> C([Negociar precio existente sin editar catalogo])
    V --> D([Crear producto identificado o presentacion])
    Admin[Administrador de productos] --> E([Completar combinacion faltante permanente])
```

## 8. Pruebas

PosTypePricesTest usa IDs sintéticos 17/43 y clasificación 57 en Flutter para demostrar que no dependen de cinco nombres/IDs predeterminados. Comprueba ausencia sin fallback, dos puestos, precio único, reintento, instantánea ante cambio de nombre de tipo y vendedor que captura/negocia sin poder editar catálogo. PosDraftTest, Node y Flutter prueban persistencia y recuperación de referencias. El formulario móvil completo se prueba en pos_quick_capture_test.dart; no es una llamada a producción.

## 9. Compatibilidad y recuperación

Las dos migraciones 2026_12_13 se aplicaron en MySQL local con respaldo cifrado verificado y prueba posterior de lectura. No hubo despliegue a producción. El endpoint de venta legado sigue aceptando ausencia de tipo para recuperación/compatibilidad; no se remapean sus importes ni IDs. El POS nuevo usa borradores y tipo explícito. No se actualizan filas legacy de price_list_items por adivinación.

## 10. Pendientes y límites

M02 conserva administración masiva/importación completa de matriz y bandeja de pendientes. Una negociación requiere comparación de referencia; no permite gratuidad, importes negativos ni reglas automáticas de descuento. El administrador no obtiene una excepción para sobrescribir precio existente mediante el guardado POS de combinación faltante. La identidad persistente de cliente no se inventa a partir de un nombre libre.
