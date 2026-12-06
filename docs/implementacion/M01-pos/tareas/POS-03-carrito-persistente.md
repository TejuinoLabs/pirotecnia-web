# POS-03 / POS-10 — Carrito persistente y recuperación del cobro

- Estado: EN_VALIDACION global; implementación y regresiones del núcleo de contado web/Flutter verificadas.
- Fecha: 2026-12-06.
- Canales: Laravel, POS web y Flutter; sin despliegue ni operación real.
- Dependencias: esquema existente pos_drafts y dos migraciones nuevas 2026_12_13; permisos vigentes y motor InventoryTransaction. Sin commit/PR creado.

## 1. Problema anterior

El carrito web solo vivía en memoria. Flutter cifraba un cobro ambiguo, pero no recuperaba todo el carrito en preparación. PosDraftService existía sin PosDraftPresenter ni rutas. Una respuesta perdida o una recarga no debían generar otra venta ni perder silenciosamente el carrito.

## 2. Alcance y límites

Un borrador activo por operador, compartido entre sus pestañas/dispositivos mediante servidor; no se activa una política de múltiples carritos (DP-37). Conserva partidas/presentación, cantidad, precio capturado y de referencia, fecha, cliente opcional, datos del comprobante y tipo real. No genera stock ni dinero al prepararse o cancelarse.

Web y app guardan tras cambios (debounce 700 ms) y esperan el guardado antes de cobrar. La navegación propia espera el guardado; web advierte al cerrar con cambios pendientes. Flutter intercepta regreso al espacio de trabajo. Un cierre forzado antes de guardar o pérdida de conexión puede dejar cambios locales pendientes: no se promete persistencia de datos que el servidor no confirmó ni operación offline. Web no almacena PII en localStorage; app mantiene el almacén cifrado por usuario para solicitudes de pago inciertas y compatibilidad con solicitudes antiguas.

Conflicto de revisión conserva el carrito local y exige recuperación explícita de la versión guardada; no aplica una respuesta vieja sobre cambios más nuevos. Guardar de nuevo con el mismo request_id/cuerpo no incrementa revisión dos veces. El borrador conserva solo el identificador/hash del último guardado, evitando duplicar PII en una fila de idempotencia por pulsación. Si otra pestaña avanzó una revisión, un reintento anterior se rechaza como conflicto.

## 3. Criterios

- [x] Guardado/recarga conserva cantidad, precio pendiente/manual, cliente y tipo.
- [x] Sin efectos en catálogo, inventario ni ventas por autosave.
- [x] Otra persona no accede al borrador; permisos/precios/ubicación se revisan en servidor.
- [x] Revision conflict y reintento alterado no sobrescriben estado reciente.
- [x] Una respuesta de cobro perdida devuelve el mismo comprobante.
- [x] No se cancela ni modifica un cobro ambiguo/confirmado mediante edición de borrador.
- [x] Precio cambiado, cero, artículo sin resolver y dinero insuficiente no dejan venta parcial.
- [ ] Cobro controlado sobre MySQL de prueba y dispositivos reales; POS-12/14 continúan abiertos.

## 4. Código y contrato

`PosDraftPresenter` se incorpora al servicio existente; `PosDraftService` conecta guardado, revisiones y cobro; `CashierController`/`routes/cashier.php` publican:

| Ruta relativa a /api/cashier (equivalente web por sesión) | Contrato |
| --- | --- |
| GET /drafts/current | data.draft = borrador más reciente no cancelado, incluso cobro pendiente/confirmado, o null |
| POST /drafts | uuid estable; idempotente; no abre otro mientras exista uno editable/pendiente |
| GET /drafts/{uuid} | Solo propietario autorizado; proyección actual sin autoridad financiera del cliente |
| PUT /drafts/{uuid} | request_id UUID, revision, date, location_id, client_type_id y campos de cliente; items con line_uuid, product_id, presentation_id, price_tier, quantity string, unit_price string/null, reference_price, price_state y peso opcional |
| POST /drafts/{uuid}/confirm | revision, date, expected_total_cents, cash_received_cents, physical_stock_confirmed. Un cuerpo vacío recupera una solicitud ya preparada; nunca confirma una nueva sin datos. |
| DELETE /drafts/{uuid} | Solo editable; conserva el borrador cancelado y auditoría; no borra la venta |

