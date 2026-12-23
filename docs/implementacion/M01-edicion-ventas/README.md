# Edición administrativa de ventas y nota PDF

2026-12-11 · IMPLEMENTADO y verificado localmente; pendiente de aceptación humana y dispositivos físicos.

## Uso

En **Comercial → Ventas → Editar**, un administrador abre la ficha dedicada de la venta. También se ofrece **Editar venta** en el comprobante de contado del POS cuando tiene permisos. La ficha permite modificar:

- Nombre, teléfono, correo, dirección y Permiso General del cliente de la venta.
- Productos y presentaciones, cantidades y precios unitarios.
- Descuento, impuestos y observaciones.
- Motivo opcional para identificar la corrección en el historial.

La selección de productos se puede buscar por nombre o SKU. Las presentaciones y precios disponibles proceden de los registros existentes; si falta precio, se captura explícitamente. Modificar un precio de venta no actualiza el catálogo ni otras ventas. El cliente maestro tampoco se modifica automáticamente.

El usuario confirmó que, al ajustar pedidos antes de enviarlos, **el total debe cambiar al nuevo importe**. El servidor recalcula subtotal, descuento, impuestos y total con la aritmética decimal existente. La nota vigente muestra ese nuevo total. Los datos del cobro originalmente registrado conservan su importe real; editar la nota no crea un cobro, devolución o abono ficticio.

**Guardar cambios** es la única acción principal y permanece visible. El formulario informa cambios sin guardar, protege la salida accidental y conserva la captura tras un fallo. El reintento utiliza la misma clave de operación; dos administradores no pueden sobrescribir una revisión más reciente sin recargar.

## Inventario y seguridad

- Se requieren rol activo `admin` o `root` y permisos efectivos `sales.manage` y `sales.view`. Los permisos de administración de ventas de otro rol conservan su comportamiento anterior; no conceden esta corrección completa.
- Se mantienen las autorizaciones del almacén/punto de venta, la identificación de activos, la protección de existencias y los procedimientos de paquetes abiertos existentes.
- Cambiar solo datos del cliente, notas, precios, descuentos o impuestos no genera movimientos de inventario.
- Al cambiar referencias físicas o cantidades se revierte y registra la salida mediante el servicio de ventas e inventario existente, en una transacción. Se conserva el historial de movimientos, partidas y conciliaciones.
- Si una corrección genera faltantes administrativos, requiere confirmación explícita de existencia física, como el POS. No se activan verificaciones por defecto ni se generan existencias artificiales.
- Una venta cancelada o histórica sin conciliación operativa no se convierte silenciosamente en venta editable. Una solicitud de cancelación pendiente debe resolverse antes de corregir la venta.
- La edición conserva fecha y almacén originales. El estado confirmado no vuelve a borrador mediante esta ficha; la cancelación mantiene su autorización independiente.

La funcionalidad se aplica a registros del listado de **Ventas**, incluidas las ventas de contado del POS. Las operaciones de crédito/consignación y cuentas de temporada mantienen sus servicios y pantallas comerciales existentes; no se convierten en filas de ventas para simular su edición.

## Revisiones y compatibilidad

Se agregó la migración `2026_12_26_000001_version_administrative_sale_edits.php`:

- `sales.edit_revision`: revisión vigente, inicialmente 0.
- `sales.client_permit`: permite conservar el dato también en ventas administrativas sin comprobante de caja.
- `operational_sale_items.sale_revision`: permite retener partidas anteriores y las referencias de conciliación. La unicidad incluye la revisión.
- `sale_revisions`: actor, motivo y snapshot cifrado de la venta, partidas y comprobante antes/después.

No se borran partidas anteriores para reemplazar productos. La consulta vigente de `SaleService::items` filtra por la revisión actual; los movimientos y conciliaciones mantienen sus identificadores históricos. Las revisiones se conservan también en correcciones sin cambios físicos, evitando movimientos de almacén innecesarios.

La migración se aplicó únicamente en la base local, verificando entorno/host locales y conservando metadatos previos. Antes y después: **5 ventas, 25 partidas, 5 comprobantes y 3 conciliaciones**, sin modificación de sus importes o contenidos. No hubo despliegue productivo. El rollback se protege si ya existen revisiones.

La ruta antigua de edición de cliente permanece compatible. El bloqueo de modificación de productos por esa ruta no se retiró: la corrección completa usa una operación administrativa autorizada, con revisión e idempotencia propias.

### Compatibilidad del origen del precio — 16 de diciembre de 2026

