# Preparación real de productos por evento

Implementación local, 2026-12-31. Laravel 12 / PHP 8.5; Flutter 3.44 / Dart 3.12. El diagnóstico previo y las fases están en [DIAGNOSTICO.md](DIAGNOSTICO.md).

## Estándares aplicados

TejuinoLabs: índices core, Laravel y Flutter; servicios de dominio, transacciones, idempotencia, scopes, preservación histórica y regresiones de inventario. Se mantuvieron las convenciones Laravel del repositorio y ChangeNotifier/Hive/Dio en Flutter, con San Rafael Design System 2027. No se incorporaron dependencias ni arquitecturas de estado nuevas.

## Uso

1. Abrir un evento desde **Preparación de eventos**. La sección principal es **Preparación real**. El paquete contratado permanece en el detalle comercial existente.
2. Elegir almacén y buscar un artículo por nombre, SKU, alias, familia, presentación o código. En Flutter, **Escanear** abre una sesión continua para ese evento y almacén. Un lector físico también puede escribir el código y pulsar Enter.
3. Verificar producto y presentación, seleccionar explícitamente un requerimiento o **Producto adicional**, capturar cantidad física en la unidad de inventario y la cantidad administrativa del requerimiento que cubre. Esta cobertura es una declaración del personal competente, nunca una equivalencia técnica calculada. Una presentación no convierte automáticamente las unidades.
4. Confirmar. Los productos controlados apartan disponibilidad central verificada. Los no controlados exigen reconocer que su disponibilidad no está verificada; no crean saldos, reservas físicas ni movimientos de existencias.
5. **Preparar cantidad** registra separación física completa o parcial. Una preparación parcial conserva la asignación anterior como historial y crea las porciones preparadas y pendientes; conserva exactamente la cobertura total. Piezas y retornables requieren enteros; las unidades que ya permiten fracciones aceptan hasta tres decimales.
6. Para editar, usar **Editar cantidad / producto** antes de preparar. Se conserva el registro anterior como reemplazado; la validación y la nueva reserva son atómicas. Si falla, la reserva anterior permanece intacta. Para liberar, indicar motivo; después del picking se necesita permiso de diferencias. Una entrega o acuse en curso se corrige desde la salida.
7. Los equipos identificados conservan **Equipos identificados y preparación anterior**, con sus códigos/unidades. **Marcar listo** confirma mediante el circuito nativo los equipos capturados y verifica los productos reales. No modifica kits ni identidades.
8. **Entrega al técnico** abre la salida existente. Confirmar cantidades entregadas, recepción por un usuario distinto, pase y liberación. Se permiten entregas parciales. Si después se preparan más artículos, actualizar los preparados en esa salida antes del siguiente acuse.
9. Usar **Equipo en campo / recolección e ingreso** para devolver. Recoger material todavía no reintegra existencias; el ingreso validado separa buen estado y cuarentena. El consumo se declara explícitamente en el circuito de custodia. No se presume por marcar el evento como preparado, entregado o realizado.
10. **Conciliar evento** exige que no queden requerimientos, reservas, custodia pendiente ni incidencias abiertas. Se cierra la logística, no se altera el estado comercial ni se recalculan pagos.

Los filtros muestran pendientes primero, preparados, sustituciones y adicionales. La comparación se exporta a CSV desde el evento. El consolidado de preparación existente incorpora productos reales, almacén, cobertura, reserva, preparación, entrega, recepción, consumo, devoluciones, diferencias y técnicos. Cada línea conserva enlace al evento; no se suman unidades heterogéneas ni se cuentan como vigentes filas reemplazadas.

## Evidencia histórica e independencia

- `event_requirements.original_snapshot` conserva los datos disponibles al crear el requerimiento. Una adición operativa se identifica como tal.
- En eventos heredados no se reconstruyen paquetes antiguos. Antes de la primera modificación se conserva la observación disponible, identificada como `existing_record_at_adoption`; sin adopción se muestra `existing_record_not_original_contract`.
- `actual_snapshot` conserva nombre, SKU, unidad y presentación del producto elegido. Los cambios posteriores del catálogo no reescriben esa evidencia. Los registros heredados sin esa evidencia usan la referencia disponible, sin afirmar que sea histórica.
- Cambios reales no modifican paquetes, productos maestros, precios contratados, cotizaciones ni ganancias de empleados. La conciliación comercial automática queda bloqueada con un mensaje de revisión cuando el evento tiene asignaciones reales; no se convierte una cantidad física de sustitución en una cantidad comercial.
- No se elimina evidencia física. `parent_allocation_id`, pickings derivados y auditoría relacionan las divisiones, reemplazos y entregas.

## Inventario, concurrencia y sincronización

