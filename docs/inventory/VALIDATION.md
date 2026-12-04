# Matriz de validación de inventario

Entorno: PHP 8.5 / Laravel 12, SQLite aislado, Flutter 3.44.7. No se utilizaron registros ni conexiones de producción. Los fixtures automatizados son exclusivamente de prueba y no se incluyen en la operación del sistema.

## Ejecuciones

- Laravel completo: **270 pruebas, 2,846 aserciones**, sin fallos. Comando: `php -d memory_limit=512M vendor/bin/phpunit`. Log local: `/tmp/inventory-all-tests.log`.
- Flutter completo: **175 pruebas**, sin fallos, incluidas regresiones visuales anteriores del POS. Log: `/tmp/inventory-flutter-all.log`.
- Análisis estático de inventario, POS, integración administrativa/técnica, captura y cliente HTTP: sin incidencias. Log: `/tmp/inventory-flutter-analyze.log`.
- Android debug: compilación correcta (`build/app/outputs/flutter-apk/app-debug.apk`); iOS Simulator arm64: **BUILD SUCCEEDED**, sin firma. Logs: `/tmp/inventory-android-build.log` y `/tmp/inventory-ios-build.log`.
- Blade: compilación correcta y vistas compiladas de prueba limpiadas. Log: `/tmp/inventory-blade.log`.
- Vite: compilación correcta. Log: `/tmp/inventory-vite.log`.
- Chrome de inventario: cuatro tamaños (390×844, 1366×1024, 1024×1366, 800×1280), conteo con respuesta perdida, cuerpo/UUID congelados, eventos afectados, necesidades, exportación, tránsito/recepción y texto al 200 %. 17 aserciones por tamaño; además 36 por tamaño del POS y 8 por tamaño en el Blade real de inventario (teléfono y escritorio). Total: 228 aserciones de navegador. Se inspeccionaron capturas del panel real y se corrigió el contraste de las tarjetas móviles.
- Flutter: formularios y navegación probados en 390×844, 800×1280 y 1366×1024 con texto del sistema al 100 % y 320 %, sin recorte de escala ni desbordamientos.
- Concurrencia real: procesos PHP separados y conexiones independientes contra archivos SQLite temporales: confirmación repetida de captura, traslados competidores y venta frente a reserva de evento. El motor real de producción sigue pendiente de validación en staging.

## Correspondencia de escenarios obligatorios

| # | Escenario | Evidencia automatizada |
|---:|---|---|
| 1 | Alta | `InventorySupplyTest::test_quick_entries_and_exits_are_audited_and_idempotent`, pruebas de captura y recepción de compras |
| 2 | Baja | Misma prueba de entradas/salidas; movimientos de venta y despacho operativos |
| 3 | Ajuste positivo | `test_positive_count_refills_pending_event_without_manual_allocation` y `InventoryCountTest` |
| 4 | Ajuste negativo | `test_physical_count_can_reduce_reserved_goods_and_reports_affected_events` |
| 5 | Evento suficiente | `test_sufficient_partial_and_empty_events_reserve_only_real_units` y creación API/snapshot existente |
| 6 | Evento parcial | Misma prueba; cantidades reales reservadas y faltantes |
| 7 | Evento sin stock | Misma prueba; cero reservas ficticias y físico sin negativos |
| 8 | Cancelar/liberar | `test_cancel_releases_to_next_pending_event_without_stock_movement`; integración administrativa cancelar/reabrir |
| 9 | Modificar cantidades | `test_changes_release_only_the_delta_and_keep_kardex_unchanged`; contratos y requerimientos operativos |
| 10 | Eliminar producto | `test_requirement_add_change_remove_are_idempotent_and_parent_scoped`; retirada de mercancía entregada sin devolución ficticia |
| 11 | Reabastecer | `test_restock_prioritizes_nearest_event_without_stealing_existing_reservations`; recepción de compra y conteo positivo |
| 12 | Venta disponible | `test_sale_cannot_consume_reserved_units_and_failed_sale_has_no_side_effects`; caja y comercio existentes |
| 13 | Intento de vender reservado | Misma prueba; caso de cajero con roles de almacén y punto asignado |
| 14 | Venta/reserva simultánea | `InventoryConcurrencyTest::test_sale_and_event_reservation_cannot_commit_the_same_units`, con dos procesos reales |
| 15 | Entrega sin doble descuento | `test_actual_dispatch_consumes_reservation_once_and_real_return_refills_next_event`; reintento con misma clave |
| 16 | Devolución | Misma prueba, `OperationalInventoryTest` y `test_identified_event_assets_follow_physical_dispatch_and_real_return` |
| 17 | Conteo afecta reservas | Prueba de conteo 150→123; invalida surtido y permite nueva preparación; fondo compartido cubre desde otro almacén sin aviso transitorio |
| 18 | Distribuidores | Suite `Commercial`: entrega única, ventas desde ubicación comercial, pagos sin salida de matriz, devolución y separación de responsables |
| 19 | Transferencias | `test_transfer_is_in_transit_until_receipt_and_repetition_does_not_duplicate_movements`; captura confirmada y activos en tránsito; concurrencia de traslados |
| 20 | Roles | `test_warehouse_scope_and_distributor_role_cannot_mutate_other_locations` y suite `Authorization`; alcance de eventos, inventario, punto y aprobación independiente |
| 21 | Duplicados | UUID en movimientos, requerimientos, despachos y devoluciones; confirmación de una captura por dos procesos; recuperación cifrada y cuerpo congelado Flutter |
| 22 | Alertas | `test_same_stock_notification_is_not_duplicated_on_repeated_reads_or_policy_updates`; inconsistencias deduplicadas; solo estado final tras reasignación |
| 23 | Necesidades | `test_needs_counts_deficits_once_and_honors_horizon_and_local_minimum`; pendientes de compra sin disponibilidad y requerimientos genéricos explícitos |
| 24 | Web/móvil | `test_web_session_and_mobile_api_receive_the_same_authoritative_inventory_values`; pruebas de modelo/widget Flutter y Chrome contra contratos reales del módulo |
| 25 | Migración/historia | `test_supply_migration_is_resumable_and_preserves_existing_history`; conteos y Kardex compensatorio; custodia histórica conservada |

