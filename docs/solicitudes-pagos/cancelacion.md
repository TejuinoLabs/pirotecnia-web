# Cancelación de solicitudes con pago registrado

Corrección local del 21 de diciembre de 2026. La cancelación operativa y el rechazo de una solicitud ya no usan la restricción de modificación de importes. Se mantienen las restricciones de cambios de productos, tarifas, envío y modalidad cuando existe un pago.

Se permite cancelar o rechazar antes de una venta confirmada, conservando íntegramente el registro del pago o intento de Mercado Pago/transferencia: importe, estado, verificación, aprobador, referencia y fechas. No se marca el dinero como reembolsado ni se invocan servicios del proveedor. El historial y los avisos indican que el pago requiere conciliación. El filtro Pagados sigue reconociendo los fondos que continúan registrados aunque el pedido esté cancelado; el estado de atención identifica su cancelación.

Antes de confirmar la cancelación, el panel advierte que no emitirá un reembolso automático. El cliente ve el pedido cancelado y el aviso correspondiente; desaparecen las acciones para continuar el pago en el seguimiento. Un Checkout externo ya abierto no se revoca con esta cancelación: si posteriormente se recibe un pago, su notificación conserva el registro para conciliación y no reabre ni entrega el pedido.

Los borradores vinculados a pedidos cancelados/rechazados incluyen un bloqueo de cobro/entrega. Si ya existe una venta confirmada o una entrega de consignación, se conserva el flujo de cancelación del POS. Si el cobro está en proceso o su resultado es incierto, se exige revisarlo en el POS antes de cerrar la solicitud. Se mantienen permisos, asignación, revisiones, transiciones y auditoría.

Verificación: 135 pruebas PHP / 1,623 aserciones y 295 pruebas JavaScript aprobadas; Pint, Vite y git diff --check correctos. Continúa la advertencia existente del bundle principal. Los casos nuevos prueban transferencia aprobada intacta, intentos de Mercado Pago creados/en proceso/aprobados/fallidos, ausencia de solicitudes HTTP al proveedor y bloqueo de checkout posterior. Chrome verificó el aviso, la cancelación y el pago conservado sobre datos sintéticos, sin excepciones de JavaScript.

- [PHPUnit](evidencia/cancelacion/phpunit.txt).
- [JavaScript](evidencia/cancelacion/javascript.txt).
- [Chrome](evidencia/cancelacion/resultado.json).
- [Captura de pedido cancelado y pago conservado](evidencia/cancelacion/pedido-cancelado-pago-conservado.png).

Sin migraciones nuevas, cambios en producción ni cancelación de pedidos reales. Se aplicaron AGENTS.md, los estándares TejuinoLabs de principios, trabajo incremental y Laravel (datos/seguridad y pruebas/UI), y la skill laravel-expert. Se reutilizaron los servicios y mecanismos existentes sin dependencias nuevas.
