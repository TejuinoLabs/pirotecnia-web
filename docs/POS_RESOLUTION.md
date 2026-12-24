# Venta con precio o inventario pendientes

## Hotfix de venta rápida — 2026-12-23

Con precio registrado o capturado para esta venta, agregar y aumentar cantidades
en web y Flutter no abre el modal por disponibilidad, falta de registro o saldo
insuficiente. La captura de precio sigue disponible cuando falta el importe o el
usuario solicita editarlo. Las observaciones de inventario permanecen informativas.

El cobro POS no exige verificación física ni una autorización de excepción de stock.
Esto aplica al contado y a la entrega comercial originada por un checkout POS;
crédito, consignación, descuentos y precios conservan sus controles financieros.
Se descuentan únicamente existencias disponibles y se registra el faltante para
conciliación, sin saldos negativos, entradas ficticias ni confirmaciones físicas
inventadas. Los clientes anteriores pueden seguir enviando la bandera de confirmación;
si falta, se interpreta como falsa. Las entregas comerciales ajenas al POS conservan
su validación de disponibilidad.

Publicar juntos el backend Laravel y los assets web compilados. Flutter requiere
una nueva distribución de la aplicación para incorporar el cambio de interfaz.

Verificación dirigida: 147 pruebas PHP / 1,628 aserciones; 106 pruebas del POS
Flutter; 56 pruebas Node; 10 aserciones de navegador en escritorio y otras 10 en
móvil con `cashier-accessibility.html?stockhotfix=1`. Pasan Vite, análisis Flutter
de los archivos cambiados, formato Dart y `git diff --check`. Pint mantiene
incidencias previas, reproducidas también sobre las versiones HEAD de los dos
archivos señalados. La fixture general heredada tiene aserciones de fotografías
desactualizadas; la comprobación de este hotfix usa su modo específico.

## Diagnóstico y resultado

Antes de este cambio, la captura de precio aparecía solo cuando el precio era nulo/cero. Se podía vender con existencias por conciliar, pero no se informaba la diferencia al agregar. Flutter conservaba además un bloqueo de cantidad cuando no recibía la bandera de venta sin stock. No había estado de precio pendiente ni guardado de precios desde el POS. Las presentaciones importadas ocultaban tarifas adicionales sin precio.

Web y Flutter ahora permiten preparar todas las presentaciones activas autorizadas, sin filtrar por precio o existencias. La ausencia de precio se representa mediante `price_pending=true` y precio nulo; no se interpreta como una venta gratuita. Si la presentación ya está en el carrito, el modal muestra su nueva cantidad total y reemplaza esa partida al resolverla, sin volver a sumar la cantidad anterior. El modal admite precio temporal, guardado autorizado en catálogo, precio pendiente o cancelación. El carrito permite resolver/revisar precios, cambiar cantidades y eliminar partidas; el subtotal conocido excluye los precios pendientes y la confirmación queda bloqueada hasta resolverlos.

## Matriz del modal

| Precio | Existencias | Resultado |
|---|---|---|
| Configurado | Suficientes | Agrega directamente |
| Ausente o cero | Cualquier saldo | Abre el modal para capturar o dejar pendiente |
| Configurado | Cero, insuficientes o sin verificar | Agrega directamente; el faltante se concilia en segundo plano |
| Cualquiera | Sin registro de inventario | Muestra que falta registro y permite continuar |
| Configurado | Control de stock desactivado | Agrega directamente sin modal; no verifica existencias |

El modal muestra foto o alternativa, nombre, REF/código, presentación, cantidad, ubicación, disponibilidad y faltante cuando son conocidos, precio actual y subtotal. No se inventa un saldo de cero para un producto cuyo control de inventario está desactivado. El dato omitido permanece desconocido. Desactivar el control de stock no representa un faltante ni abre el modal cuando hay precio. La configuración de la presentación seleccionada prevalece sobre la del principal; sin precio, se conserva la captura por modal.

## Precios y permisos

Se reutilizan los permisos existentes, sin otorgar facultades automáticamente ni añadir roles:

| Acción | Permiso y controles |
|---|---|
| Preparar el carrito y confirmar | `sales.record_own`, `prices.view`, ubicación de venta autorizada |
| Capturar precio temporal cuando falta | Facultad de registrar la propia venta; importe positivo validado en servidor |
| Cambiar temporalmente un precio ya configurado | `products.manage`, además de registrar la venta; comparación con el precio esperado |
| Guardar precio en catálogo | `products.manage`, ubicación autorizada y comparación con el precio anterior |
| Solicitar regularización | `inventory.adjustments.request`; no cambia saldos |
| Aprobar la regularización | `inventory.adjustments.approve` y revisión independiente, por el flujo existente |
| Ajustes directos | Mecanismos existentes y sus permisos de inventario; no se ejecutan automáticamente desde la venta |

Un cajero sin administración de productos puede asignar un precio faltante para su venta, pero no cambiar un precio configurado ni guardarlo en el catálogo. El modal precarga ese precio como solo lectura. Esto mantiene las restricciones financieras existentes.

