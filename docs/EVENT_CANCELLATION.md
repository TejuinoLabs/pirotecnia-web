# Cancelación de eventos

Desde **Eventos → Ver evento → Cancelar evento**, registrar un motivo y pulsar **Confirmar cancelación**. El listado también ofrece el enlace Cancelar. Se requiere `events.manage` y se conserva el alcance de almacén del usuario.

Se reutiliza `AdminEventService::transition`, tanto para web como para la API administrativa existente. La operación bloquea el evento dentro de la transacción de inventario, admite eventos pendientes o confirmados y registra usuario, motivo, estado anterior y fecha en la auditoría. Repetir la cancelación no duplica cambios ni auditorías. La antigua URL DELETE del panel también cancela, exige motivo y conserva el registro.

La cancelación libera reservas, cancela requerimientos pendientes e invalida el picking y los pases de salida sin entregas pendientes. El motor existente reasigna las existencias liberadas a otros eventos. No crea movimientos físicos, no borra contratos, asignaciones o historial y no reembolsa anticipos automáticamente. Las entregas o custodias sin conciliar bloquean la operación y muestran el motivo en el formulario, sin aplicar cambios parciales. Los eventos cerrados requieren el flujo administrativo de reapertura existente.

El evento cancelado sigue visible para consulta, con su estado en el listado y el detalle. Se excluye de la agenda activa y las proyecciones. Los recordatorios nuevos y los trabajos retrasados comprueban el estado actual antes de enviar.

## Despliegue

No requiere migraciones ni dependencias nuevas. Desplegar los archivos PHP, Blade y recursos compilados. Ejecutar `php artisan view:clear` y `php artisan view:cache`, renovar PHP/OPcache según el hosting y reiniciar los workers con `php artisan queue:restart` para cargar la comprobación de recordatorios. No ejecutar migraciones destructivas ni modificar registros reales para habilitar esta función.

## Verificación

`EventCancellationTest` cubre conservación del contrato y anticipo, auditoría, liberación y reasignación de reservas, permisos, alcance, motivo obligatorio, reintentos, estado cerrado, picking preparado, agenda y recordatorios. `TechnicianMobileApiTest` comprueba que una salida sin conciliar bloquea la cancelación web sin modificar saldos ni asignaciones.

Validación final: 357 pruebas y 3,602 aserciones aprobadas en Laravel; compilación Vite y caché de vistas Blade correctas. No se cancelaron eventos ni se cambiaron existencias de la base real durante la implementación.
