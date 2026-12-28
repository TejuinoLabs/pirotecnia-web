# Auditoría inicial del seguimiento colaborativo

Fecha: 28 de diciembre de 2026. Revisión local de los dos documentos de UX/UI y de los requisitos de seguimiento de entregas. No se despliega ni se modifica información productiva.

## Componentes que ya existen

- Seguimiento privado: `GET /pedido/{token}`, `PublicCatalogController::tracking` y `public-site/request-tracking.blade.php`.
- Colaboración: `RequestCollaboration`, `public_request_collaborations`, `public_request_activities`, componente compartido y parcial público `request-conversation`.
- Las propuestas conservan revisión, identificador de operación, valores anteriores y aceptación de una revisión específica. Hay recuperación y protección frente a cambios concurrentes.
- Atención operativa: responsable, bandeja, reasignación y actividad en `PublicRequestWorkspace`, `PublicCatalogService` y `RequestAttention`.
- Actualización del cliente: eventos y recuperación mediante los mecanismos actuales de colaboración.
- Avisos: `PublicRequestUpdate`, verificación de acceso y notificaciones de atención existentes.
- Entrega: `DeliveryFeeService` y `delivery_quote` representan tarifa, modalidad y autorización. No se encontró una entidad de envío con líneas, cantidades e historial de transporte en este portal.
- `EventDispatchService` pertenece al despacho de materiales de eventos. No debe confundirse con una entrega comercial de una solicitud ni reutilizarse sin una revisión de su dominio.

## Hallazgos

1. El portal puede mostrar «Tenemos una propuesta para ti» a partir del último mensaje administrativo, sin dar prioridad al cierre de la solicitud. El backend ya restringe la edición de estados terminales, pero la presentación del mensaje no refleja necesariamente esa restricción.
2. La respuesta pública de colaboración devolvía el nombre completo del empleado en `history.author`. Se corrigió para mostrar **Equipo San Rafael** al cliente y conservar el nombre real para el personal autorizado. El registro persistido y su `actor_id` no cambian.
3. El estado `completed` de solicitud está ligado a la confirmación de la venta en el POS. No equivale por sí mismo a una entrega física comprobada. Pago, solicitud y transporte requieren presentaciones independientes; actualmente no hay un historial de envíos que permita inferir este último.
4. La preparación actual crea o reutiliza un borrador POS. Las actualizaciones de seguimiento no deben producir ese efecto ni duplicar movimientos.
5. La tarifa de entrega no constituye evidencia de salida, tránsito ni recepción.
6. Los enlaces existentes usan contenido cifrado, propósito y referencia de solicitud. La página ya devuelve `private, no-store`, `no-referrer` y `noindex, nofollow`. Esto no sustituye las pruebas de aislamiento de las operaciones asociadas.
7. MySQL y MariaDB usan `utf8mb4` por defecto en configuración. `ProductCsvFormat` rechaza UTF-8 inválido y el carácter de reemplazo; `PublicRequestWorkspace` marca textos con U+FFFD para revisión. No se ha comprobado la configuración efectiva de producción ni la procedencia de registros históricos dañados. No se aplicaron reemplazos visuales ni reparaciones sobre la base de datos.
8. Existen accesos privados a presentaciones y revisión regulatoria de solicitudes. No se puede asumir que todos los artículos de una solicitud sean productos no pirotécnicos por su acceso mediante el portal.

## Implementación y verificación

El usuario confirmó expresamente el alcance exclusivo para productos no pirotécnicos. Se implementaron el rediseño público, conversación integrada en el detalle administrativo, proyecciones de acciones permitidas y el seguimiento manual de entregas parciales. Se añadió una sola migración de entregas con sus líneas e historial; no se duplicó el módulo existente de solicitudes, propuestas o notificaciones.

La protección de la identidad pública conserva la atribución interna. La conversación continúa después del cierre sin permitir edición de productos ni reabrir la solicitud. Las propuestas pendientes se ocultan cuando el backend ya no permite aceptarlas.

La auditoría de inventario confirmó que la salida comercial pertenece al POS. El nuevo módulo exige la venta confirmada como referencia de salida y no registra un segundo movimiento. Las cantidades preparadas se validan bajo bloqueo de solicitud. Los datos de transporte quedan separados de pago y solicitud.

Los detalles de uso, permisos, contratos, pruebas y limitaciones están en [la documentación de la funcionalidad](../features/seguimiento-colaborativo-y-entregas.md) y [el ADR](../adr/2026-12-28-seguimiento-de-entregas-no-pirotecnicas.md).

No se ejecutaron cambios en producción, commits, pushes ni despliegues. Permanecen pendientes de un entorno autorizado el ensayo MySQL/MariaDB, dispositivos físicos y la revisión efectiva del origen de textos históricos dañados.
