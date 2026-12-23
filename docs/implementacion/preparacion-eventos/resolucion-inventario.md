# Resolución de inventario desde preparación

Implementación local del requerimiento «Corrección del flujo de resolución de pendientes de inventario desde preparación de eventos», 18 de diciembre de 2026.

## Auditoría y causas raíz

El checklist físico y el inventario son procesos distintos. Marcar material preparado no acredita existencias, reserva unidades ni registra una salida. La consulta anterior solo describía el problema; faltaba conectar acciones con los servicios existentes.

- `products` es la referencia operativa. Sus presentaciones contienen nombre, SKU y QR; las equivalencias y reglas de compatibilidad siguen perteneciendo al catálogo.
- `equipments` conserva la identidad del equipo/herramienta y las relaciones con paquetes/eventos. No constituye un segundo libro de saldos. El servicio existente de equipos mantiene un adaptador único mediante `products.legacy_equipment_id`.
- Las banderas de consumible, retornable y seguimiento individual determinan el tratamiento. Los activos identificados se gestionan mediante `inventory_assets`, sin habilitar conteos genéricos por cantidad.
- `inventory_balances` representa el saldo por artículo/ubicación. Crear/importar un artículo no crea necesariamente un saldo. La ausencia de fila significa **sin verificar**, mientras que una fila con cero acredita cero.
- `inventory_movements` registra los cambios; `requirement_allocations` conserva reservas y sus estados. La disponibilidad descuenta compromisos y protecciones mediante los servicios actuales.
- `event_requirements` conserva la solicitud y sus restricciones. Las capturas de `event_physical_preparation_items` son independientes de saldos y movimientos.
- Un equipo heredado puede haberse contratado antes de tener adaptador operativo. Se ofrece configurar el equipo en su flujo existente y vincular expresamente su adaptador, sin convertirlo ni crear otro catálogo.

## Comportamiento

| Estado | Acción |
| --- | --- |
| Sin registro | Registrar conteo físico total |
| Cero confirmado / insuficiente | Revisar diferencia |
| Sin referencia | Vincular referencia compatible |
| Comprometido | Consultar apartados |
| Ajuste pendiente | Consultar solicitud; autorizar/rechazar si corresponde |
| Suficiente | Consultar detalle |
| Parcial, sin verificar o pendiente de conciliación | Consultar detalle y resolver mediante conteo autorizado |
| Sin control configurado | Consultar detalle y abrir configuración autorizada/intervención |

Web y Flutter muestran nombre, unidad, tipo, almacén, física, reservada, disponible, requerida, preparada, diferencia y fechas. La presentación operativa es la unidad de la referencia requerida; no se inventa una presentación comercial cuando el requerimiento no la especifica. Los valores desconocidos se mantienen nulos en API y se presentan como «Sin verificar».

El conteo solicita almacén (el del evento, visible y fijo), cantidad física total **vacía inicialmente**, motivo precargado y observaciones opcionales. No toma la cantidad preparada/requerida como saldo. No es una compra ni una entrada: utiliza `InventoryMovementService::count`, que registra la diferencia real, o crea una solicitud mediante `AdjustmentRequestService`. El cero inicial no fabrica un movimiento.

La búsqueda filtra referencias compatibles por nombre, identificador, alias, SKU/QR de presentación y familia/categoría. Requiere selección explícita. El vínculo afecta exclusivamente al requerimiento del evento; no modifica el paquete ni el catálogo. Se validan restricciones, tipo, identidad del equipo y equivalencia de unidad. Un vínculo de la misma herramienta conserva su captura vigente, cantidad y notas; cambios reales de identidad mantienen la revisión del checklist.

Tras guardar se recalculan disponibilidad y pendientes y se refresca la pantalla. Web conserva scroll y borradores locales; Flutter conserva los controladores de captura y actualiza el snapshot. Un ajuste solicitado sigue apareciendo pendiente hasta su resolución. Los botones para crear/configurar usan las pantallas existentes y requieren permisos globales del catálogo.

## API y permisos

Se mantiene `GET /api/events/{event}/preparation/items/{requirement}/options`. Agrega `resolution`: estado, cifras anulables, almacén, acciones autorizadas, último movimiento, solicitud pendiente y reservas operativas (sin información financiera del evento).

Nuevo `POST /api/events/{event}/preparation/items/{requirement}/inventory`:
- Cabecera `Idempotency-Key` y cuerpo `request_id` UUID.
- `action`: `count`, `link`, `intervention`, `approve` o `reject`.
- `reason` obligatorio; `notes` opcional.
- Conteo: `product_id`, `quantity` total y `expected_physical` obligatorio, anulable.
- Vínculo: `product_id`.
- Decisión: `adjustment_id` y `version` consultados.

