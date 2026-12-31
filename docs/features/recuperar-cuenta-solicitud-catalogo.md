# Recuperar una cuenta del catálogo cerrada sin venta

## Causa

Cerrar una cuenta desde el POS conserva sus partidas y la marca como `cancelled`. La solicitud del catálogo conserva su `draft_id` y sigue activa. Al pulsar nuevamente **Confirmar venta en POS**, `PublicCatalogService::convert` devolvía el UUID cancelado; el POS rechazaba esa cuenta con «La cuenta fue cerrada desde otro dispositivo».

## Comportamiento

La acción existente de preparar la venta recupera la misma cuenta cancelada cuando su solicitud sigue confirmada, en preparación, lista o con entrega autorizada. El usuario debe ser su responsable asignado y conservar permisos de venta y edición de la cuenta en el ámbito correspondiente. La recuperación se realiza al volver a pulsar la acción; no al consultar la solicitud.

`PosDraftService::recoverCancelledPublicRequest` bloquea la solicitud y el borrador dentro de una transacción, comprueba que continúan vinculados y conserva la aceptación vigente de la propuesta. Solo restablece el estado editable suspendido, limpia las marcas de cierre y envío a caja e incrementa la revisión. Conserva UUID, número de cuenta, partidas, precios, notas, cliente y descuentos. Las fichas físicas liberadas al cerrar no se reasignan automáticamente.

Una solicitud cancelada, rechazada o completada no permite esta recuperación. Una cuenta con venta, checkout, captura de cobro o intento de pago POS activo tampoco puede recuperarse por esta vía. Las cuentas confirmadas, consignadas o fusionadas no se reabren. Repetir la acción después de recuperar devuelve la misma cuenta y no repite la recuperación ni crea otra venta.

Los eventos `pos_draft_recovered` y `public_request_account_recovered` conservan la trazabilidad del cierre y la recuperación sin registrar datos de contacto. La actividad interna muestra **Cuenta recuperada para continuar en el POS**. El endpoint y su respuesta mantienen el contrato existente.

## Uso

Recargar la solicitud activa y pulsar **Confirmar venta en POS** (o su acción de preparar/abrir la venta). La cuenta vuelve al carrito para continuar el cobro habitual. No se ejecutan actualizaciones manuales ni masivas de la base operativa; recuperar no cobra ni modifica existencias.

## Verificación

Pruebas HTTP con SQLite en memoria reproducen el flujo real de revisión, preparación, adopción y cierre de cuenta. Comprueban recuperación desde otro identificador de dispositivo del mismo empleado, conservación exacta de partidas, reintentos sin duplicación, auditoría visible y posterior confirmación de una sola venta. También verifican bloqueo por solicitud cerrada, captura de pago existente y empleado no asignado.

Resultados: 101 pruebas y 1312 aserciones aprobadas entre `PublicCatalogRequestTest` y `PosAccountsTest`. Se excluyó `test_publication_is_required_and_regulated_products_are_information_only`, cuyo fallo previo de publicación ya se había identificado antes de este cambio. La regresión específica pasó también desde un dispositivo distinto: cuatro pruebas y 75 aserciones. Pint, sintaxis PHP y `git diff --check` sin errores. No se modificaron vistas ni JavaScript para esta recuperación.

Se aplican los estándares TejuinoLabs de corrección incremental, autorización por recurso, integridad financiera, transacciones, revisiones y pruebas aisladas. No requiere migraciones ni despliegues para validar el código local. La concurrencia se verifica mediante bloqueos y reintentos secuenciales en SQLite; la contención real en MySQL/MariaDB requiere un entorno de pruebas de ese motor.
