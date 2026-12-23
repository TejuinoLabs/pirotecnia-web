# Catálogo público con precios por tipo de cliente

El administrador puede registrar o editar clientes desde **Comercial → Clientes y mayoreo** (`/panel/clientes`). La gestión exige `customers.manage` y `settings.manage`.

1. Buscar primero por nombre, teléfono o correo para evitar duplicados. También se pueden editar los clientes registrados desde el POS o durante el registro web.
2. Seleccionar el tipo de cliente existente, por ejemplo **Mayoreo**, y verificar que tenga precios configurados por presentación en la matriz de precios.
3. Capturar el correo que usará el cliente para su cuenta y marcar **Habilitar su tarifa en el catálogo público**.
4. El cliente se registra o inicia sesión con ese mismo correo y lo verifica mediante el flujo existente del sitio. El alta administrativa no crea contraseñas ni envía invitaciones.

Los visitantes, las cuentas sin verificar y los clientes sin habilitación conservan la tarifa pública. La habilitación no publica productos ocultos ni concede permisos administrativos, estados de cuenta o acceso al historial financiero. Los accesos por familias siguen requiriendo su autorización independiente.

La tarifa autorizada se calcula en el servidor para tarjetas, filtros de precio, carrito, estimaciones de promociones y envío del pedido. Nunca se acepta un tipo de cliente o precio enviado por el navegador. Si falta el precio de una presentación en ese tipo, permanece pendiente de confirmar; no se sustituye por otra tarifa.

## Cambios y revocación

Desmarcar la habilitación retira el acceso. Desactivar al cliente o cambiar su correo o tipo fuera de esta pantalla invalida la habilitación hasta que un administrador vuelva a guardarla. El carrito guardado se cotiza otra vez con la tarifa disponible para la cuenta; el navegador puede necesitar actualizarse para mostrar cambios administrativos recientes.

Los pedidos ya recibidos guardan el cliente, tipo y precios cotizados. El personal conserva ese tipo al añadir productos y al preparar el borrador de venta en caja. Si el cliente cambió de tipo o fue desactivado después del pedido, el POS aplica sus validaciones existentes: se requiere revisión administrativa antes de prepararlo. No se sustituyen silenciosamente los precios acordados.

Para editar desde el catálogo un pedido de mayoreo se exige la sesión verificada de la cuenta habilitada para ese cliente y tipo. Los enlaces de seguimiento conservan su contrato existente de consulta de la solicitud; no habilitan la consulta general de tarifas de mayoreo.

## Persistencia y despliegue

Aplicar `2027_01_07_000001_create_customer_catalog_access.php` mediante el proceso habitual de migraciones. Agrega `public_customer_catalog_access` y dos referencias opcionales en `public_catalog_requests`; los pedidos anteriores conservan el comportamiento público. El código mantiene la tarifa pública mientras la nueva tabla no existe y la pantalla administrativa informa que falta la migración.

Las habilitaciones guardan una huella HMAC del correo normalizado, el cliente y el tipo aprobado, junto con el administrador responsable. Dependen de `APP_KEY`; una rotación requiere renovar las habilitaciones. Los guardados administrativos tienen idempotencia y detección de edición concurrente. La migración impide retroceder si existen habilitaciones o pedidos personalizados, para proteger su trazabilidad.

## Verificación

`tests/Feature/CustomerCatalogAccessTest.php` cubre alta, edición, revocación, permisos, identidad verificada, aislamiento de tarifas, filtros, precios pendientes, carrito, reintentos, preparación en POS y conflictos de edición. Ejecutar también las regresiones de `RequestCatalogAccessTest`, `CustomerRequestDraftTest`, `PublicCatalogRequestTest` y `WebsiteCustomerPlatformTest`.
