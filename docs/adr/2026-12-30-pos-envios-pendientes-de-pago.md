# Deuda por venta de entrega a domicilio

Estado: implementado localmente.

El usuario requiere finalizar una venta con una deuda por cobrar, emitir la nota como no pagada y cobrar después. Las cuentas abiertas no representan una venta definitiva y el crédito comercial existente exige una cuenta de temporada y responsable, además de reglas propias para el envío. No se alteran esos circuitos.

Se añade una deuda única vinculada a la venta ordinaria. Se crea en la misma transacción que la venta y el movimiento de inventario. El recibo original registra cero dinero cobrado y conserva el total por separado. Una liquidación completa e idempotente se guarda cifrada y genera un ingreso en caja sin volver a ejecutar la venta. Las proyecciones internas, PDF y públicas muestran el estado vigente sin reescribir el recibo original.

Esta decisión mantiene separados venta e ingreso real, permite clientes de entrega sin cuentas comerciales y conserva la trazabilidad. Implica una migración aditiva y adaptar a la nueva fuente los reportes externos que sumen exclusivamente recibos originales. Inicialmente se admite una sola liquidación completa; los abonos parciales requieren ampliar el registro de movimientos de deuda. Las cancelaciones y el ámbito de permisos siguen las rutas existentes.
