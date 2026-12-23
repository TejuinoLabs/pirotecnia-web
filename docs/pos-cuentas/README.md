# Cuentas abiertas del POS

Implementación local del requerimiento [completo](REQUERIMIENTOS.md), sobre Laravel 12, Alpine del POS y el esquema de borradores existente. La aplicación Flutter conserva sus endpoints y el comportamiento de borradores anterior. No requiere paquetes nuevos de ejecución, WebSockets ni servicios externos.

## Uso

`Nueva cuenta` abre un carrito vacío; la barra permite alternar y el selector móvil busca por cuenta, alias o cliente. El alias no crea clientes. La sucursal queda fija al asignarla; la numeración es consecutiva por sucursal, no se recicla al cerrar cuentas. Los colores se acompañan de texto y selección visible. Al asignar un cliente, su nombre sustituye «Cuenta N» en pestañas, encabezado, selector, opciones de movimiento y cobro QR; sin cliente se conserva «Cuenta N» y el alias existente. «Venta al público» y «Público general» siguen siendo etiquetas genéricas. El nombre se actualiza desde la captura activa; el número, orden, atajos, folios e historial permanecen sin cambios.

Las opciones de cuenta permiten marcarla lista para caja, volver a selección, transferir vendedor, cancelar con motivo, consultar compromisos y mover/dividir/unir productos. La cola muestra las listas para cobrar más antiguas primero. Las acciones se autorizan en el servidor por usuario, rol, sucursal y cuenta. La selección activa pertenece a la pestaña; otra terminal no cambia esa selección al consultar la cola.

Atajos habilitables en opciones de cuenta y persistidos por usuario:

| Atajo | Acción |
| --- | --- |
| Alt/Option + N | Nueva cuenta |
| Alt/Option + 1…9 | Seleccionar las primeras nueve cuentas visibles |
| Alt/Option + ← / → | Anterior / siguiente; respeta movimiento de cursor dentro de campos |
| Alt/Option + B | Buscar productos |
| Alt/Option + C | Abrir el diálogo de cobro |
| Alt/Option + L | Abrir cuentas |
| Alt/Option + M | Mover, dividir o unir |
| Escape | Cerrar el diálogo actual según sus controles existentes |

Los atajos no confirman pagos, no actúan durante otros diálogos y admiten las teclas físicas de Option en Mac aunque produzcan símbolos. La repetición mantenida no abre cuentas repetidas.

La nota de venta incorpora **Enviar nota al cliente**: generar enlace, copiarlo, abrir WhatsApp o consultar la nota pública. Generar el enlace no envía mensajes automáticamente. El enlace público firmado vence en 30 días, muestra productos e importes registrados, cliente por nombre, emisor/RFC y aviso, y permite imprimir/guardar PDF. No requiere sesión. No expone costos, historial financiero, permisos, conciliaciones, teléfono o domicilio del cliente. Se refleja una cancelación posterior. No es una ruta de modificación ni permite obtener otras ventas cambiando un identificador. No se creó revocación individual de enlaces antes de su vencimiento.

## Instalación y activación gradual

Antes de activar, ejecutar las migraciones aditivas con respaldo y procedimiento habitual en el entorno autorizado. La migración nueva es `2026_12_31_000001_extend_pos_drafts_for_open_accounts`. En esta implementación se probó exclusivamente en bases desechables; **no se migró ni sembró la base habitual, ni se alteró `.env` o producción**.

1. Migrar en el entorno local autorizado: `php artisan migrate`.
2. Revisar permisos. `php artisan db:seed --class=RolePermissionsSeeder` es una actualización explícita de plantillas previas reconocidas; preserva personalizaciones, denegaciones y ámbitos. Revisar las plantillas personalizadas que reporte; no concede ámbitos nuevos ni cambia usuarios.
3. Activar `POS_MULTI_ACCOUNTS_ENABLED=true` y compilar con el procedimiento existente. La bandera está desactivada por defecto.
4. Opcionalmente activar `POS_ACCOUNT_TOKENS_ENABLED=true`. En opciones se administran rangos y PDF; las fichas pueden estar disponibles, asignadas o deshabilitadas.
5. Comprobar con los roles y sucursales reales autorizados antes de extender la activación.

Cajero: crear/ver/editar propias, cobrar y consultar cola autorizada, mover/dividir/unir propias y cancelar. Encargado: además consultar/editar otras de su sucursal, transferir vendedor, auditar y administrar fichas. Administradores mantienen su resolución actual. Las aprobaciones excepcionales siguen siendo por persona solicitante y huella del carrito; un cambio de vendedor no presta las aprobaciones del anterior.

