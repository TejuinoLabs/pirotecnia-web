# Solicitudes agrupadas por pago y aprobación de transferencias

Implementación local del 21 de diciembre de 2026. Se reutilizan el listado, las bandejas, el registro de pagos de pedidos y la finalización existente del POS. No hay nuevas dependencias ni cambios en producción.

## Uso

En Solicitudes del catálogo aparecen filtros de pago: Todos, Pagados, Pendientes de pago, Por transferencia y En efectivo. Se conservan las bandejas Nuevas / En atención / Historial / Todas, la búsqueda y los demás filtros. El estado de atención es independiente del pago; por ejemplo, una solicitud puede estar Recibida y Pagada. Pagados/Pendientes son estados; Transferencia/Efectivo son métodos y pueden incluir pedidos ya pagados. Los contadores de pago se calculan sobre la bandeja y búsqueda actuales, por lo que no se deben sumar como categorías excluyentes.

Un pago se considera confirmado por verificación de Mercado Pago, por una transferencia aprobada o por la nota de una venta efectivamente completada. Seleccionar método, enviar un pedido, mandar un comprobante o cambiar su estado de preparación no equivale a pagar. Las ventas canceladas y pagos cancelados/reembolsados no se presentan como pagados activos.

Para aprobar una transferencia, abrir el detalle, capturar el importe y la referencia bancaria, marcar que se verificó el ingreso en el banco y pulsar Aprobar pago por transferencia. Se requiere `sales.payment.approve` y acceso a las solicitudes. El importe debe coincidir con el total del pedido, incluido envío. No se aceptan pagos parciales, importes desconocidos, solicitudes cerradas ni ventas ya cobradas o en proceso de cobro. La validación es manual contra el banco: el sistema no verifica automáticamente un comprobante de WhatsApp.

La aprobación bloquea el pedido contra cambios de precio/productos/modalidad. En el POS aparece como pagado y no se vuelve a recibir dinero. Al confirmar la venta, el importe se registra como transferencia con la referencia previamente verificada. La aprobación por sí sola no crea venta, nota, turno de caja ni movimiento de inventario. La operación se registra en auditoría y conserva aprobador/fecha. Los reintentos con la misma referencia de operación, actor, importe y referencia bancaria son idempotentes; otro intento sobre el mismo pedido se rechaza. No se incorporó una herramienta para revocar anticipos aprobados ni emitir devoluciones bancarias; requieren conciliación en el proceso financiero autorizado.

## WhatsApp del cliente

En las instrucciones de transferencia hay dos enlaces: Abrir chat de WhatsApp y Enviar comprobante por WhatsApp. Usan el teléfono institucional ya configurado en `public-website.phone`. El mensaje del comprobante contiene el folio una vez creado el pedido y en su seguimiento. El cliente adjunta y envía manualmente su imagen o PDF en WhatsApp; abrir el enlace no envía un mensaje ni confirma dinero. Después de la aprobación se muestra Pago confirmado y se retira la solicitud de comprobante del seguimiento.

## Datos y compatibilidad

Migración `2027_01_01_000001_support_verified_request_transfers.php`: amplía `public_request_payments` con proveedor (por defecto mercadopago), aprobador y referencia bancaria. Se mantiene un único pago por solicitud y su importe/snapshot; se preservan los registros anteriores de Mercado Pago. No se duplicó un libro de pagos. Las notificaciones y Checkout de Mercado Pago rechazan registros pertenecientes a transferencia.

Solo se aplicó esta migración en MySQL local después de verificar host y base. Se conservaron los conteos de solicitudes, pagos, ventas y recibos. [Resultado](evidencia/migracion-local.json). También se probó sobre SQLite aislado. No se aplicaron otras migraciones pendientes.

El método de pago sigue dentro de los datos cifrados del cliente. El listado proyecta clasificaciones con cursor y joins para evitar consultas por fila; no crea un índice paralelo de información personal. Para historiales muy grandes, este recorrido puede requerir una futura proyección materializada de clasificación, fuera de esta implementación.

## Verificación

- 132 pruebas PHP / 1,570 aserciones aprobadas: catálogo, colaboración, cuentas del POS, checkout, correcciones y borradores. Se verificó además el caso de transferencia elegida y pago final en efectivo: el listado usa el medio cobrado y el seguimiento retira la petición de comprobante. Una regresión final de cuatro casos pasó con 69 aserciones. Se probaron aprobación, permisos, importe/revisión incorrectos, confirmación explícita, método incompatible, reintentos, grupos, bloqueo de modificaciones, doble cobro y finalización idempotente. [Salida](evidencia/phpunit.txt).
- 295 pruebas JavaScript aprobadas. [Salida](evidencia/javascript.txt).
- Chrome: configuración y pedido por transferencia, enlaces wa.me con folio (sin enviar mensajes), aprobación desde el panel, filtro Pagados y seguimiento confirmado, junto con PDF/Alt+P/Alt+X existentes. Sin excepciones JavaScript. [Resultado](evidencia/resultado.json).
- Pint, build Vite y git diff --check aprobados. Continúa la advertencia del bundle principal.

Capturas con datos sintéticos: [solicitud aprobada](evidencia/solicitud-transferencia-aprobada.png), [grupo Pagados](evidencia/solicitudes-pagadas.png).

Se aplicaron AGENTS.md, estándares TejuinoLabs de Laravel para datos/seguridad y UI/pruebas, y la skill laravel-expert. Se mantuvieron permisos, revisiones, idempotencia y procesos de inventario existentes. No se realizaron transferencias, cargos reales ni envíos de WhatsApp.

## Cancelación operativa

Las solicitudes con pagos pueden cancelarse antes de una venta confirmada, conservando el pago para conciliación y sin emitir reembolsos. Consulta [la corrección y sus pruebas](cancelacion.md).