Las partidas corregidas guardan `price_origin=admin_correction`, compatible con los 20 caracteres de la columna existente. El valor anterior `administrative_correction` excedía ese tamaño y MySQL rechazaba el guardado con error 1406; SQLite no aplicaba ese límite. No se requiere migración. La regresión verifica el valor persistido al cambiar solo una cantidad y reintentar la operación. Se verificó además el servicio completo con idempotencia en MySQL local, conservando el cobro original y revirtiendo la transacción de prueba para restaurar venta y existencias. Las 10 pruebas de edición pasan con 100 aserciones; Pint verifica los dos archivos PHP modificados.

## Imprimir y descargar

**Imprimir nota PDF** aparece en el listado, detalle y ficha de edición. Abre la nota en el visor PDF del navegador (`inline=1`) para imprimirla. **Descargar PDF** conserva la descarga habitual.

El PDF utiliza los datos vigentes de la venta y su snapshot de precios; no reconstruye importes históricos con el catálogo actual. La corrección se identifica con su revisión. **Historial de correcciones → Ver nota anterior** recupera el documento anterior sin sobrescribirlo. Si la venta está cancelada, la marca **CANCELADA** también aparece al consultar una versión anterior.

Las ventas administrativas sin recibo de caja también tienen nota PDF, identificada como documento sin cobro acreditado. Los datos de cobro desconocidos no se presentan como un pago en efectivo de cero.

Se conservaron logo, marca de agua, datos del emisor y texto reglamentario existentes. Se ajustaron las filas de relleno para que la nota corta con la indicación de revisión no genere una segunda página vacía. Se conservan pesos capturados; un peso desconocido continúa en blanco. Las dos notas sintéticas verificadas tienen una página cada una y se revisaron renderizadas.

## Arquitectura y archivos

| Responsabilidad | Archivos |
| --- | --- |
| Autorización, validación, revisión, cálculo y snapshots | `app/Services/Cashier/SaleCorrectionService.php` |
| Versiones de partidas y reutilización de inventario | `app/Services/Inventory/SaleService.php` |
| Compatibilidad con edición anterior de cliente | `app/Services/Cashier/CashierCustomerService.php` |
| API de consulta/corrección y permiso de entrada desde POS | `app/Http/Controllers/API/SaleController.php`, `app/Http/Controllers/API/CashierController.php`, `routes/inventory_api.php` |
| Ficha dedicada y acceso administrativo | `app/Http/Controllers/Panel/SaleController.php`, `resources/views/panel/sales/editor.blade.php` |
| Captura, cálculos visuales, reintento y cambios pendientes | `resources/js/sale-editor.js`, importado por `resources/js/app.js` |
| Enlaces del listado, detalle y comprobante POS | `resources/js/inventory-panel.js`, `resources/views/panel/cashier/index.blade.php` |
| Estilos sobre primitivas compartidas | `resources/css/app.css` |
| PDF vigente/histórico y visualización en navegador | `app/Services/Cashier/CashierReceiptPdf.php`, `resources/views/pdf/cashier-receipt.blade.php` |
| Esquema aditivo y protección del historial | Migración indicada |

API autenticada: `GET sales/{id}/editor`, `PUT sales/{id}/correction`, `GET sales/{id}/receipt.pdf?inline=1` y consulta histórica `revision=N`. Disponibles bajo los prefijos de inventario existentes. La corrección acepta `expected_revision` y reutiliza `Idempotency-Key`; no se agregaron modelos de precios, inventario o cobros paralelos.

```mermaid
flowchart LR
    Ventas[Listado de ventas] --> Editar[Ficha administrativa]
    POS[Comprobante de contado POS] --> Editar
    Editar --> Guardar[Guardar revisión vigente]
    Guardar --> Autorizar[Rol, permisos, cancelación y concurrencia]
    Autorizar --> Calcular[Recalcular nuevo total]
    Calcular --> Cambio{Cambian cantidades o referencias?}
    Cambio -- Sí --> Inventario[Compensar y registrar por servicios existentes]
    Cambio -- No --> SinMovimientos[Conservar existencias]
    Inventario & SinMovimientos --> Historial[Partidas, snapshot cifrado y auditoría]
    Historial --> Nota[Nota PDF vigente]
    Historial --> Anterior[Nota anterior consultable]
```

```mermaid
classDiagram
    SaleController --> SaleCorrectionService
    SaleCorrectionService --> SaleService
    SaleCorrectionService --> InventoryTransaction
    SaleCorrectionService --> IdempotencyService : transporte existente
    SaleCorrectionService --> AuditService
    SaleCorrectionService --> CashierCustomerService
    SaleService --> InventoryMovementService
    SaleService --> ProductPresentationService
    CashierReceiptPdf --> CashierService
    CashierReceiptPdf --> SaleService
    CashierReceiptPdf --> SaleRevisions : snapshots cifrados
    SaleEditorJS --> SaleController : sesión y CSRF
```