Se comprueban pertenencia evento/partida, almacén y permisos en servidor. Se reutilizan permisos existentes: preparación/disponibilidad, inventario/consulta, ajuste directo, solicitud, autorización y edición/vinculación. La consulta de movimientos usa `inventory.view`, sin inventar un permiso paralelo. El resolvedor admite roles múltiples y concesiones por almacén; la autorización de ajustes exige otra persona incluso si quien solicita tiene varios roles. Crear artículos/equipos conserva los permisos actuales del catálogo.

Quien puede consultar preparación/disponibilidad pero no inventario puede solicitar intervención. Se registra aviso persistente a responsables activos autorizados del almacén y auditoría; si no existe destinatario, se informa el problema. No se añade WhatsApp ni una integración externa de notificaciones.

## Integridad y concurrencia

Se reutilizan la transacción de inventario, su bloqueo de suministro, bloqueos de evento/producto, claves idempotentes y auditoría. Se valida que producto, almacén, versión y saldo no hayan cambiado. Pasar de ausencia de saldo a cero confirmado también invalida un conteo/solicitud anterior. La evidencia de existencia de saldo se guarda en la auditoría de la solicitud; las solicitudes antiguas conservan su validación numérica anterior.

El conteo no prepara material, no reserva, no descuenta dos veces y no altera entregas/recepciones. No se permite vincular un requerimiento que ya tiene historial de reservas. Flutter exige conexión para resolver inventario y conserva el mismo UUID/payload durante el reintento; no muestra un guardado offline ficticio. La sesión se comprueba antes y después de enviar.

No se añadieron migraciones, dependencias ni permisos. No se ejecutaron migraciones en la base habitual ni se modificó producción.

## Verificación

Los fixtures de navegador aceptan únicamente bases desechables bajo `/private/tmp`.

| Verificación | Resultado |
| --- | --- |
| PHPUnit: EventPreparationUxTest, AuthorizationTest, ScopedAuthorizationTest, EventDepartureOperationsTest y AdminIntegrationTest | 145 pruebas, 1498 aserciones, sin fallos |
| PHPUnit: OperationalInventoryTest | 31 pruebas, 303 aserciones, sin fallos |
| Flutter: preparation_inventory_resolution, event_operations_outbox, preparation_format y material_control | 22 pruebas aprobadas |
| Flutter analyze: repositorio, checklist y test modificados | Sin incidencias |
| Flutter analyze completo | 34 avisos en archivos ajenos a esta corrección; no se modificaron para este alcance |
| Vite build a directorio temporal | Aprobado; conserva aviso de chunks mayores de 500 kB |
| Pint de los ocho archivos PHP afectados y diff --check de ambos repositorios | Aprobados |
| Node preparation-format.test.mjs | Aprobado |
| Chrome real, fixture SQLite aislado | Conteo desde modal, total vacío, almacén visible, actualización sin recarga manual y captura conservada al recargar |
| Chrome: 1440×900, 768×1024 y 390×844 | Sin desbordamiento horizontal; capturas locales |

Cobertura de aceptación: saldo ausente/cero, insuficiencia, reservas, inventario pendiente de verificar, artículo sin control, equipo sin referencia, vínculo al adaptador existente, preservación de captura/notas, conteo directo, solicitud pendiente, aprobación independiente, rechazo, conflicto de saldo, permisos denegados/revocados, ámbito por almacén, roles múltiples, aviso de intervención y reintentos sin duplicados. Las pruebas de estados y reservas reutilizan las regresiones existentes; las nuevas pruebas ejercitan la resolución por API.

La prueba reproducible de navegador es `tests/Browser/preparation-inventory-resolution.test.mjs`, con un manifiesto nuevo generado mediante `create-event-operations-fixture.php` y un servidor loopback de `serve-event-operations.php`. Evidencias de esta ejecución: `/private/tmp/psr-resolution-browser/resolution.json` y capturas en ese directorio.

No se ejecutó la aplicación Flutter en dispositivo ni simulador; sus verificaciones corresponden a análisis y pruebas automatizadas. La notificación de intervención es persistente en el sistema existente, sin agregar un canal push externo.

## Bitácora

- Auditoría: separados catálogo nativo de equipos, adaptador operativo, saldos, reservas y captura física.
- Backend/API: agregada resolución contextual con validación de permisos, transacción, idempotencia, aprobación independiente y control de conflictos.
- Web/Flutter: conectados consulta, búsqueda, conteo, decisiones e intervención; reutilizadas pantallas de catálogo.
- Aceptación: completadas las verificaciones anteriores en entornos desechables. Sin publicación, commits ni cambios en producción.

Se aplicaron las normas TejuinoLabs de datos/concurrencia, seguridad, errores/contratos API, arquitectura Laravel/Flutter y pruebas proporcionales al riesgo, junto con las instrucciones de ambos proyectos y las habilidades laravel-expert/flutter-expert.
