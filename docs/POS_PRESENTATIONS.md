# Presentaciones, precios y paquetes abiertos

El POS web y Flutter muestran tarjetas compactas: foto (o icono si falta), nombre y selector de presentación/precio. Pulsar la foto o el nombre agrega la presentación elegida. Los pendientes de configuración aparecen como aviso al intentar agregar; no ocupan cada tarjeta. En web, las tarjetas muestran la cantidad real de la presentación en el carrito, con botones − y + para cambiarla de uno en uno. La accesibilidad opcional conserva tamaños ampliados y semántica.

## Configuración del producto

Desde Configuración → Productos → Editar:

- **Precio Unidad:** usa el campo de precio existente (`sale_price`).
- **Precio Paquete, Paquete mayoreo y Distribuidor:** opcionales e independientes; las cuatro opciones aparecen en el selector. Si la elegida está sin precio o vale cero, se solicita el precio de esta venta al agregarla.
- **Unidades sueltas por paquete de inventario:** contenido de una unidad del inventario cerrado; inicialmente 1, para conservar el comportamiento actual.
- **Nombre de la unidad suelta:** por ejemplo, `bolcita de 100`.
- **Unidades sueltas por cada presentación:** opcionales. Unidad contiene una; las demás, si no se especifican, contienen un paquete de inventario. Se pueden configurar otras cantidades sin inferirlas del nombre.

Para Cometa, si el inventario cuenta millares con 10 bolsitas de 100, configura contenido **10** y unidad suelta **bolcita de 100**. Captura los precios reales de cada presentación; no se calculan automáticamente. Configurar un producto no abre mercancía ni modifica sus existencias.

Los productos existentes conservan su precio actual y contenido 1. No se agrupan ni se convierten automáticamente las referencias del CSV; los 21 campos del formato anterior se conservan y solo transportan el precio Unidad, no los tres precios adicionales ni el contenido de fraccionamiento.

## Apertura y venta

El inventario central representa paquetes cerrados. `pos_open_stock` mantiene los sueltos de paquetes ya abiertos, separados por producto y ubicación.

- Primera bolsita de Cometa: descuenta un millar cerrado y deja nueve bolsitas abiertas.
- Las siguientes nueve bolsitas consumen ese remanente sin descontar otro millar.
- La siguiente bolsita abre otro millar.
- Una presentación que contiene paquetes completos se entrega como cerrada. No usa sueltos como si fueran un paquete sellado.
- La misma referencia puede venderse con varias presentaciones en un comprobante; cada partida conserva precio y presentación. El servidor calcula precios y total; el cliente envía únicamente referencia, presentación y cantidad. Se rechazan presentaciones no configuradas, partidas duplicadas y cotizaciones desactualizadas.

Las cantidades para productos fraccionados son enteras. El producto debe controlar inventario para mantener saldos abiertos. Si no controla inventario, se conserva la venta sin movimientos ni remanentes.

La operación completa mantiene el bloqueo central de inventario, el UUID de confirmación y la transacción existentes. Se respetan reservas y protecciones. Si el stock cerrado aún no se ha actualizado, el paquete abierto que falta en el sistema queda pendiente de conciliación; las siguientes bolsitas utilizan el mismo remanente y no generan otra deuda por ese paquete.

El Kardex identifica la salida por apertura y la auditoría registra paquetes abiertos, unidades vendidas y saldo antes/después. Inventario muestra **Sueltos de paquetes abiertos**. El conteo web captura paquetes cerrados y permite registrar por separado los sueltos contados; no convierte sueltos en sellados ni vuelve a descontar ventas anteriores.

Al cancelar una venta suelta se devuelven sueltos al remanente, sin recrear paquetes cerrados que otras ventas ya utilizaron. Una apertura física no se deshace al cancelar un cobro: si tenía stock pendiente, se concilia mediante conteo. La cancelación de paquetes completos conserva la reversión de salidas y conciliaciones existente. El contenido y la unidad de fraccionamiento no se cambian después de que exista historial de paquetes abiertos; se crea otra referencia para otra presentación física.

## Instalación y validación

Migración: `2026_12_04_000004_add_product_presentations.php`. Añade precios y contenido a productos, instantáneas a partidas, una clave única por venta/producto/presentación y la tabla de saldos abiertos. Conserva filas, precios existentes y saldos. No tiene rollback automático para evitar eliminar historial. La base local fue identificada como entorno `local` en MySQL local; se revisaron las sentencias con `--pretend`.

**La aplicación al MySQL con datos reales fue rechazada por revisión automática y quedó pendiente de autorización explícita del usuario. No se ejecutó.** Hasta aplicarla, el POS mantiene el flujo anterior de un precio y ventas con inventario pendiente; la configuración de presentaciones informa que requiere migración.

Pruebas automatizadas en SQLite en memoria: cuatro tarifas en un comprobante, apertura única, remanentes, UUID repetido, cancelación tras otras ventas, stock sin registrar, conteo separado y compatibilidad previa a migración. Widgets verifican selección por presentación, carrito, semántica, texto aumentado y nuevas capturas. No se cargaron precios, contenido ni existencias de prueba en los productos del negocio.

Verificación final: Laravel 300 pruebas / 3172 aserciones; Flutter 188 pruebas; análisis de archivos modificados sin incidencias; navegador 51 aserciones por ejecución móvil/escritorio; compilación Vite y Blade; APK Android de depuración e iOS Simulator arm64 compilados. Se verificó en modo de solo lectura que el catálogo real conserva sus 323 productos y funciona con la migración pendiente.

## Captura de precio y cantidad desde la tarjeta

