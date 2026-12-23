# Propuestas de sueldo y viáticos por asignación

Se amplía la tarifa predeterminada existente con `allowance_cents` nullable y se agrega el mismo campo a `employee_event`. El sueldo propuesto continúa en `employee_event.salary`. Son propuestas, no acuerdos confirmados ni deudas exigibles.

El panel Pagos a técnicos permite configurar ambos valores mediante el servicio de conciliación existente, con versión optimista, auditoría y permiso adicional vigente de viáticos cuando corresponda. Omitir allowance en un cliente anterior conserva su valor; enviarlo vacío lo deja por definir; cero es explícito.

El formulario de evento propone la tarifa al agregar un empleado nuevo. Permite ajustar o borrar la propuesta autorizada del evento y persiste sus valores. No crea automáticamente `technician_compensations`. Para confirmar un acuerdo se usa Pagos a técnicos. Los acuerdos existentes bloquean cambios en sus propuestas desde el formulario, preservando abonos e historial.

La asignación administrativa por API aplica AssignmentProposals solo a empleados recién agregados; no cambia datos de asignaciones existentes. Cambiar una tarifa no actualiza asignaciones anteriores, acuerdos ni conciliaciones. No se realiza backfill. Los importes null históricos continúan desconocidos.

La migración `2026_12_22_180000_add_technician_allowance_proposals.php` es aditiva y no modifica filas históricas. Antes de desplegar el código que consulta las nuevas columnas debe ejecutarse mediante el procedimiento autorizado de migración. No fue ejecutada en producción. Revertirla elimina únicamente esas columnas nuevas y sus propuestas de viáticos; evaluar respaldo antes de rollback.

Validación aislada (SQLite :memory:): AssignmentProposalsTest, EarningsWorkspaceTest y EventEmployeeSalaryTest: 21 pruebas,185 aserciones aprobadas. Se verifican cero, null, propuesta sin acuerdo automático, tarifas posteriores sin efecto histórico y abonos existentes. Esto no prueba los bloqueos concurrentes de MySQL/MariaDB. Formato dirigido con Pint y diff check sin incidencias. Sin commits ni despliegues.

Los valores actuales no se proponen para eventos históricos ni fechas desconocidas/inválidas. API y formulario consultan la fecha/hora del evento en `mobile.event_timezone`; una asignación histórica nueva conserva sus importes desconocidos y cualquier valor explícito existente (incluido0). Pruebas adicionales:8pruebas/51aserciones aprobadas para propuestas e integraciónLivewire, incluida la denegación de viáticos manipulados y la exclusión de históricos.
