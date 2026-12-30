# Peso total de la venta en el POS

La captura de cliente del carrito muestra un único campo opcional **Peso total de la venta (kg)**. Sustituye los campos por presentación. Acepta de cero a 99999.999 kg, con hasta tres decimales; en la interfaz pueden usarse punto o coma. Por ejemplo, `2.75` y `2,750` representan el mismo peso y se conservan como `2.750` kg. El peso no se multiplica por cantidad ni modifica importes o existencias.

El total se guarda y recupera con el borrador, permanece separado por cuenta y se incluye en la nota pendiente y en el comprobante definitivo, tanto en contado como en crédito/operaciones comerciales y pagos QR. Una cuenta lista para caja también puede completar este campo en la confirmación. El intento de cobro conserva el dato para los reintentos; no admite cambiarlo al recuperar un cobro ya confirmado. Las autorizaciones y pagos QR con peso registrado incluyen ese valor en su snapshot. Los snapshots anteriores sin peso mantienen su contenido.

La nota PDF nueva muestra el peso una sola vez, junto al total, y elimina las columnas de peso por producto. La nota pública, accesible desde WhatsApp o el seguimiento del pedido, también muestra el total. Una nota histórica sin el campo de total conserva su representación anterior y los pesos por partida que ya tuviera; no se reescriben recibos existentes.

Al dividir, mover o unir cuentas se limpia el peso manual de las cuentas resultantes y se solicita capturarlo de nuevo. No se estima cómo repartirlo por unidades de productos distintos. Los pesos de las cuentas originales fusionadas quedan en su historial.

## Persistencia y compatibilidad

La migración `2027_01_15_000001_add_total_weight_to_pos_drafts.php` añade `pos_drafts.total_weight_kg`, decimal nullable de precisión 8 y escala 3. No rellena ni elimina datos existentes. Debe aplicarse antes de usar los escritores nuevos. Los escritores anteriores pueden omitir el campo y el guardado conserva el total existente; enviarlo como `null` lo borra.

Los contratos de guardado y confirmación de borradores y alta de ventas admiten opcionalmente `total_weight_kg` como cadena decimal con punto o `null`. Los comprobantes almacenan el valor dentro de su JSON existente. Se mantiene el soporte del contrato anterior de pesos por partida para no romper consumidores previos.

## Verificación

- Pruebas PHP de guardado, recuperación, peso decimal independiente de cantidades, confirmación con reintento, captura en cuenta lista, valores inválidos y reorganización de cuentas.
- Verificación del contenido PDF y nota pública; regresiones de notas históricas, ventas a crédito, correcciones de ventas y pago QR conservando peso.
- JavaScript: normalización de coma, validación, recuperación y aislamiento entre cuentas. La fixture de cobro utiliza el diálogo Blade real y comprueba que existe una sola captura y ninguna por producto.
- Migración ensayada en un esquema temporal de MySQL 9.2 con valores existentes, precisión decimal y reversión, eliminado al terminar. Aplicada únicamente al MySQL local verificado; aunque APP_ENV está etiquetado como Production, la conexión usada es el contenedor MySQL accesible por loopback. No se operó infraestructura remota.

Aplicados los estándares TejuinoLabs de persistencia, integridad, compatibilidad de contratos, migraciones y pruebas Laravel. Sin nuevas dependencias ni modificación de precios, inventario o pagos.