Se reutilizan `requirement_allocations`, `event_pickings`, `event_dispatches`, acuses, recibos, devoluciones, custodia e `inventory_movements`. No existe otro inventario de eventos. `stock_tracked` conserva la decisión de control de existencias de la asignación.

`InventoryTransaction` conserva el bloqueo central y los bloqueos de productos. Se validan disponibilidad libre, protección, exclusiones, almacén y permisos. Las excepciones de reserva protegida requieren permiso, aceptación y motivo, y se registran en el mecanismo existente. No se ignoran exclusiones.

Las cantidades de cobertura se calculan en milésimas enteras. `MobileContract::portion` distribuye proporciones sin multiplicaciones enteras que puedan desbordar y conserva el remanente exacto. La cantidad física de salida se registra una sola vez después del acuse independiente.

Cada comando utiliza UUID y versión del ledger. Un reintento con la misma identidad consulta el mismo resultado; un cambio concurrente responde 409. Flutter reutiliza el outbox Hive por usuario y contexto, sin otra base local. El escáner pausa durante identificación/confirmación, evita duplicados accidentales, confirma con háptica solo al recibir acuse y se detiene ante un envío pendiente. Los conflictos se comparan desde sincronización; no se genera silenciosamente otra operación. El panel conserva el mismo UUID y captura ante una respuesta incierta.

## Permisos

Se reutilizan `events.preparation.view/edit/equipment/quantities/extras/shortages/finalize/deliver/differences/history`, `events.manage`, `events.prepare`, permisos de custodia/devolución y las restricciones de almacén/evento existentes. No se decide por nombre de rol. La recepción sigue siendo independiente de la entrega.

Costos y rentabilidad no se inventan: el ledger de inventario no registra costo histórico por movimiento/asignación. Se devuelve `null` con explicación a quien puede ver costos; el resto no recibe ese bloque. Los importes comerciales y financieros existentes siguen en sus módulos autorizados. No se presenta precio actual de catálogo como costo real ni se calcula margen real con datos incompletos.

## Contrato API aditivo

Mismos prefijos autenticados `/api` y `/inventory/operations`:

| Lectura / operación | Contrato |
|---|---|
| `GET events/{event}/preparation?actual_only=1` | Evento, versión, originales, asignaciones, cantidades derivadas, resumen, permisos e historial autorizado |
| `GET events/{event}/preparation/products` | `warehouse_location_id`, `q` o `scan_code`/`scan_format`; página de 15 resultados, sin recomendaciones técnicas |
| `POST events/{event}/preparation/operations/{action}` | `request_id` UUID, `expected_version`, campos de la acción; respuesta `{data, operation_id}` |

Acciones: `allocate_real`, `update_real`, `prepare_real`, `release_real`, `unavailable_real`, `ready_real`, `departure_real`, `reconcile_real`. Asignación: producto, almacén, presentación opcional, cantidad física, requerimiento/cobertura o adicional, motivo y aceptación cuando no hay control de existencias. Edición agrega `allocation_id`. Preparación usa `allocation_id` y cantidad. Faltante/cancelación usa requerimiento, estado y motivo. Los endpoints anteriores se conservan; los intentos incompatibles de reescribir asignaciones reales requieren revisión explícita.

La lectura `actual_preparation` de la hoja del técnico y `actual_preparation` de las tarjetas son aditivas. Las aplicaciones anteriores conservan sus campos y los equipos originales identificados mantienen su circuito especializado.

## Instalación y reversión

Migración única: `database/migrations/2027_01_22_000001_extend_event_real_product_preparation.php`. Agrega columnas/índices/FK, sin actualizar registros ni reconstruir movimientos históricos. Antes de aplicarla en otro entorno: respaldo probado, revisar pendientes, instalar código compatible y ejecutar las validaciones del proyecto. Esta implementación no autoriza producción.

```sh
php artisan migrate --path=database/migrations/2027_01_22_000001_extend_event_real_product_preparation.php
npm run build
```

La aplicación local se hizo únicamente después de comprobar URL Herd `.test` y MySQL loopback. Se verificaron conteos y hashes de las columnas originales de 16 tablas antes y después: sin cambios en sus registros. No se cambió `APP_KEY`, no se reencriptaron credenciales y no se aplicaron otras migraciones pendientes.

La migración tiene `down`, pero no debe revertirse después de usar el flujo: eliminaría su evidencia adicional. Antes de una reversión operativa, detener escrituras, respaldar, revisar asignaciones/custodia y preparar una estrategia autorizada que preserve el historial. Nunca eliminar registros o movimientos para corregir cantidades.

## Verificación

Ver [VALIDACION.md](VALIDACION.md) y [ADR](../../adr/2026-12-31-preparacion-real-productos.md). Capturas web en [evidencia](evidencia/). Las pruebas usan escenarios y bases desechables; no datos de producción. La cámara física y su lectura óptica dependen del dispositivo y requieren aceptación en un teléfono real.
