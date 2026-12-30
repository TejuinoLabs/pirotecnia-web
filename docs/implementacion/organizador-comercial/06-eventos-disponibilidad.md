# Fase 6. Conversión y disponibilidad real

`ConvertCommercialRequest` requiere una cotización vigente aceptada y revisión actual. Bloquea solicitud/cotización e identidad comercial; reutiliza clientes por teléfono normalizado o correo. Ante coincidencias ambiguas exige selección explícita autorizada; no reactiva clientes inactivos. Crear o seleccionar expresamente un cliente requiere `customers.manage`.

El esquema de Eventos exige paquete. Al convertir, el operador debe seleccionar un paquete existente si la solicitud no tenía uno. Se crea un solo `Event` pendiente, se vincula descriptivamente el paquete y se conserva el total de la cotización. Si no se indicó horario, 00:00 funciona como marcador pendiente de validación; las notas lo aclaran. Repetir la conversión devuelve el evento ya vinculado.

No se ejecutan servicios de reserva, preparación, salidas, personal, equipos, pagos ni autorización del portal. La operación continúa por los módulos existentes.

## Regla confirmada por el usuario

Todos los eventos registrados en `events` cuentan para el semáforo de su `event_date`, independientemente de que estén pendientes, confirmados, preparados o en otro estado. **Cancelados (`cancelled`) y rechazados (`rejected`) liberan la fecha.** Los estados nulos también cuentan. Una solicitud comercial que todavía no se convirtió no es un evento y no ocupa fecha.

Se conservan los umbrales configurados de disponibilidad limitada/consulta. Una restricción manual puede aumentar el nivel de ocupación; una apertura manual no puede disminuir la ocupación real registrada. Las fechas pasadas permanecen grises.

La página y su endpoint `GET /disponibilidad/datos?month=AAAA-MM` calculan la proyección desde los registros actuales y no admiten caché HTTP. El calendario se actualiza al volver a enfocar la página y cada 60 segundos mientras esté visible. Reprogramar mueve la ocupación de fecha sin publicar manualmente. La respuesta pública solo entrega fecha, estado y etiqueta; no entrega conteos, nombres ni información operativa.
