# Cantidades y guardado automático del catálogo público

La tarjeta muestra **− cantidad +** para la presentación seleccionada cuando tiene unidades en el carrito. Bajar de una a cero retira esa presentación y recupera el botón Agregar. Cambiar de presentación muestra su propia cantidad, y los controles se actualizan al buscar, filtrar, paginar o editar el carrito. Se mantienen los precios pendientes y el diseño existente.

El guardado deja de ser una opción exclusiva de administradores:

- Visitantes: productos y cantidades se guardan automáticamente en este navegador y se recuperan al volver. No se almacenan datos de contacto ni direcciones.
- Usuarios con sesión: un carrito privado por cuenta se guarda en servidor. Se recupera al abrir el catálogo en otro dispositivo; una página abierta consulta actualizaciones cada diez segundos, al volver al foco o recuperar conexión.
- Al iniciar sesión en el mismo navegador se integra la selección del visitante una sola vez. También se recuperan carritos antiguos guardados por administradores.
- Si falla la conexión, las operaciones pendientes permanecen en almacenamiento local y se reintentan con la misma UUID. No se duplican unidades si la respuesta se perdió después del guardado. Si el navegador bloquea su almacenamiento, se informa y se debe mantener la página abierta.
- Los incrementos se aplican de forma atómica por cuenta. Un cambio a cantidad absoluta o quitar una línea incluye la cantidad esperada; si otro dispositivo la modificó, se muestra el carrito vigente con una explicación. No se sobrescribe silenciosamente la selección completa.
- Al enviar una solicitud se descuentan del carrito únicamente las unidades enviadas; las unidades agregadas desde otro dispositivo se conservan. Guardar el carrito no crea solicitudes, ventas, borradores POS ni movimientos.

## Implementación

`PublicCartService` guarda únicamente identificadores de presentación/cantidades y vuelve a resolver publicación, elegibilidad y precios públicos mediante el servicio existente. No acepta precios del navegador. No usa carritos de POS, ventas suspendidas ni borradores colaborativos.

`GET/POST /catalogo/carrito` requiere sesión web activa, CSRF en POST y cabecera `X-Public-Cart-Owner` coincidente con el usuario autenticado. El propietario siempre se obtiene de la sesión; no puede elegirse desde el cuerpo. La cabecera impide que una página vieja de otra cuenta sincronice después de cambiar de sesión. Las respuestas son privadas y no almacenables en caché. No requiere permisos administrativos.

POST admite `adjust`, `set`, `merge` y `consume`, con UUID de operación persistente. Se serializa creación/actualización mediante bloqueo de la fila del usuario y una clave única por carrito/operación. Repetir la misma operación es idempotente; reutilizar su UUID con otro contenido se rechaza. Límites: 50 presentaciones y 999999 unidades por presentación, iguales a la solicitud existente.

Migración aditiva: `2027_01_03_000001_create_public_catalog_carts.php`, tablas `public_catalog_carts` y `public_catalog_cart_operations`. No modifica datos de productos, inventario, ventas o POS. Aplicada únicamente en local. Para producción ejecutar esa migración y publicar `npm run build`; no requiere cola ni scheduler para el guardado. La reversión rechaza eliminar carritos existentes. Las operaciones se conservan para reconocer reintentos antiguos.

Frontend: `public-cart-store.js` concentra persistencia y reconciliación; `public-catalog.js` conecta el estado a las tarjetas y al carrito. Cada cuenta usa su propia clave de almacenamiento; la selección de visitante tiene otra clave. La información personal del formulario sigue fuera del almacenamiento persistente.

## Verificación

- `php85 -d memory_limit=512M vendor/bin/phpunit --filter=PublicCatalogRequestTest`: **32 pruebas / 385 aserciones**. Incluye usuario sin permisos administrativos, aislamiento, precios del servidor, límites, publicación retirada, UUID repetida, incremento de dos dispositivos, cambio absoluto obsoleto, consumo parcial y regresiones del catálogo/solicitudes.
- `node --test tests/Browser/public-cart-store.test.mjs`: **10 pruebas**. Recarga de visitante, dos dispositivos, respuesta perdida, captura sin conexión, importación al iniciar sesión, migración de guardado anterior, conflicto, consumo parcial sesión vencida y almacenamiento bloqueado.
- `node tests/Browser/public-cart-e2e.mjs`: Chrome con dos contextos aislados, Laravel/CSRF reales y SQLite nueva sintética. Verifica botones/cero, recarga, transferencia al iniciar sesión, otra cuenta vacía, recuperación en otro dispositivo, reintento sin conexión y ausencia de efectos en ventas/inventario. Escritorio, iPad y móvil sin desbordamiento horizontal; [capturas y resultados](carrito-evidencia/).
- Regresión existente `public-catalog-shop.test.mjs`: cuatro tamaños de pantalla, tres etapas y envío real de solicitud tras un fallo de red; pasó sin crear ventas ni movimientos. Resultados en `carrito-evidencia/checkout-resultados.json`.
- Vite y compilación Blade correctos; permanece la advertencia previa de chunk grande.

Las pruebas de concurrencia son lógicas y SQLite; no acreditan contención MySQL en producción. Falta la comprobación física en Safari/iPad. Un visitante sin sesión conserva su carrito solo en ese navegador; para recuperarlo en otro dispositivo debe iniciar sesión con la misma cuenta. Borrar el almacenamiento del navegador elimina una selección de visitante y los cambios que todavía no llegaron al servidor.

## Guardar el enlace después del envío

La confirmación indica que es importante conservar el enlace para dar seguimiento o actualizar el pedido, y recuerda que es privado. «Copiar enlace de seguimiento» copia la URL exacta devuelta por el servidor; «Dar seguimiento a mi pedido» permite abrirla directamente. El aviso y el botón tienen prioridad visual y quedan visibles al confirmar en móvil.

Si el portapapeles está bloqueado o no está disponible, se muestra el enlace seleccionado en un campo de solo lectura para copiarlo manualmente, dejando claro que la solicitud ya se envió. Un fallo al copiar no reenvía ni duplica la solicitud.

Se ejecutó `public-catalog-shop.test.mjs`: cuatro tamaños, tres etapas, 22 capturas, URL copiada correcta, alternativa manual y ausencia de desbordamiento. La prueba simula aceptación/rechazo del portapapeles y no modifica el portapapeles real del equipo. Vite/Blade compilan y `git diff --check` pasa. Sin migraciones ni cambios de backend. [Confirmación móvil](carrito-evidencia/confirmacion-enlace.png) y [resultados](carrito-evidencia/confirmacion-enlace-resultados.json).
