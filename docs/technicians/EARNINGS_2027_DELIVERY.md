# Entrega Full Stack — Ganancias 2027

Se separaron las consultas personales de un evento y el estado de cuenta general, preservando el libro de pagos, conciliaciones, asignaciones, reversiones, auditoría e idempotencia existentes.

## Implementación

- Endpoint individual: `GET /api/technician/events/{event}/earnings`, exclusivamente sueldo/viáticos y subtotal calculado en backend para el empleado autenticado.
- Historial contextual: `GET /api/technician/events/{event}/payment-history`, abonos asignados al evento, sin repetir el total de pagos compartidos ni exponer notas privadas.
- Reporte general compatible: sección/paginación aditivas, resumen y contadores del periodo completo, con base temporal de eventos independiente de la consulta de caja.
- Tarifas/asignaciones: viáticos nullable, snapshots nuevos de propuesta, cero distinto de null, sin confirmación automática y sin completar históricos con tarifas actuales.
- Panel: campos existentes ampliados y permiso de viáticos validado tanto en UI como al guardar; acuerdos existentes se modifican desde el módulo financiero.
- Flutter: hoja individual, dashboard general, historial financiero separado, accesos de Perfil/Eventos, paginación, aislamiento de identidad y logs sin cuerpos financieros.

Detalles: [contrato](EARNINGS_MOBILE_2027.md), [propuestas](ASSIGNMENT_PROPOSALS.md), [integración local](EARNINGS_LOCAL_BRIDGE.md).

## Verificación

PHP8.5.10, Laravel12.53.0 y Livewire4.2.1. Suite final aislada SQLite: **41 pruebas,374 aserciones**; incluye procesos concurrentes y pruebas Livewire. Pint dirigido:14 archivos, correcto. No demuestra bloqueos ni rendimiento de MySQL/MariaDB.

Flutter: **455 pruebas aprobadas y6omitidas**, ejecutadas secuencialmente; análisis sin errores y27observaciones previas. Un último ajuste visual del importe individual volvió a pasar sus15pruebas y10capturas. La integración opt-in se ejecutó separadamente por HTTP local real y pasó: propuestas verificadas, compensación individual, dashboard renderizado, abono500, liquidación1000, otro empleado900yotro evento500 inalterados. Usa autenticación de fixtures del puente, no OAuth de producción.

El servidor localhost se cerró al terminar. Las bases son archivos nuevos bajo `/tmp/psr-earnings-*.sqlite`; el puente rechaza configuración real, hosts remotos y sobrescritura de bases. No se lanzaron servicios ni consultas de producción para esta tarea.

## Migración y orden

La migración `2026_12_22_180000_add_technician_allowance_proposals.php` agrega dos columnas allowance_cents nullable. No hubo backfill. Solo se ejecutó en bases de prueba.

Orden: respaldo y ensayo en motor representativo → migración aditiva → Laravel/panel → Flutter. La app requiere los endpoints nuevos; no sustituye su ausencia por un dashboard filtrado. La confirmación de acuerdos se realiza en Pagos a técnicos al terminar de revisar las propuestas.

Para revertir, preferir volver al código anterior conservando columnas compatibles. Eliminar columnas después de guardar propuestas destruye esos datos; exigir respaldo/exportación y autorización antes de down. Retirar antes el código que consulta las columnas. No modificar pagos o acuerdos para revertir UI.

La guía completa de aplicación/reversión y la evidencia móvil están en el repositorio Flutter:

- `docs/design-system-2027/earnings/README.md`
- `docs/design-system-2027/earnings/RELEASE.md`
- `docs/design-system-2027/earnings/QA.md`
- `docs/design-system-2027/earnings/index.html`

Sin commits, push, despliegues o modificaciones de infraestructura. Se conservaron cambios locales previos.
