# Confirmación de venta a crédito en el POS

## Corrección

El diálogo de finalización usaba los textos y controles de cobro de contado para una venta totalmente a crédito. El importe exigible de cero era correcto, pero mostrar efectivo recibido, cambio y “Confirmar cobro” confundía la modalidad.

Para `sale_mode=credit`, la pantalla indica **Confirmar venta a crédito** y muestra el importe que queda pendiente en la cuenta del cliente. Cuando no hay importe exigible, oculta los métodos de pago, captura de dinero, sugerencias de efectivo y cambio. La confirmación conserva la modalidad y envía cero dinero recibido; no crea un pago ficticio. El foco no se dirige al campo de efectivo oculto.

Se conserva la regla actual del envío: se cobra de contado y no se añade a la deuda de mercancía. Una venta a crédito con envío mantiene visibles los medios para cubrir exclusivamente ese importe. Las ventas de contado conservan sus controles de cobro.

## Validación de mercancía

El mensaje “Selecciona mercancía activa controlada por cantidad” provenía de `OperationService`, no de una exigencia de pago en efectivo. Crédito, consignación y operaciones mixtas siguen requiriendo referencias activas con inventario por cantidad y sin control de activos individuales.

La proyección del borrador ahora identifica por nombre los artículos sin control de inventario que impiden confirmar crédito o consignación. La validación comercial distingue artículo inactivo, control de inventario desactivado e identificación individual. El carrito y los saldos se conservan cuando falla la validación. No se activan productos ni se cambia su modalidad de inventario automáticamente.

No se modifican contratos, tablas, tarifas, autorizaciones ni reglas de deuda. La confirmación real sigue pasando por las transacciones e idempotencia existentes. La cuenta concreta de la captura no apareció en la conexión MySQL local consultada; no se registró ninguna venta real ni se modificó el catálogo para simular su resolución.

## Verificación

- `PosMixedCheckoutTest`: regresión de venta a crédito sin envío con deuda, descuento de existencia, cero pagos e idempotencia; bloqueo anticipado con nombre de artículo sin control de inventario y sin escrituras financieras.
- `pos-credit-checkout.html`: diálogo real con estado sintético del POS; crédito sin dinero recibido, importe de deuda, cobro de envío y recorrido de contado.
- Regresión dirigida con `CommercialTest`, pruebas de estado de POS y compilación Vite.

Estándares aplicados: TejuinoLabs para corrección de defectos, integridad y concurrencia, Laravel y pruebas de operaciones críticas. Se conserva la validación de inventario y se corrige su presentación anticipada.
