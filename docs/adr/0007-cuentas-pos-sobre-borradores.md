# Cuentas POS sobre los borradores existentes

Estado: implementado y verificado localmente; activación habitual pendiente.

## Contexto

El POS necesita carritos simultáneos, recuperación, cola compartida y operaciones entre cuentas sin duplicar ventas, stock, consignaciones o reglas comerciales. Los clientes anteriores dependen de la semántica de un borrador activo por dispositivo.

## Decisión

Extender `pos_drafts`/`pos_draft_items` con metadatos y una marca de cuenta gestionada. Mantener las rutas y restricción originales en el espacio legacy. Proyectar los estados de cuenta desde sus estados actuales y metadatos de disponibilidad/cierre.

Reutilizar `PosDraftService`, su presentador, precios, promociones, descuentos, confirmación, caja, consignaciones y `InventoryTransaction`. Mover/dividir/unir cotiza y confirma con ese motor; la vista previa siempre revierte su transacción y la confirmación comprueba revisiones y huella. Las fichas se vinculan a las cuentas, no al producto ni a la venta final.

El cliente mantiene marcos independientes por UUID y captura cada solicitud antes de enviarla. La cuenta activa es por pestaña, no una selección global impuesta a otros operadores. Los respaldos locales usan Web Crypto/IndexedDB con clave no extraíble en memoria; el servidor autenticado entrega la clave de dispositivo cifrada en reposo. No persistir la clave junto con los datos. Polling de resúmenes en vez de introducir WebSockets.

La nota pública se sirve mediante URL temporal firmada por Laravel y una proyección explícita de la nota registrada. No depende de autenticación ni del contexto seleccionado de un visitante, y no habilita acciones de venta. El emisor necesita autorización para crear el enlace.

## Consecuencias

Se conserva un solo motor financiero y la compatibilidad anterior. Las mutaciones multi-cuenta utilizan la serialización transaccional existente; la aceptación incluye concurrencia real en InnoDB. La lista pagina sin limitar el total de cuentas y se midieron 20/50 en el navegador.

La recuperación de un navegador cerrado necesita autenticación y conectividad para obtener la clave; no es un inicio de sesión offline. Las notificaciones por polling tienen retraso acotado. No se fragmentan carritos con vínculos operativos cuyo cierre deba mantenerse en su módulo original. Los enlaces públicos vencen a los 30 días, sin revocación individual anticipada.

El rollback se realiza desactivando aperturas, conservando datos y lectura compatible. La migración es aditiva y no permite borrar historial con `down`. No se modificó producción ni la base de datos habitual.

Detalles y evidencias: [cuentas abiertas](../pos-cuentas/README.md), [bitácora](../pos-cuentas/avance.md).