Para rollback, desactivar nuevas aperturas con `POS_MULTI_ACCOUNTS_ENABLED=false` y las fichas con su bandera. Las cuentas existentes permanecen recuperables por sus usuarios. Mantener el código compatible con su lectura hasta cerrarlas. **No ejecutar rollback destructivo ni borrar tablas**: la migración rechaza `down` para preservar historial. Un carrito exclusivamente local cuya creación no llegó al servidor necesita reactivar aperturas para enviarse.

Decisión registrada: [cuentas sobre borradores existentes](../adr/0007-cuentas-pos-sobre-borradores.md).

## Arquitectura y límites transaccionales

```mermaid
flowchart LR
    UI[POS Alpine: cuenta activa por pestaña] --> Frames[Carritos independientes por UUID]
    Frames --> Vault[IndexedDB cifrado por usuario y dispositivo]
    Frames --> Accounts[PosAccountService y PosAccountAccess]
    Accounts --> Drafts[pos_drafts y pos_draft_items]
    Drafts --> Existing[Precios, promociones, descuentos y confirmación existentes]
    Existing --> Sale[Venta, caja e inventario existentes]
    Transfer[Vista previa y operación entre cuentas] --> Existing
    Tokens[Fichas y asignaciones históricas] --> Accounts
```

No existe otro modelo de venta ni otro saldo de inventario. `PosAccountState` proyecta OPEN, READY_FOR_CHECKOUT, CHECKOUT_IN_PROGRESS, COMPLETED, CANCELLED y MERGED desde estados existentes, `ready_at` y metadatos. Una entrega híbrida `consigned` se presenta como COMPLETED sin crear una venta ordinaria. `account_created_by` conserva el creador y `owner_id` al vendedor actual.

Las mutaciones financieras usan el cerrojo/transacción existente `InventoryTransaction`, revisiones y claves idempotentes. Una confirmación congela el requerimiento de pago cifrado antes de ejecutar el motor de venta; repetirlo devuelve la misma operación. Las respuestas y errores tardíos se aplican al marco/UUID que los originó. La captura de cámara no reinicia por alternar cuentas y los resultados atrasados verifican también el UUID; `PSR-POS-TOKEN:` se resuelve antes del identificador de producto y nunca agrega artículos.

El navegador mantiene un marco por cuenta. IndexedDB almacena respaldos AES-GCM con Web Crypto, IV aleatorio y clave no extraíble en memoria. La clave de dispositivo está cifrada en el servidor y se entrega con autenticación y `no-store`; no se persiste en LocalStorage. LocalStorage conserva únicamente preferencia de atajos; SessionStorage conserva el UUID activo. Los respaldos locales y el requerimiento idempotente no se descartan por un error de red. Tras cerrar/reabrir el navegador es necesaria autenticación y conexión para recuperar la clave; **no se promete arranque completamente desconectado ni autenticación sin servidor**. Dentro de una sesión cargada se conserva la edición sin conexión y se sincroniza al volver.

El polling (15 s, solo pestaña visible) consulta resúmenes, sin recalcular cada carrito ni tocar caja/stock. La lista pagina a 100, no limita el total de cuentas. La consulta usa metadatos y cantidades agregadas; los permisos se reutilizan por sucursal/estado en esa consulta. Un cambio remoto con ediciones locales muestra comparación y exige elegir conservar, cargar servidor o guardar explícitamente la versión local. Una actualización de cuenta limpia se vuelve a cargar sin seleccionar otra cuenta.

## Mover, dividir y unir

Cada operación exige revisiones origen/destino, motivo, política de precios, política de promoción, vista previa y huella aceptada. La vista previa ejecuta **el mismo** guardado y cotización dentro de una transacción que siempre se revierte. No deja borradores, vínculos ni auditorías parciales. Confirmar recalcula bajo bloqueo y rechaza si cambió la cotización.

