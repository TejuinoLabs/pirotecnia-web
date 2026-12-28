# Seguimiento manual de entregas no pirotécnicas

Estado: implementado localmente; pendiente de ensayo MySQL/MariaDB y autorización de despliegue.

## Contexto y alcance

El usuario confirmó expresamente que el nuevo flujo se limita a productos no pirotécnicos. Se auditaron `PublicCatalogService`, `RequestCollaboration`, `DeliveryFeeService`, `SaleService` y `EventDispatchService` antes de añadir entidades. Los dos primeros ya resuelven solicitudes y propuestas; la tarifa no representa transporte y el último pertenece a materiales de eventos. Ninguno ofrece envíos comerciales parciales con historial.

## Decisión

Añadir tres tablas relacionadas con la solicitud existente: `public_request_shipments`, `public_request_shipment_items` y `public_request_shipment_events`. Se conservan los servicios, tokens privados, revisión de propuestas, bandeja, notificaciones y ventas existentes. No se incorpora un chat independiente, transportista externo ni rastreo GPS.

```mermaid
flowchart LR
    R[Solicitud y propuestas] --> D[Borrador POS existente]
    D --> V[Venta confirmada]
    V --> I[Salida de inventario existente]
    R --> E[Envíos y cantidades parciales]
    V -. evidencia requerida al salir .-> E
    E --> H[Historial inmutable por revisión]
    P[Pago] -. estado independiente .-> R
```

- `completed` de solicitud conserva su significado actual. No confirma una entrega física.
- La entrega no confirma ni cancela pagos, no realiza reembolsos y no ejecuta nuevos movimientos de inventario.
- Para registrar salida o recogida se requiere la venta operativa confirmada del borrador POS de esa solicitud y correspondencia de producto, presentación y cantidades acumuladas. Las incidencias de conciliación de stock del POS conservan su proceso existente.
- Clasificación positiva: `products.is_decoration` del producto raíz, referencia física válida y ausencia de revisión documental, calibre y disparos en raíz y producto físico. El acceso a un catálogo privado no altera esa restricción. No se reutiliza el validador de elegibilidad de pagos.
- Las transiciones son manuales. Una incidencia conserva el estado de retorno; las correcciones requieren administración, motivo y autor. No se borra la evidencia de una salida.
- Una transacción bloquea la solicitud y la entrega; la revisión evita escrituras obsoletas y la unicidad de la operación evita duplicados. Se vuelve a comprobar el total asignado al restaurar una devolución.
- El contenido anterior a la salida exige nueva preparación si cambió la solicitud. Después de salir es inmutable. Un cambio se conversa y se gestiona como devolución o nueva entrega; nunca se interpreta un mensaje como aprobación.

## Compatibilidad y recuperación

Migración aditiva, sin backfill ni modificación de ventas históricas. Requiere la migración existente que incorpora `products.is_decoration`; no se duplica ni se ejecuta contra datos operativos. Mientras falten tablas, el seguimiento devuelve `enabled=false` y las solicitudes siguen disponibles. `PUBLIC_REQUEST_DELIVERY_TRACKING_ENABLED=false` permite deshabilitar el nuevo módulo, pero mantiene la protección de ventas con salidas registradas.

El rollback elimina exclusivamente las nuevas tablas, por lo que se debe respaldar su historial antes de considerarlo en un entorno real. La recuperación preferida después de registrar entregas es deshabilitar la interfaz y corregir hacia adelante, conservando la auditoría. Se ensayó `down/up` únicamente en SQLite desechable; no equivale a validar locks ni DDL de MySQL/MariaDB.