En web, la cantidad visible corresponde al carrito: empieza en 0, + suma una unidad y − resta una. Al restar la última unidad se elimina esa partida y − queda desactivado en cero. Foto y nombre también agregan solo una unidad. Escribir una cantidad establece el total de esa presentación, entre 0 y 999999; los cambios desde el borrador se reflejan en la tarjeta. Cambiar presentación muestra su propio total, y buscar o recargar el catálogo conserva las cantidades del carrito. Los controles se bloquean mientras hay una confirmación pendiente. Flutter conserva su captura de cantidad previa.

Si el precio es nulo o cero, aparece un modal con producto, presentación, cantidad y campo de precio unitario. Acepta importes mayores a cero, hasta dos decimales y nueve dígitos enteros. Cancelar no agrega el artículo. También se puede agregar con precio pendiente, sin tratarlo como cero. La resolución agrega o reemplaza la partida completa al precio capturado; las siguientes unidades de esa partida reutilizan ese importe. Este precio **no modifica el catálogo**. El servidor permite `entered_price` para precios faltantes. Cambiar temporalmente uno configurado requiere permiso de administración de productos, `price_override` explícito y comparación con el precio esperado. El guardado en catálogo tiene un endpoint separado e idempotente. Los precios pendientes se resuelven antes de confirmar; ver `POS_RESOLUTION.md`. La auditoría conserva actor, referencia, presentación, precio y cantidad; el UUID evita duplicados y la recuperación móvil conserva el precio en la solicitud original.

Estos controles no necesitan otra migración ni cambian precios o existencias. Las migraciones de presentaciones ya estaban aplicadas en la base local al consolidar el catálogo con autorización; ver `product-catalog/REPAIR.md`.

Validación de cantidad y captura de precio: 302 pruebas Laravel / 3192 aserciones, 190 pruebas Flutter y 58 aserciones de navegador en móvil/escritorio. Incluye precio cero, tarifa nula, importe inválido, precio configurado protegido, cantidad del modal, cancelación sin modificar el borrador, reintento y catálogo sin cambios. Análisis Flutter sin incidencias; recursos web y Blade compilados.

Validación adicional del contador web: 78 aserciones de navegador móvil, con sincronización del carrito, cantidades independientes por presentación, incremento unitario, decremento hasta cero, precio manual y reintento bloqueado. Vite y JavaScript verificados.

## Presentación real, tarifa y revisión

El selector de presentación del POS enumera una sola vez cada presentación real (por ejemplo, Abejita c/25 y c/u). El selector desplegable de tarifa conserva Precio base, Paquete, Paquete mayoreo y Distribuidor para la presentación elegida, incluidos precios sin configurar que se resuelven mediante el modal existente. Cambiar de presentación selecciona su precio base; no cambia inventarios, equivalencias ni precios hermanos. Las etiquetas evitan repetir c/25 dentro del mismo nombre.

Crear una presentación activa con permisos de catálogo basta para que esté disponible en el POS. No existe un paso de revisión documental manual para vender, guardar su precio o confirmar la venta. Esta regla también aplica a las presentaciones ya existentes e importadas. La interfaz de presentaciones muestra REF, precio base y estado activo, sin casillas, columnas o acciones de revisión. Se conservan las restricciones de artículos inactivos/no vendibles y activos individuales, así como los permisos, ubicaciones, precios pendientes y conciliación de inventario.

La marca histórica `requires_document_review` permanece sin cambios para los controles de operaciones especiales que ya la utilizan; no se falsean revisiones ni se actualizan masivamente productos. El POS no la interpreta como un bloqueo. La API de caja publica disponibilidad y comprueba las mismas reglas al confirmar, también para clientes móviles. No requiere migración ni una reparación de datos en producción.

El enlace del POS a la configuración abre otra pestaña y conserva el carrito. Al volver al POS o restaurar la página desde la caché de navegación, se vuelve a consultar el catálogo; se omite la recarga si hay una operación pendiente, un modal o una operación en curso. Así se recuperan precios, estados y presentaciones vigentes sin descartar el carrito. La API sigue comprobando el estado vigente al cobrar.

## Compatibilidad de tarifas del carrito (2026-12-22)

`price_tier` conserva únicamente `unit`, `package`, `wholesale_package` o
`distributor`. La clave visual `presentation:{id}:{tarifa}` identifica una opción
del selector y no sustituye a la tarifa. Todas las ofertas publican ambos datos
por separado. Agregar, editar el precio para esta venta y recuperar un carrito
conserva su presentación, UUID, cantidad, precio capturado y precio de referencia.

Para recuperar solicitudes de clientes anteriores, guardar el borrador, cobrar y
guardar un precio de catálogo reconocen esa clave compuesta cuando su ID coincide
con `presentation_id` y su tarifa es conocida. No se inventan tarifas, no se
reemplaza el precio temporal por el del catálogo y se mantienen los permisos y
validaciones del producto y la presentación. No requiere migración. La regresión
cubre alta de presentación, precio temporal, recuperación, cierre con nota y
reintento idempotente en una base de pruebas aislada.

## Recursos de producción

Los cambios de Blade y JavaScript se despliegan juntos. Una vista nueva con un `public/build` anterior puede dejar vacíos los selectores y sus etiquetas, aunque los datos existan: faltan las funciones de presentación/tarifa en el JavaScript servido. La prueba del POS utiliza ahora el Livewire/Alpine instalado en el panel, no una instancia diferente de Alpine.

Después de desplegar el código, ejecutar `npm ci --include=dev`, `npm run build` y `php artisan view:clear`. Si se compila fuera del servidor, subir juntos `public/build/manifest.json` y todos los archivos de `public/build/assets`, respetando sus rutas, y luego renovar la página. El manifiesto debe apuntar al archivo nuevo; subir solo PHP/Blade no actualiza los recursos compilados. No requiere cambios en productos ni en existencias.
