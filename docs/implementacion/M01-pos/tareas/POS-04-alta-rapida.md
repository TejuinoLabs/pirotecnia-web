# POS-04 — Alta rápida desde el POS web

> Actualización 2026-12-06: el incremento posterior conecta también Flutter (PosQuickCaptureDialog/PosModel), habilita sales.catalog.capture para alta básica y añade save_price/client_type_id. El precio temporal es predeterminado en los clientes nuevos; guardado permanente requiere products.manage. La descripción siguiente conserva la evidencia de la entrega inicial web; el estado vigente y las nuevas pruebas están en [POS-05/POS-16](POS-05-precios-por-tipo.md) y [POS-03](POS-03-carrito-persistente.md). El módulo completo no se da por terminado.


- Módulo: M01, con dependencia mínima M02.
- Estado: PARCIAL global; incremento POS-04-WEB COMPLETADO en alcance web automatizado.
- Fecha: 2026-12-06.
- Canales: web + contrato API; Flutter sin integración de este formulario.
- Dependencias: catálogo operativo, permisos existentes, punto autorizado y migraciones ya usadas por presentaciones. Sin commit/PR creado.

## 1. Problema y comportamiento anterior

`cashier-pos.js` ofrecía búsqueda y resolución de precio/inventario, pero ninguna acción creaba productos/presentaciones en el mismo contexto. El operador tenía que abrir la administración. Los servicios sin seguimiento de borradores/captura provisional no estaban conectados y dependen de una clase ausente; este incremento usa el catálogo operativo existente.

## 2. Alcance

Botón Agregar producto incluso sin coincidencias; nombre prellenado con búsqueda. Agregar presentación en cada tarjeta; se reutiliza su raíz comercial. Modal con clasificación real, referencia única, unidad, precio positivo y cantidad. Muestra candidatos mediante `ProductSearch`, permite volver al existente, agregarle presentación o confirmar explícitamente un producto distinto. No vincula por similitud automáticamente.

Alta autorizada, transaccional, idempotente y auditada. Después del alta recupera la identidad mediante el catálogo normal, selecciona su presentación exacta y vuelve al carrito. Si hay advertencia de stock abre la resolución existente. Cancelar no altera las partidas, cliente ni precios de la venta.

Pendientes: Flutter, persistencia del borrador al cerrar/recargar, permiso dedicado para alta de vendedor, matriz precio/tipo y bandeja administrativa de regularización. No se deducen equivalencias ni se cambia el inventario independiente existente.

## 3. Criterios verificados

- [x] Altas sin stock no crean entradas ni ventas por sí solas.
- [x] Venta de prueba de producto nuevo calcula importe y cambio; repetir alta/venta devuelve las mismas identidades.
- [x] Crear presentación conserva producto principal, precio de hermanos e IDs históricos.
- [x] SKU repetido, identidad sin confirmar, cero y producto no vendible se rechazan.
- [x] Sin administración de catálogo o sin ubicación autorizada se bloquea en servidor.
- [x] Nombre coincidente exige revisión; no se reutiliza silenciosamente.
- [x] Error recuperable conserva cuerpo/UUID; fallo de consulta después de alta no repite la creación.
- [ ] Validación de dispositivos reales y formulario Flutter.

## 4. Cambios técnicos y contrato

`PosCatalogCaptureService::{candidates,create}` reutiliza `ProductSearch`, `ProductCatalogService`, `ProductPresentationCatalog`, `IdempotencyService`, `InventoryAccess`, `AuditService` y `CashierService::locations`. `CashierController` y `routes/cashier.php` exponen:

- GET `/api/cashier/catalog-candidates?q=...`: `data` contiene hasta diez `{id,name,sku,active}`. Incluye raíces inactivas para advertir duplicados; sin selección automática.
- POST `/api/cashier/catalog-capture`: UUID `request_id`, `location_id`, `name`, `sku`, `unit`, `unit_price` decimal string positivo, `identity_confirmed=true`; `product_role_id` obligatorio para producto nuevo; `product_id` para nueva presentación; `duplicate_reviewed=true` si existen candidatos y se desea otra identidad.
- Respuesta 201: `data.{product_id,catalog_product_id,presentation_id,sku}`. Las identidades de inventario y catálogo pueden diferir según el diseño vigente.
- Equivalentes web: `/inventory/operations/cashier/...`, sesión + CSRF. Autenticación API existente y throttle 90/minuto. Sin cambios incompatibles para clientes anteriores.
- Errores: 403 permiso; 404 ubicación/producto inaccesible; 422 validación, `POSSIBLE_DUPLICATE` o `IDEMPOTENCY_KEY_CONFLICT`. Precio y unidad se guardan por catálogo; cantidad solo se agrega al carrito, no es una venta confirmada.
- Ambas proyecciones de contexto añaden `capture_product_roles` con IDs reales solo para administradores de productos.
- `pos-catalog-capture.js` aporta estado/modal/reintentos; `cashier-pos.js` integra el componente; Blade presenta campos y foco accesible. No añade dependencias ni tablas.

