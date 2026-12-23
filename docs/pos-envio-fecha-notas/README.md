# Envío por teclado, fecha actual y notas públicas

Implementación local del 21 de diciembre de 2026. Se reutilizaron las cuentas, recibos, enlaces públicos y permisos existentes. Sin dependencias nuevas ni cambios en producción.

## Uso

- **Alt+E** abre las opciones de la cuenta activa y selecciona el costo de envío. Respeta la configuración de atajos, los diálogos abiertos, repeticiones de teclado y bloqueos del POS. Una cuenta lista para cobrar debe volver a selección para modificar el envío; una entrega del circuito híbrido conserva sus restricciones existentes.
- La fecha inicial, las cuentas nuevas, las cuentas abiertas recuperadas y la apertura del cobro toman el día actual de **America/Mexico_City**. El campo del POS es de solo lectura. Al confirmar un nuevo cobro, el servidor fija el día del negocio, sin confiar en la fecha antigua del navegador. La fecha efectiva queda guardada junto al estado duradero del cobro: un reintento posterior a medianoche reutiliza la operación y fecha originales, sin crear una segunda venta. No se modificaron ventas históricas ni las herramientas administrativas de corrección.
- En las opciones de una cuenta se puede usar **Compartir nota mediante enlace público**. La nota de una venta confirmada mantiene su botón de compartir desde el recibo. Ambos permiten copiar, abrir o enviar el enlace por WhatsApp; el cliente lo consulta sin autenticación y puede imprimir/guardar PDF.

## Copias de cuentas pendientes

Los enlaces de cuentas pendientes apuntan a una copia inmutable de la nota emitida, guardada cifrada en `pos_receipt_shares`. El enlace y la copia vencen a los 30 días. La copia pública contiene nombre del cliente, emisor, productos, cantidades, precios, envío y total; excluye teléfono, dirección del cliente, notas internas, costos, IDs y autorizaciones. Emitirla requiere autorización de lectura de la cuenta, productos y precios completos. No registra una venta, pago o movimiento de inventario.

Se identifica **PENDIENTE DE PAGO** y el total no se etiqueta como cobrado. Si el pedido ya tenía un pago verificado, se distingue que estaba pagado al emitir la copia y que falta finalizar la cuenta, con aviso de no pagar dos veces. Si la cuenta cambia, la copia conserva el contenido original y avisa que debe solicitarse una actualización. Si se cancela se identifica la cuenta cancelada; si se finaliza, la copia avisa que se solicite la nota definitiva. Las notas definitivas conservan su lectura y estado actuales.

La creación de la copia y su revisión se protegen con transacción y bloqueo de cuenta; el acceso público reutiliza la firma temporal existente. La URL contiene una referencia cifrada pequeña; no transporta los productos ni el contenido de la nota. Las copias caducadas se conservan en almacenamiento, pero dejan de ser accesibles por el enlace; no se añadió una purga automática de estos registros.

## Migración y verificación

Migración nueva `2027_01_01_000002_create_pos_receipt_shares.php`. Se aplicó únicamente esta migración en MySQL local, tras verificar host/base y conservar los conteos de solicitudes, pagos, ventas y recibos. [Resultado](evidencia/migracion-local.json). No se ejecutaron otras migraciones pendientes ni se emitieron notas de cuentas reales durante la aceptación.

- **145 pruebas PHP / 1,695 aserciones** aprobadas. Incluyen autorización, notas públicas confirmadas y pendientes, copia cifrada estable ante cambios, ausencia de cobros, firma manipulada/caducada, fecha de México en medianoche UTC y reintento al día siguiente sin duplicar la venta. [Salida](evidencia/phpunit.txt).
- **297 pruebas JavaScript** aprobadas; los casos nuevos cubren el cambio de día y Alt+E/foco/repetición/bloqueos. [Salida](evidencia/javascript.txt).
- Chrome real sobre SQLite aislado: Alt+E y captura de envío, generación del enlace desde el POS y acceso HTTP sin cookies/sesión con estado pendiente y total correcto. También pasaron PDF, Alt+P, Alt+X y los flujos de pagos/cancelación existentes. [Resultado](evidencia/resultado.json).
- Pint, build Vite y git diff --check aprobados. Continúa la advertencia existente de tamaño del bundle principal.

[Captura de compartir una nota pendiente](evidencia/enlace-publico-cuenta-pendiente.png). Los datos y el enlace de la captura pertenecen al fixture sintético local.

Se aplicaron AGENTS.md, los estándares TejuinoLabs de Laravel para datos/seguridad y UI/pruebas, y la skill laravel-expert. La fecha contable del primer intento se conserva en recuperaciones para respetar idempotencia y el registro de la operación.
