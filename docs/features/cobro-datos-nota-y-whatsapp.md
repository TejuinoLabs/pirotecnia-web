# Cobro, datos del cliente y entrega de la nota

## Flujo del POS

1. **Cobrar** abre Datos de venta y del cliente, reutilizando el formulario existente. Permite revisar nombre, teléfono, dirección, correo y permiso. Los datos siguen siendo opcionales en ventas al público y se conserva la identificación obligatoria en crédito/consignación.
2. **Continuar al cobro** abre el cobro existente y conserva las validaciones de importe, crédito, envío, inventario, permisos y pagos pendientes. El cambio se muestra antes de confirmar y en el comprobante definitivo.
3. **Confirmar cobro** reserva una ventana de impresión durante el gesto del cajero y solicita la nota PDF definitiva solamente después de confirmar la operación en el servidor. El navegador muestra su diálogo de impresión. El crédito usa la nota del checkout comercial.
4. Puede desmarcarse **Imprimir nota al confirmar** para entregar la nota digital. El comprobante ofrece Imprimir nota, Descargar nota PDF y Enviar nota por WhatsApp.

Una impresión fallida o bloqueada conserva la venta confirmada y ofrece reimprimir; nunca vuelve a cobrar para imprimir. Un resultado incierto cierra la ventana reservada y conserva el mismo intento de cobro. El cambio de cuenta durante una confirmación no imprime el comprobante de otra cuenta. Los pagos QR/Point conservan su flujo específico de verificación y su acceso al comprobante.

En cuentas listas para caja, los productos, precios, tarifa y cliente registrado permanecen congelados. Se pueden completar datos libres de contacto al confirmar: el contrato existente `POST /api/cashier/drafts/{uuid}/confirm` acepta opcionalmente `customer_details` con `name`, `phone`, `address`, `email`, `permit`, exclusivamente para cuentas listas sin cliente registrado. Se validan y guardan con el bloqueo y la revisión de la confirmación; quedan incluidos en la petición cifrada para recuperar exactamente el mismo cobro. Una clave repetida con otro contenido produce conflicto. No permite cambiar el cliente registrado ni su tarifa. Los carritos abiertos continúan guardando los datos con su autosalvado existente.

## WhatsApp

El diálogo de compartir toma el teléfono de la nota confirmada, no del carrito que pudiera estar activo después. Permite corregir el destinatario exclusivamente para ese envío. Los teléfonos mexicanos de diez dígitos reciben el prefijo 52; se admiten códigos internacionales y formato con espacios, paréntesis y guiones. Un valor no válido bloquea el enlace; vacío permite elegir contacto en WhatsApp.

Se abre `wa.me` con destinatario y mensaje que contiene el enlace firmado existente de la nota (vigencia de 30 días). El cajero confirma el envío en WhatsApp. No se envían mensajes automáticamente ni se adjunta el PDF mediante una integración externa. En local, el destinatario necesita poder acceder a la dirección del enlace; localhost sólo es accesible en el dispositivo que sirve la aplicación.

## Seguimiento del cliente

El seguimiento `/pedido/{token}` muestra **Ver nota de venta** cuando existe una operación finalizada con nota. `/pedido/{token}/nota` resuelve exclusivamente el borrador ligado a ese pedido, validando el token existente. Antes de finalizar devuelve 404. Las notas canceladas siguen marcadas como canceladas.

Los pedidos con precios personalizados requieren además la misma cuenta de cliente y acceso activo a su tarifa, tanto para mostrar el enlace como para abrir la nota directamente. El documento usa la proyección pública existente, con importes y nombres históricos; no expone teléfonos, domicilios, identificadores internos, costos ni notas privadas. Incluye Imprimir / Guardar PDF y cabeceras privadas sin caché ni indexación.

## Verificación

- Regresiones PHP: confirmación de datos en caja, reintento idempotente, bloqueo de campos ajenos y cliente registrado; seguimiento antes/después de confirmar, snapshot, token inválido, cancelación y acceso personalizado.
- Pruebas JavaScript del flujo, cálculo del cambio, reintento, doble clic, impresión, cambio de cuenta, alternativa digital y destinatario de WhatsApp.
- Fixture `tests/Browser/pos-checkout-flow.html` usa los diálogos Blade reales con datos sintéticos; revisada en Chrome a 320, 390 y 1366 píxeles. Fixture de crédito conserva su regresión de cobro sin efectivo.
- El test `PublicCatalogRequestTest::test_publication_is_required_and_regulated_products_are_information_only` falla también cargando `PublicCatalogService` de HEAD anterior: `can_request` resulta true cuando espera false. Es un fallo previo de publicación, fuera de este cambio.

Aplicados los estándares TejuinoLabs de integridad, autorización, privacidad, concurrencia, pruebas y UI de Laravel. Sin dependencias, migraciones ni despliegue. Las pruebas de impresión comprueban la preparación y llamada al navegador; no se probó una impresora física ni se envió un mensaje real.