`POST /api/cashier/prices` y su equivalente de sesión web reciben UUID, ubicación, identidad física, presentación, tarifa, precio esperado y nuevo precio. La operación es idempotente, transaccional y usa el servicio de catálogo existente. Solo actualiza esa presentación/tarifa. Un cambio concurrente invalida el precio esperado. Un fallo de transporte conserva el mismo UUID/cuerpo para recuperar el resultado sin duplicar la modificación.

Los precios temporales configurados requieren `price_override=true` y `expected_unit_price`; el servidor comprueba el permiso y el valor vigente. No basta con enviar un precio desde el cliente. Los precios sin resolver y las capturas cero se rechazan antes de crear la venta. Actualmente no existe una política de venta gratuita: el cero del catálogo conserva su significado de precio no configurado.

La auditoría registra actor y fecha, producto/presentación/tarifa, precio anterior y asignado, tipo (`sale_only` o `catalog`), ubicación y UUID. El precio temporal confirmado incluye el ID de venta. No se modifica el catálogo por capturar un precio temporal.

## Inventario y consignación

La disponibilidad se calcula con el motor existente y el almacén elegido. Se conserva la separación entre mercancía propia, custodia/consignación y reservas. Los saldos de otra ubicación o cuenta comercial no se ofrecen como stock del punto de venta.

Para advertencias se publican `tracks_inventory`, `inventory_registered`, `inventory_unit`, `inventory_pack_size`, `available_units` y `physical_stock`. Las unidades disponibles combinan paquetes libres y el saldo registrado de unidades sueltas. El cliente suma lo solicitado en el carrito por identidad física y factores autorizados de cada presentación; no deduce equivalencias de c/25, millares, cajas ni bolsas.

La confirmación conserva la política de venta sin stock ya existente: descuenta solo el inventario libre real y registra el resto en `sale_stock_reconciliations`. No crea entradas ficticias, no toma mercancía consignada ni genera saldos físicos negativos. El conteo posterior concilia las partidas pendientes por el mecanismo existente.

El modal permite solicitar un conteo físico real y su motivo sin cerrar el POS. `POST /api/cashier/stock-requests` delega en `AdjustmentRequestService`, comprueba permisos y ubicación y conserva la revisión independiente y el control de saldo esperado. Solicitar el ajuste no cambia existencias. Productos sin control de stock ofrecen acceso a su configuración al administrador; los ajustes directos siguen usando la interfaz existente.

Las restricciones de producto inactivo/no vendible, presentación desactivada, activos identificados, sesión y autorización de ubicación siguen vigentes. El POS permite vender presentaciones activas sin revisión documental manual, incluidas las existentes. La marca histórica del catálogo conserva su uso en operaciones especiales y no se cambia automáticamente.

## Búsqueda y lectores

El POS y `/settings/products` actualizan los resultados al escribir, con una espera de 250 ms para agrupar pulsaciones. Borrar la búsqueda restaura el catálogo y reinicia la página. Los resultados y errores anteriores se descartan incluso durante la espera; la paginación conserva el filtro. La búsqueda del POS conserva el carrito y Enter ejecuta inmediatamente la lectura de códigos sin repetir la solicitud pendiente. En Productos se busca por nombre, SKU/REF y código de barras, incluyendo las presentaciones agrupadas y mostrando su principal una sola vez. Se mantienen permisos y controles del catálogo.

Se admite búsqueda por nombre, REF/SKU y código de barras. Los lectores que escriben un código de barras o QR como texto y terminan con Enter seleccionan la coincidencia exacta y abren el mismo flujo de resolución. El QR debe contener la referencia o código del catálogo. Las coincidencias ambiguas se dejan para selección del vendedor. No se interpreta una URL/orden arbitraria como una instrucción de venta.

## Archivos principales

Laravel: `CashierService`, `ProductPresentationCatalog`, `CashierController`, `routes/cashier.php`, `cashier-pos.js`, vista y CSS del POS. Pruebas: `CashierResolutionTest`, adaptación de la prueba de catálogo y fixture real de Blade/Alpine en navegador.

Flutter: `pos_model.dart`, `pos_screen.dart`, nuevas pruebas `pos_resolution_test.dart`, pruebas POS/inventario adaptadas y referencia visual del iPad actualizada por el nuevo acceso a revisar precios.

## Despliegue y comprobaciones

No se añadieron migraciones ni dependencias y no se modificaron datos de la base real. Se requiere el esquema operativo y de presentaciones ya existente. Desplegar backend y recursos compilados con `npm run build`, y distribuir la aplicación Flutter actualizada. Las nuevas capacidades provienen del contexto del servidor; la API vuelve a validarlas en cada operación. No se deben ampliar permisos de cajeros para habilitar edición de catálogo.

Se verificaron escenarios de precio/stock, pendientes y resolución, reintento de guardado, tarifas hermanas intactas, conversiones, permisos, ausencia de entradas ficticias, consignación y lectura de códigos. Validación final: Laravel, 348 pruebas y 3,515 aserciones; Flutter, 205 pruebas y análisis del módulo POS sin incidencias; navegador, 103 aserciones en móvil y otras 103 en escritorio. También pasaron la compilación Vite, la compilación de vistas Blade, el APK Android de depuración y la compilación iOS para simulador arm64. No se validó una distribución firmada para dispositivos físicos. Las capturas muestran el modal en móvil/escritorio; las pruebas Flutter incluyen móviles e iPad con texto máximo.
