# Revisar el precio del carrito sin conservar una referencia obsoleta

## Defecto y corrección

El editor del precio tomaba la oferta almacenada en el carrito. Si la tarifa vigente del servidor era otra, podía conservar una referencia antigua al confirmar el ajuste temporal. Además, al reconstruir una partida existente, los datos anteriores podían volver a imponer sus `price_options`. El guardado enviaba el precio negociado con una referencia obsoleta y el cobro quedaba bloqueado con «Cambió el precio de referencia…».

Se reprodujo con una prueba JavaScript: oferta del carrito de 10.00, referencia vigente del servidor de 12.00 y precio temporal de 8.25. Antes de la corrección el editor seguía tomando 10.00. Ahora, al abrir la edición de precio:

1. Se guardan los cambios pendientes mediante el flujo existente del borrador/cuenta.
2. Se consulta el borrador autorizado y se busca exactamente la misma partida, producto, presentación y tarifa.
3. Se usa su oferta vigente para la revisión. Consultarla no sustituye el precio capturado del carrito.
4. Cuando el cajero confirma el ajuste, la partida conserva su UUID, cantidad y precio negociado, junto a la oferta revisada. El importe capturado y la referencia de validación permanecen separados.

Una respuesta tardía no abre la edición en otra cuenta, sucursal, tipo de cliente o partida retirada. Un fallo al consultar la referencia conserva el carrito y muestra el error; no confirma cobros. La consulta utiliza los permisos y aislamiento del endpoint de borradores existente.

No cambian los precios permanentes del catálogo, los permisos de ajuste ni las validaciones del servidor. Si la tarifa cambia después de revisarla, el cobro sigue bloqueándose hasta una nueva revisión explícita. El intento confirmado conserva su idempotencia.

Para una cuenta que ya estaba bloqueada, recargar el POS, volver al carrito, abrir el precio de la partida indicada y confirmar **Usar precio solo para esta venta** antes de cobrar otra vez. No es necesario quitar y volver a agregar productos.

También se corrige una expresión Alpine del mismo diálogo que contenía saltos de línea dentro de una cadena del texto de conteo físico, detectada por la prueba de navegador.

## Verificación y límites

- Regresión JavaScript que falla antes del arreglo con 10.00 frente a 12.00 y pasa con la referencia vigente. Incluye segunda edición, precio negociado, cantidad, catálogo intacto, respuesta tardía a otra cuenta y error de conexión.
- Regresión PHP: cambiar la tarifa después de capturar un precio temporal rechaza el cobro; revisar explícitamente la nueva referencia permite cobrar el precio negociado, con cambio correcto y un solo comprobante al reintentar.
- 82 pruebas JavaScript y 37 pruebas PHP de precios, borradores y acceso por sucursal; compilación Vite, Pint y diff sin errores de formato.
- Fixture `tests/Browser/pos-cart-price-review.html` con diálogos Blade reales y datos sintéticos: referencia vigente, precio temporal de 117.00 por siete unidades, total 819.00 y una sola confirmación; revisión en móvil y escritorio.
- La prueba existente `PosTypePricesTest::test_seller_can_capture_and_negotiate_but_cannot_update_catalog_or_existing_prices` falla al dar de alta un producto (espera 201, recibe 403). Se reprodujo también ejecutando la versión del test de HEAD sin esta regresión; quedó excluida de la ejecución dirigida que pasó. No se alteraron esos permisos.

Se aplicaron los estándares TejuinoLabs de corrección con reproducción, integridad monetaria, compatibilidad, concurrencia y regresiones, y la habilidad Laravel Expert. Sin dependencias, migraciones, modificación de cuentas reales ni despliegue. Las confirmaciones del navegador usan datos sintéticos; no se cobró la venta de la captura del usuario.