- El destino conserva cliente, tarifa, modalidad y temporada; una cuenta nueva toma los del primer origen.
- Por defecto los productos trasladados reciben el precio de la tarifa destino. Conservar precios requiere permiso explícito de ajuste; no se presta la autorización del vendedor origen.
- Los descuentos manuales ya distribuidos se trasladan como importes por partida usando `PosDiscountService::proportion`; al dividir una cantidad, el residuo en centavos queda en origen. No se duplica un descuento fijo o una bonificación completa. Las promociones se recalculan por cuenta e identidad.
- Las partidas conservan identidad independiente, incluso si el destino ya tiene esa presentación con otra condición. El carrito trabaja por UUID de partida al editarla.
- Unir conserva las partidas históricas de los orígenes y los cierra con `merged_into_id`; no los convierte en ventas ni los borra. Sus fichas se liberan.
- Las distribuciones mixtas por importe necesitan revisión si deja de cuadrar su suma; el checkout existente impide cobrarlas hasta corregirla.
- No se trasladan cuentas congeladas/listas/cobradas ni carritos vinculados a la entrega de una consignación. Tampoco se fragmenta un pedido público ya vinculado: su confirmación conserva el flujo de seguimiento original. Volver a selección o resolver el vínculo original antes de usar operaciones generales.

El requerimiento confirmado de reorganización se respalda cifrado para recuperar una respuesta perdida con la misma clave después de recargar.

## Inventario y fichas

Abrir o editar una cuenta no descuenta ni reserva físicamente. El informe separa físico conocido, reserva de eventos, compromisos informativos de cuentas, pedidos públicos **ya preparados como carrito**, y disponible después de compromisos. Se usa la equivalencia de la presentación a unidades físicas y el tamaño del empaque. Un pedido preparado aparece una sola vez. Los pedidos públicos sin carrito no agregaban una reserva física en el sistema existente y no se inventa una nueva. Se advierte sobre equivalencias sin resolver, registro de stock desconocido o sobrecompromiso.

Fichas: número por sucursal y código opaco aleatorio en el espacio `PSR-POS-TOKEN:`. Una ficha y una cuenta tienen como máximo una asignación viva. Se preserva historial de asignación/liberación, actor y dispositivo. Finalizar, cancelar, entregar consignación o fusionar libera la ficha. Deshabilitar exige liberarla previamente. Los PDF usan BaconQrCode y DomPDF ya instalados, con zona silenciosa y texto grande; reimprimir conserva los códigos. Se generan/imprimen lotes de hasta 200 sin limitar la cantidad total de fichas.

## Contratos añadidos

Rutas equivalentes bajo `/api/cashier` y `/inventory/operations/cashier`, autenticadas y con las protecciones existentes:

| Ruta relativa | Finalidad |
| --- | --- |
| GET accounts/bootstrap | Bandera, clave del dispositivo, preferencia y resúmenes propios |
| GET/POST accounts | Buscar/listar/crear; `X-POS-Device` UUID para dispositivo |
| GET/PUT accounts/{uuid} | Proyección y guardado con revisión/request_id |
| POST accounts/{uuid}/activate | Preferencia del dispositivo |
| POST accounts/{uuid}/adopt | Adopción idempotente de un borrador propio existente |
| POST accounts/{uuid}/{alias,ready,open,cancel,transfer} | Acción explícita con revisión/request_id |
| GET accounts/{uuid}/{inventory,recipients,history} | Compromisos, destinatarios autorizados y auditoría paginada |
| POST accounts/reorganize | `preview`, operación move/split/merge, fuentes y revisiones, cantidades por line_uuid, destino, políticas, motivo; confirmar con preview_hash |
| GET/POST accounts/tokens | Listar/generar rangos autorizados |
| POST accounts/tokens/scan | Resolver ficha bajo autenticación y permisos de cuenta |
| POST accounts/tokens/{id} | Asignar/liberar/habilitar/deshabilitar |
| GET accounts/tokens/pdf | PDF autorizado por sucursal y rango |
| POST receipt-share | Autorizar venta/checkout y producir enlace temporal |

GET `/nota-publica/{reference}` valida firma y vencimiento; es público y de solo lectura. No hay endpoint de pago o edición público. Las rutas anteriores siguen disponibles; claim/suspend/resume legacy no permiten modificar una cuenta gestionada saltándose sus reglas.

## Estándares y decisiones

Aplicados AGENTS del proyecto, TejuinoLabs core (datos/concurrencia, seguridad/privacidad, pruebas, accesibilidad y trabajo incremental), stack Laravel y skill `laravel-expert`. Se reutilizaron los motores existentes, permisos por ámbito, auditoría y bibliotecas instaladas. Prettier se ejecutó temporalmente desde `/private/tmp`, sin modificar dependencias del proyecto. Ver resultados, límites medidos y pendientes físicos en [bitácora](avance.md).

Validación del nombre de cuenta (21-12-2026): 16 pruebas Node y 48 pruebas PHP de cuentas/QR aprobadas, más build Vite. El nombre de la cuenta en QR es una proyección exclusiva del personal autenticado; la página pública de resultado conserva su proyección mínima sin este dato.