Errores: 403 permisos, 404 dueño/ubicación, 409 revisión/estado/solicitud de pago diferente, 422 precio/importe/datos. Mismo UUID con otro cuerpo se rechaza. Precio registrado es una cotización: no se sustituye silenciosamente al cambiar el catálogo.

Antes de cobrar, una transacción guarda payment_request cifrado y status payment_pending. Una segunda unidad InventoryTransaction registra mediante CashierService la venta, partidas, recibo, stock/discrepancias y auditoría, y marca el borrador confirmed. Recuperar devuelve sale_id original. Rechazo de negocio comprobado revierte la venta y vuelve el borrador a open; errores ambiguos conservan la solicitud para reintento. No se permite editar el cuerpo pendiente.

Cliente web: pos-draft.js integrado en cashier-pos.js; cola single-flight, drenaje de cambios posteriores, recuperación y navegación segura. Cliente Flutter: PosDraftSync (part de pos_model.dart), activo en PosScreen mediante serverDrafts=true; constructor mantiene modo legado para pruebas/clientes antiguos. Todos los callbacks evitan notificar tras dispose.

## 5. Flujo

```mermaid
flowchart TD
    A[Recuperar borrador del operador] --> B[Preparar carrito]
    B --> C[Guardar revision y request_id]
    C --> D{Revision vigente}
    D -- No --> E[Conservar cambios locales y recuperar explicitamente]
    D -- Si --> F[Esperar guardado antes de cobrar]
    F --> G[Congelar solicitud cifrada payment_pending]
    G --> H[CashierService con UUID del borrador]
    H --> I[Venta y borrador confirmed en transaccion]
    G -- Respuesta perdida --> J[GET current y repetir mismo cuerpo]
    J --> H
    H -- Rechazo comprobado --> B
```

## 6. Clases

```mermaid
classDiagram
    CashierController --> PosDraftService
    PosDraftService --> PosDraftPresenter
    PosDraftService --> InventoryTransaction
    PosDraftService --> CashierService
    PosDraftPresenter --> PosPriceService
    PosDraftPresenter --> InventoryAvailabilityService
    CashierService --> SaleService
    PosScreen --> PosModel
    PosModel --> PosDraftSync
```

## 7. Casos de uso

```mermaid
flowchart LR
    A[Operador autorizado]
    subgraph POS[POS contado]
        B([Continuar venta al recargar])
        C([Resolver conflicto entre pestañas])
        D([Recuperar cobro ambiguo])
        E([Descartar preparacion sin cobrar])
    end
    A --> B
    A --> C
    A --> D
    A --> E
```

## 8. Evidencia

PosDraftTest cubre persistencia, idempotencia, conflicto, privacidad, precio cambiado, dinero/confirmación insuficientes y un solo recibo. Node pos-draft.test.mjs prueba respuesta perdida, cambios en vuelo y recuperación. Flutter pos_draft_test.dart prueba restauración, reintento y recuperación de recibo. La evidencia consolidada se registra en README y plan maestro; las pruebas no usan una venta real.

## 9. Migración y recuperación

2026_12_13_000001_complete_pos_draft_recovery añade sale_date, last_save_id/hash, payment_request cifrado y reference_price. 2026_12_13_000002_enable_pos_customer_type_prices añade el tipo e instantáneas. Ensayadas en SQLite de pruebas y aplicadas en MySQL local con respaldo cifrado verificado; prueba posterior de lectura de catálogo/borrador aprobada. No se registraron ventas reales ni hubo despliegue a producción.

Orden: respaldo/verificación, migraciones, backend, web/app. Drenar payment_pending y comprobar recibos antes de rollback; no volver al cliente antiguo ignorando cobros ambiguos. No ejecutar down destructivo: los archivos conservan las instantáneas y exigen respaldo revisado para revertir.

## 10. Pendientes

No implementa todavía cierre mixto, crédito, consignación, abonos por temporada ni descuentos. No confundir esta preparación/cobro con caja/corte ni con venta offline. La prueba de UI usa HTTP simulado, y Flutter usa clientes de prueba; hardware y conexión móvil real con backend siguen sin certificar.
