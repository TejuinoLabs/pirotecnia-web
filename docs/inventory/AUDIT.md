# Auditoría del inventario antes de la ampliación

Alcance: código actual de ambos repositorios, incluidos cambios previos aún sin commit. No se presupone que el HEAD represente toda la implementación instalada. Revisión local, sin delegación: los agentes existentes informaron falta de créditos; no se presenta como revisión independiente. No se consultó ni alteró una base de producción.

## Base reutilizable

Laravel 12.53, PHP 8.5, Livewire 4.2, Tailwind 4, PHPUnit 13; Flutter 3.44.7, Provider/ChangeNotifier, Dio, Hive cifrado y SharedPreferences. Kardex operativo en `inventory_movements`, saldos por producto/ubicación en `inventory_balances`, requerimientos de evento y reservas físicas en `requirement_allocations`. Compras, ventas, despacho, devoluciones, captura inteligente y consignaciones ya utilizan `InventoryMovementService`. Los recibos y operaciones comerciales tienen idempotencia y compensaciones. No se sustituirán estos registros ni se crearán catálogos paralelos.

## Hallazgos confirmados y plan de corrección

| Prioridad | Evidencia inicial | Consecuencia | Corrección |
|---|---|---|---|
| P1 | `EventRequirementService::snapshot` crea requerimientos; `RequirementAllocationService::allocate` exige asignación manual | Crear un evento no aparta mercancía físicamente disponible | Sincronización automática en los puntos de creación/edición reales, conservando adopción explícita del histórico |
| P1 | `EventCoverageService` suma compras esperadas a su simulación | Una proyección puede confundirse con cobertura real | Semáforo basado exclusivamente en asignaciones y entregas; proyección separada |
| P1 | `InventoryMovementService::count` registra diferencia sin revisar asignaciones | Conteo real inferior al apartado deja reservas sin respaldo | Recalcular solo la reserva afectada, alertar eventos e invalidar surtidos afectados, sin impedir el conteo autorizado |
| P1 | Entradas por `InventoryMovementService` no redistribuyen faltantes | La recepción no abastece eventos pendientes | Reposición automática por fecha y antigüedad, sin quitar reservas existentes |
| P1 | `CashierService::context` consulta productos sin ubicación ni existencia | POS ofrece mercancía ausente o comprometida | Catálogo autorizado acotado al disponible real del punto seleccionado |
| P1 | `EventForm::ensureCustomProductsInInventory` puede cargar al pivote un mínimo equivalente a lo pedido sin entrada | El contrato puede inventar existencias antes de adoptar el almacén | Crear catálogo y demanda con saldo cero; solo recibos/conteos autorizados incorporan stock |
| P1 | `Inventory::updateQuantityProducts` contiene deducción heredada directa fuera del Kardex | Una ruta o trabajo antiguo puede producir saldo sin movimiento | Adaptador sin deducción; toda salida requiere confirmación operativa |
| P2 | `InventoryDashboardService`, `InventoryDashboardAggregates` y `InventoryDemandService` realizan proyecciones propias | Indicadores y pantallas pueden diferir; no hay necesidades consolidadas por horizonte | Datos de abastecimiento y planeación compartidos; conservar campos de compatibilidad sin confundir demanda y reserva |
| P2 | Mínimo solo en `products.minimum_stock`; no hay traslado con recepción diferenciada | No hay mínimo por almacén ni tránsito físico rastreable | Política por producto/ubicación y transferencias con salida a tránsito y recepción real |
| P2 | `AdminEventService::update` elimina snapshots si cambia el paquete y bloquea contratos con reservas | Ajustar cantidades no reconcilia diferencias ni conserva todos los snapshots | Reconciliar requerimientos y asignaciones conservando historia y bloqueando reversión ficticia de entregas |
| P2 | Móvil usa listado genérico; faltan necesidades, reservas y transferencias operativas | Web y móvil no ofrecen el mismo circuito de inventario | Flujos móviles reales contra las mismas APIs, sin recalcular existencias en Dart |

## Cobertura inspeccionada

- Modelos Product/Event/Inventory, relaciones polimórficas y pivotes heredados; migraciones operativas, móviles, captura, comercio y autorización.
- Servicios de movimientos, conteos, disponibilidad, protección, selección de productos, asignaciones, requerimientos, cobertura, preparación, picking, despacho, devolución, compras, ventas y operaciones comerciales.
- Rutas API/web, middleware de permisos y alcances WarehouseScope/EventResourceAccess; roles y separación de revisión de ajustes.
- Entradas de eventos operativos, Livewire, API antigua/nueva y servicios administrativos; trabajo UpdateInventory y vías heredadas bloqueadas con HTTP 410.
- Dashboard, Kardex, catálogos y formularios web; listado/operaciones móviles, detalles de eventos, POS y captura inteligente.
- Notificaciones persistidas existentes y tareas programadas; la ampliación no enviará correos, mensajes o compras automáticas.
- Pruebas de stock, conteos, áreas, comercio, captura, autorización, eventos, migraciones y concurrencia existentes. Base verificada de la entrega anterior: 235 pruebas Laravel y 153 Flutter.

La comprobación concurrente con SQLite no acredita el comportamiento de bloqueo de MySQL en producción; se requiere una corrida de staging sobre el motor real. El diseño azul/rosa y la estructura existente del panel se conservan.
