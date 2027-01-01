# Preparación real de productos por evento: auditoría y plan

Fecha de inicio: 2026-12-31. Implementación local; no autoriza producción, publicación de commits ni sustituciones técnicas automáticas.

## Diagnóstico inicial, previo a cambios de código

Laravel 12/PHP 8.5 y Flutter con Dart >=3.12/Flutter >=3.44. La app utiliza Provider/ChangeNotifier, Dio, Hive, GetIt y GoRouter; se conserva esa arquitectura y San Rafael Design System 2027.

### Infraestructura aprovechable

- `EventRequirementService`: copia requerimientos a `event_requirements`, conserva snapshot y registra modificaciones. La conciliación comercial puede actualizar esa copia; falta distinguir la observación histórica original de su versión operativa actual. No se puede reconstruir el paquete antiguo para eventos que no conservaron esa evidencia.
- `requirement_allocations`, `RequirementAllocationService`, `InventoryAvailabilityService`, `InventorySupplyService` e `InventoryTransaction`: reservas centrales, bloqueo de producto, liberación y serialización. La asignación actual exige candidatos compatibles y existencias verificadas.
- `event_physical_preparation_items`/`EventPhysicalPreparation`: captura física, faltantes, identificaciones y revisión con huella/versionado. Su clave única por requerimiento limita la captura a una referencia física por partida.
- `event_pickings` y `event_picking_items`: evidencia de preparación verificable; no se necesitan nuevos balances de eventos. La confirmación actual exige completar la asignación completa.
- `EventDepartureService`, `EventHandoffService`, `EventDepartureAllocation`: entregas parciales, recepción independiente, división de surtidos verificados, liberación física y despacho central. El descuento definitivo ya se realiza una vez en `EventDispatchService`.
- `EventCustodyService`, `EventCollectionService`, `EventCustodyReconciliationService` y `EventReturnService`: custodia real, declaraciones, recepción física, devolución, consumo explícito, daños, diferencias y movimientos compensatorios. Se conservan sus restricciones de firma e identidad.
- `EventPreparationBoard`, `EventTechnicianSheet`, documentos y auditoría: tableros, asignaciones técnicas, evidencia y reportes existentes.
- Flutter: `MaterialControlRepository` ya conserva capturas, outbox por usuario/recurso, UUID, versiones, conflictos y estado pendiente. `EventOperationDetail`, checklist, búsqueda de equipos, cámara `mobile_scanner` y pantallas de entregas/devoluciones ya existen.
- Web: `event-preparation.js`, tablero y workspace operativos existentes. Deben recibir la comparación original/real dentro del evento.

### Brechas confirmadas

1. Falta una operación manual de producto físico que permita varias referencias por requerimiento y mercancía adicional, conservando la asignación original y su motivo.
2. La preparación física de una referencia no expresa adecuadamente preparación parcial entregable de múltiples referencias.
3. No se puede incluir mercancía sin control de existencias en el circuito normal sin exigir inventario verificado.
4. Se requiere conservar una evidencia inicial separada del snapshot operativo que la conciliación puede modificar.
5. Falta un flujo móvil continuo de código físico -> presentación -> requerimiento/adicional -> confirmación -> siguiente lectura, sin correspondencias técnicas automáticas.
6. Las cantidades de unidades/presentaciones distintas no deben confundirse: la cantidad física y la cobertura administrativa del requerimiento deben ser explícitas.
7. La lectura de asignaciones/entregas/devoluciones debe reconciliar las entidades actuales; no considerar consumido todo lo entregado.

Los cambios locales de catálogo/POS/web y Flutter encontrados al inicio pertenecen a trabajos anteriores y se preservan.

## Plan incremental

1. **Persistencia compatible:** ampliar requerimientos con evidencia histórica nullable y asignaciones con presentación, cantidad que cubre del requerimiento, origen manual, modalidad de inventario y motivo. Mantener tablas, FK y ledger centrales. Sin backfill ni movimientos retroactivos.
2. **Coordinación y API:** operaciones explícitas dentro de `events/{event}/preparation`, con versión/UUID, autorización por evento y almacén; selección manual, preparación parcial, cancelación auditada y consulta comparativa. Reusar búsqueda/identificación y disponibilidad existentes.
3. **Movimientos:** reservar solo mercancía controlada y verificada; la separación física no descuenta. Preparación parcial divide evidencia manteniendo cantidades exactas. Reusar salida/entrega/recepción/custodia/devolución ya existentes; mercancía no controlada conserva trazabilidad administrativa sin crear balances ni movimientos ficticios.
4. **Web:** comparar requerimiento original, asignaciones reales y cantidades por estado; búsqueda/lector, motivos, acciones y errores por operación, vínculo a entrega/conciliación/historial existentes.
5. **Flutter prioritario:** componente integrado al evento, pendientes primero, captura por requerimiento y por código, cámara continua con pausa durante confirmación, búsqueda manual, evento siempre explícito, outbox y comparación de conflictos existentes.
6. **Reportes y conciliación:** proyección de asignado/reservado/preparado/entregado/recibido/devuelto/consumido/pendiente sobre registros confirmados. Costos históricos solo si existe evidencia confiable y permiso; no usar precios actuales ni modificar el contrato o pagos.
7. **Verificación:** aislamiento entre eventos del mismo paquete, cantidades y permisos, duplicados/concurrencia, mercancía no controlada, entregas/devoluciones, regresión del ledger y herramientas; Flutter analyze/tests y recorrido conectado contra SQLite sintético. Aplicación local de migraciones solo con comprobación de entorno; sin producción.

## Decisiones de integridad

- No se modifica el paquete maestro, el catálogo, el precio contratado ni las ganancias del técnico desde preparación.
- Un dato heredado sin evidencia inicial se presenta como información disponible al adoptar el flujo, nunca como certeza histórica reconstruida.
- Una sustitución es una selección y declaración administrativa del personal autorizado, con motivo y cobertura explícita; no se sugieren equivalencias ni parámetros pirotécnicos.
- Toda operación confirmada lleva evento, usuario, versión e identificador idempotente. Los errores de conexión no se presentan como confirmaciones.
- Las entregas con custodia o movimientos se corrigen por los circuitos existentes, sin borrar su historia.