## Recorrido manual antes de habilitar producción

1. Iniciar sesión con administrador, encargado de almacén, técnico asignado, cajero con punto asignado y distribuidor. Comprobar accesos efectivos y una ubicación ajena para cada cuenta restringida.
2. Dar de alta un producto real con unidad e imagen, clasificación de venta ordinaria cuando corresponda y mínimo. Registrar recepción documentada o conteo real. Comparar físico, reservado, disponible y Kardex en web y Flutter.
3. Crear eventos reales de validación en staging con demanda suficiente, parcial y sin stock. Verificar semáforo, cantidades y aviso de mínimo. Repetir como cotización: no debe reservar.
4. Cambiar cantidades, retirar un producto, mover la fecha y cambiar el almacén. Verificar únicamente deltas. Cancelar antes de despacho: el físico no cambia y el siguiente evento recibe la reserva liberada.
5. Recibir mercancía y comprobar prioridad fecha/antigüedad. Cambiar la política con un usuario autorizado y revisar auditoría; no deben quitarse reservas válidas existentes.
6. Surtir, identificar series si aplica, confirmar despacho y verificar físico/reservas. Un técnico distinto verifica recepción, cantidades y series. Emitir el pase con vigencia elegida; comprobar bloqueo ante diferencias y revocación al modificar carga.
7. Registrar cantidades realmente consumidas, devueltas, dañadas o perdidas. La creación de la devolución no aumenta stock: su recepción confirmada sí incorpora las unidades recibidas. Verificar ubicación, condición y responsable de cada activo.
8. Ejecutar un conteo inferior a lo apartado. Revisar antes/después, ajuste, eventos afectados, surtidos invalidados y nuevos avisos. Probar también saldo desactualizado: consultar el saldo nuevo y confirmar otra vez la cantidad física real.
9. Enviar un traslado por formulario y por captura texto/voz/foto revisada. El destino debe mostrar tránsito y cero disponibilidad nueva hasta que su personal confirme recepción. Repetir confirmaciones sin duplicar salidas ni entradas.
10. Registrar entrega en consignación, venta reportada, pago y devolución con el módulo comercial. El pago y la venta reportada no deben descontar nuevamente matriz.
11. Abrir POS en dos sesiones. Cambiar de punto descarta el borrador previa confirmación. Intentar vender lo reservado y competir por las últimas unidades; comprobar comprobante único y saldo final.
12. Interrumpir conexión después de enviar una entrada/cobro. En Flutter cerrar/reabrir con la misma cuenta y recuperar la solicitud sin modificar cuerpo o clave; otra cuenta no puede verla. En web reintentar en el formulario conservado.
13. Consultar necesidades por horizontes y fechas, eventos relacionados, Kardex por producto/ubicación/usuario/fecha y CSV completo. Guardar el CSV en Android/iOS físicos y comprobar permisos del sistema, cámara, micrófono y lectores de pantalla.
14. Ejecutar reconciliación de lectura y contrastar muestras con conteo físico y documentos. Resolver diferencias mediante movimientos autorizados; nunca modificar saldos directamente ni borrar historia.

Las pruebas manuales de personal, dispositivos físicos, firma/distribución, entorno real y motor de producción no se realizaron desde esta sesión. Su resultado debe registrarse por el responsable del despliegue.