```mermaid
flowchart LR
    Administrador --> Datos[Editar datos del cliente]
    Administrador --> Productos[Corregir productos, cantidades y precios]
    Administrador --> Importes[Actualizar total, descuento e impuestos]
    Administrador --> Historia[Consultar revisión anterior]
    Lector[Usuario autorizado para ventas] --> Imprimir[Imprimir / descargar nota PDF]
    Productos & Importes & Datos --> Control[Permisos, versión, idempotencia y auditoría]
```

## Pruebas y evidencias

**113 pruebas PHP /1,239 aserciones aprobadas** y **40 pruebas Node aprobadas**. Incluyen sustitución, cambios de total al alza/baja, cantidades, precios/descuento/impuestos sin movimientos indebidos, pesos, historial, permisos, solicitudes de cancelación, revisión obsoleta, reintentos, preservación de conciliaciones, inventario, POS, solicitudes públicas y regresión PDF existente.

Chrome aprobó el editor en **1280×800, 768×1024, 1024×768 y 390×844**, sin desbordamiento del documento. Verificó cliente/producto/cantidad/precio, total nuevo de 37.50, guardado, rechazo de revisión obsoleta, enlaces de impresión del listado y PDFs actual/anterior. Se generaron **6 capturas y 2 PDFs sintéticos**, con extracción de texto y revisión visual de ambas páginas renderizadas. Build, Pint, sintaxis JS, Blade y diff check aprobados. Se conserva la advertencia existente de bundle administrativo mayor de 500 kB.

[Pruebas PHP](evidencia/phpunit.txt) · [Pruebas Node](evidencia/node.txt) · [Build](evidencia/build.txt) · [Resultados Chrome](evidencia/resultados.json).

| Evidencia | Archivo |
| --- | --- |
| Editor de escritorio | [Captura](evidencia/escritorio-editar-venta.png) |
| iPad vertical / horizontal | [Vertical](evidencia/ipad-vertical-editar-venta.png), [horizontal](evidencia/ipad-horizontal-editar-venta.png) |
| Teléfono / venta guardada | [Edición](evidencia/telefono-editar-venta.png), [guardada](evidencia/telefono-venta-actualizada.png) |
| Listado con impresión | [Captura](evidencia/escritorio-listado-pdf.png) |
| Nota vigente de prueba | [PDF](evidencia/nota-corregida.pdf), [render](evidencia/nota-corregida.jpg) |
| Nota anterior de prueba | [PDF](evidencia/nota-anterior.pdf), [render](evidencia/nota-anterior.jpg) |

Pruebas nuevas: `tests/Feature/Authorization/SaleCorrectionTest.php`, `tests/Browser/sale-editor.test.mjs`, `tests/Browser/sale-editor-e2e.mjs`, `tests/Browser/seed-sale-editor.php`. Los fixtures usan exclusivamente SQLite desechable y datos ficticios, sin editar ventas operativas.

Pendientes: aceptación humana, Safari/iPad físico, lector de pantalla y contención simultánea en MySQL. Las pruebas de concurrencia verifican revisión obsoleta e idempotencia; SQLite no certifica los bloqueos simultáneos del motor productivo.

## Corrección de contacto con campos opcionales vacíos — 2026-12-23

Editar únicamente el nombre y teléfono con correo vacío podía devolver 500:
el middleware transforma el campo vacío en `null`, pero las columnas heredadas
`sales.client_email` y `sales.client_phone` no admiten nulos. La actualización de
cliente normalizaba estos valores y la corrección administrativa los sobrescribía
después con los nulos originales. Por eso reintentar la misma captura repetía
el error.

La corrección normaliza a cadena vacía los campos de contacto presentes antes de
persistirlos. Se conserva la validación de correo cuando se proporciona y la
normalización no agrega campos ausentes de la solicitud. Se realiza en el servicio,
después del cálculo de idempotencia del controlador, para conservar la identidad
de los reintentos existentes.

Las regresiones HTTP del editor cubren nombre/teléfono sin correo, solo nombre y
contactos nulos explícitos, además del mismo reintento, historial único, inventario
y cobro intactos y nombre/teléfono en el PDF actualizado. No requiere migración ni
cambios de activos web. La corrección necesita desplegar el código PHP; no modifica
ventas en producción automáticamente.