## 5. Flujo

```mermaid
flowchart TD
    A[Buscar en POS] --> B[Abrir alta con búsqueda prellenada]
    B --> C[ProductSearch muestra coincidencias]
    C --> D{Decisión explícita}
    D --> E[Usar existente y volver a catálogo]
    D --> F[Seleccionar raíz para presentación]
    D --> G[Confirmar producto distinto]
    F --> H[Validar permisos, identidad, SKU y ubicación]
    G --> H
    H --> I[IdempotencyService y catálogo en transacción]
    I --> J[Recuperar identidad exacta en contexto]
    J --> K[Agregar cantidad al carrito o resolver stock]
    I -- Respuesta perdida --> I
```

## 6. Clases/componentes

```mermaid
classDiagram
    CashierController --> PosCatalogCaptureService
    PosCatalogCaptureService --> InventoryAccess
    PosCatalogCaptureService --> ProductSearch
    PosCatalogCaptureService --> IdempotencyService
    PosCatalogCaptureService --> ProductCatalogService
    PosCatalogCaptureService --> ProductPresentationCatalog
    PosCatalogCaptureService --> AuditService
    ProductCatalogService --> Product
    ProductPresentationCatalog --> ProductCatalogService
    CashierService --> SaleService
```

## 7. Casos de uso

```mermaid
flowchart LR
    A[Operador con sales.record_own y products.manage]
    subgraph POS[POS web]
        B([Revisar coincidencias])
        C([Crear producto identificado])
        D([Agregar presentación existente])
        E([Recuperar alta tras fallo de red])
        F([Continuar carrito y cobrar])
    end
    A --> B
    A --> C
    A --> D
    A --> E
    A --> F
```

## 8. Pruebas

| Comando | Resultado |
| --- | --- |
| `php artisan test --compact --filter=PosCatalogCaptureTest` | 6 pruebas / 52 aserciones aprobadas |
| `node --test tests/Browser/pos-catalog-capture.test.mjs tests/Browser/pos-viewport.test.mjs` | 12 pruebas aprobadas |
| `npm run build` | Aprobado; Vite instalado 5.4.21 |
| `php -d memory_limit=512M vendor/bin/phpunit --colors=never` | 400 pruebas / 3963 aserciones aprobadas (128 MB agotaba memoria en parser PDF) |
| Chrome fixture `?capture`, 1194×834 y 390×844 | Aprobado; 148 y 147 aserciones respectivamente, HTTP simulado |
| Pint sobre servicio, controlador, rutas y prueba nuevos/modificados | Aprobado |

El fixture `tests/Browser/cashier-accessibility.html?capture` usa el Blade y Alpine reales con HTTP simulado: no equivale a una sesión autenticada contra MySQL ni certifica hardware. La prueba PHP sí recorre rutas/dominio/persistencia en SQLite aislado.

## 9. Compatibilidad y recuperación

Sin migraciones nuevas para este incremento ni cambios masivos. La migración de borradores preexistente no se aplicó sobre datos locales. Eliminar el código/rutas nuevos revierte la capacidad; las altas ya hechas se conservan como catálogo e historial. SKU y constraints evitan duplicar referencias; reintento conserva UUID/cuerpo. El alta no cobra: venta y recibo siguen en `CashierService`.

## 10. Pendientes y riesgos

`products.manage` es el permiso vigente, no se habilitaron vendedores por defecto. Precio inicial queda guardado permanentemente y el formulario lo informa. Ninguna casilla certifica normativa; se preservan los controles y banderas existentes. Una alta abandonada puede quedar en catálogo sin vender, intencionalmente. Persistencia durable del carrito y alta pendiente es POS-03; no se promete recuperación después de cerrar la pestaña. Decisiones de tipos/negociación/crédito/descuentos siguen abiertas en el plan.
