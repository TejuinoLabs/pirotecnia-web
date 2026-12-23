# Bandeja de solicitudes del catálogo público

2026-12-10 · Implementación y verificación automatizada local completas. Aceptación humana y dispositivos físicos pendientes.

## Actualización posterior

La edición simple, el cierre con venta confirmada en POS, el seguimiento del cliente y el guardado opcional de carritos se describen en [la iteración de pedidos y venta](../M01-pedidos-venta-seguimiento/README.md). Ese documento sustituye las políticas anteriores de cierre independiente y persistencia automática; las cifras de pruebas de este documento corresponden a la primera iteración.

## Uso

Desde la campana **Solicitudes** del POS se abre `/cashier/solicitudes`. La salida reutiliza la protección del carrito: guarda los cambios y bloquea salir cuando existe un cobro por recuperar. El modal administrativo anterior se retiró; la configuración general del catálogo continúa disponible en su ubicación actual.

Las bandejas **Nuevas**, **En atención**, **Historial** y **Todas** muestran cantidades generales. La consulta permite buscar nombre del cliente, teléfono o referencia, filtrar estado, responsable actual y avisos sin leer, con paginación de 20 registros. Las cantidades de las pestañas son generales; el pie cuenta únicamente los resultados filtrados. La consulta y página se conservan en el fragmento de la URL al abrir un detalle y volver. La búsqueda ignora acentos, sin cambiar los nombres almacenados.

Cada fila muestra referencia, nombre del cliente, fecha local de México con tiempo relativo, estado y nombre del responsable. En teléfono se convierte en tarjetas. Abrir el detalle marca exclusivamente el aviso del empleado actual como leído mediante POST autenticado y CSRF; no cambia el estado de atención ni la revisión del registro.

El detalle organiza resumen, contacto, productos, dirección, validaciones, actividad y opciones administrativas. Los productos separan nombre, presentación, cantidad, precio público y subtotal. La separación visual retira solo un sufijo idéntico de presentación, sin modificar el snapshot histórico. Nulos siguen pendientes y cero sigue siendo cero. El subtotal utiliza la aritmética decimal existente y el resumen identifica que el importe conocido puede ser parcial.

El teléfono del cliente abre WhatsApp con un mensaje de recepción del pedido, la lista de productos guardados con cantidad y presentación, y tres opciones: recoger, envío programado de $70 (8:00pm–10:00pm) o prioritario de $120 (1hr). El empleado revisa y envía el mensaje en WhatsApp. Los números mexicanos de diez dígitos usan el prefijo 52; se conservan los internacionales y no se genera enlace si falta un teléfono válido. Estas opciones son texto de contacto y no actualizan la cotización de entrega del sistema.

La acción principal permanece visible en el pie fijo al desplazarse. **Revisar requisitos** lleva el foco al checklist. Actividad, asignación, notas, geografía, fuentes y ajustes manuales aparecen en secciones desplegables, según permisos y tarea. No hay selector genérico de estado ni campo numérico para capturar identificadores de empleados.

**Tomar para revisión** asigna la solicitud al empleado autorizado con la transición existente. El administrador puede buscar empleados por nombre y ver sus roles. La selección siempre se vuelve a autorizar en el servidor. La asignación inicial no pide un motivo innecesario; cambiar un responsable existente exige motivo. Cancelar o rechazar requiere confirmación y conserva el historial.

El checklist diferencia completada, pendiente, revisión manual y por corregir. Reutiliza la tarifa calculada y la confirmación regulatoria registrada en auditoría. Los permisos, transporte, mercancía y destino nunca se marcan por defecto: cada autorización requerida en una transición exige confirmación explícita. El precio cotizado no autoriza transporte. La operación **Crear venta suspendida** usa los puntos autorizados del POS y conserva las revisiones y procedimientos de confirmación posteriores; no registra automáticamente un cobro, venta o movimiento.

El modo **Aa · Accesibilidad** amplía texto y controles, guarda solo esa preferencia por usuario y conserva la identidad visual. Se respeta también el modo accesible del menú general. Las acciones ofrecen foco visible, nombres descriptivos, motivos de bloqueo y regiones de error/estado. Los datos personales y la captura de revisión no se guardan en localStorage. Cambiar de vista o salir advierte cuando hay captura pendiente. Un fallo o conflicto conserva la captura; recargar desde el servidor restablece las confirmaciones para revisar la versión actual.

## Arquitectura y permisos

No se agregan tablas, migraciones ni fuentes de verdad. `public_catalog_requests`, `notifications` e `inventory_audits` siguen siendo los registros existentes.

| Responsabilidad | Archivo |
| --- | --- |
| Página, transporte JSON, empleados y lectura de avisos | `app/Http/Controllers/API/PublicRequestController.php` |
| Proyección de bandeja, nombres, fechas, acciones, checklist y actividad | `app/Services/PublicCatalog/PublicRequestWorkspace.php` |
| Máquina de estados, asignación, cotización, preparación y bloqueos existentes | `app/Services/PublicCatalog/PublicCatalogService.php` |
| Rutas autenticadas web/API y página dedicada | `routes/cashier.php`, `routes/web.php` |
| Ficha y componentes administrativos compartidos | `resources/views/panel/public-requests/index.blade.php` |
| Estado, navegación, captura, selección y errores en español | `resources/js/public-request-workspace.js`, importado desde `resources/js/app.js` |
| Estilos sobre las primitivas administrativas y colores existentes | `resources/css/app.css` |
| Campana y salida protegida; retiro de lógica/modal obsoletos | `resources/js/pos-commercial.js`, `resources/views/panel/cashier/index.blade.php`, `resources/views/panel/cashier/partials/public-requests.blade.php` |
| Prevención de nuevas importaciones con texto perdido | `app/Services/Products/ProductCsvFormat.php` |
| Auditoría de solo lectura de campos dañados | `app/Console/Commands/AuditCatalogText.php` |

`PublicCatalogService::TRANSITIONS` es la única definición de transiciones utilizada por revisión y proyección. Las acciones pueden mostrarse bloqueadas si la transición existe, explicando autorización o requisito pendiente; nunca se ofrece una transición ajena al estado actual. Los booleanos capturados en la interfaz no sustituyen las validaciones del servicio.

| Acción | Controles de servidor |
| --- | --- |
| Bandeja, ficha, marcar aviso propio, tomar y avanzar atención | `sales.record_own`; cuenta activa; para mutar, revisión vigente y propiedad/asignación permitida |
| Buscar empleados / asignar | `settings.manage`; empleado activo con `sales.record_own`; revisión vigente; registro abierto; motivo al reasignar |
| Confirmar revisión | `sales.record_own` + `settings.manage`; confirmación regulatoria explícita y transición válida |
| Revisar tarifa | `settings.manage`; responsable actual, revisión vigente y estado permitido; cotización con configuración original |
| Autorizar entrega | Permisos anteriores + `inventory.dispatch`; servicio habilitado, tarifa calculada y autorizaciones explícitas de transporte, mercancía y destino |
| Preparar venta suspendida | Servicio de borradores existente, responsable asignado, estado permitido y punto de venta autorizado; ficha requiere también `prices.view` para ofrecer el contexto del POS |

La bandeja hace paginación SQL y une responsables en una consulta. Los nombres del cliente permanecen cifrados: solo se descifra la página mostrada; al buscar se recorren los candidatos filtrados con cursor en memoria. Esto evita duplicar datos personales en un índice en texto claro. La búsqueda de empleados reutiliza los permisos efectivos del servicio de autorización; no deduce acceso por el nombre del rol.

Las respuestas administrativas usan `private, no-store`. La ficha del vendedor excluye origen/configuración técnica de tarifas y notas internas administrativas. La API mantiene los campos anteriores compatibles y añade proyecciones de presentación. Los identificadores siguen viajando internamente para referencias y concurrencia; no son entradas principales de la interfaz.

## Calidad de texto: hallazgo y regularización segura

La revisión identificó que Blade usa `meta charset=utf-8`, JSON serializa Unicode y MySQL se configura con `utf8mb4`. El importador CSV rechazaba bytes UTF-8 inválidos, pero aceptaba el carácter Unicode de reemplazo **U+FFFD**, que sí es UTF-8 válido. Por eso un texto ya dañado podía persistirse y copiarse a solicitudes. Ahora la previsualización lo rechaza y explica que debe cotejarse con el archivo original. Los acentos válidos se conservan y están probados con **Cañón, José y Ángela**.

```sh
php85 artisan catalog:audit-text
```

El diagnóstico no modifica registros ni descifra datos personales. Señala tabla, referencia y campo con U+FFFD, bytes inválidos o posibles secuencias de mojibake, para revisión humana. La ejecución sobre la base local señaló **50 campos candidatos** en productos, metadatos CSV y una solicitud. El conteo corresponde a campos, no a 50 productos distintos. No es una certificación de una causa única de todos los datos heredados: falta el archivo original de esas importaciones.

Regularización: conservar respaldo y reporte; cotejar cada SKU/referencia con fuente original válida; corregir solo datos actuales mediante la ficha autorizada y su auditoría; revisar alias/presentaciones asociados; conservar las solicitudes y comprobantes históricos. U+FFFD pierde información y no permite inferir automáticamente si faltaba una ñ, un acento u otro carácter. No se ejecutaron reemplazos masivos ni una migración destructiva. Las solicitudes afectadas conservan su texto y muestran **Texto de origen por revisar** y un requisito **Por corregir**. La corrección nominal de esos históricos queda pendiente del cotejo autorizado.

## Diagramas

### Navegación

```mermaid
flowchart LR
    POS[POS: campana Solicitudes] --> Salida[Guardar carrito / recuperar cobro pendiente]
    Salida --> Bandeja[Bandeja dedicada]
    Bandeja --> Nuevas[Nuevas]
    Bandeja --> Atencion[En atención]
    Bandeja --> Historia[Historial]
    Nuevas & Atencion & Historia --> Ficha[Detalle por tareas]
    Ficha --> Bandeja
    Ficha --> Suspendida[Venta suspendida en POS]
```

### Máquina de estados existente

```mermaid
stateDiagram-v2
    [*] --> received
    received --> under_review: Tomar / asignar
    received --> rejected
    received --> cancelled
    under_review --> pending_information
    pending_information --> under_review
    under_review --> confirmed: Administrador y revisión explícita
    under_review --> rejected
    under_review --> cancelled
    pending_information --> rejected
    pending_information --> cancelled
    confirmed --> preparing: Iniciar / preparar borrador
    confirmed --> cancelled
    preparing --> ready
    preparing --> cancelled
    ready --> authorized_delivery: Tarifa y autorizaciones independientes
    ready --> completed
    ready --> cancelled
    authorized_delivery --> completed
    authorized_delivery --> cancelled
    completed --> [*]
    rejected --> [*]
    cancelled --> [*]
```

### Flujo de acción

```mermaid
flowchart TD
    Abrir[Abrir solicitud y marcar aviso propio leído] --> Proyectar[Proyectar estado, permisos, responsable e historial]
    Proyectar --> Accion[Mostrar acciones del estado vigente]
    Accion --> Requisitos{Requisitos completos?}
    Requisitos -- No --> Explicar[Explicar pendientes y abrir checklist]
    Requisitos -- Sí --> Enviar[Enviar intención y revisión vigente]
    Enviar --> Servicio[Servicio existente: permiso, bloqueo, propiedad y transición]
    Servicio --> Conflicto{Conflicto o fallo?}
    Conflicto -- Sí --> Conservar[Conservar captura y solicitar recarga]
    Conflicto -- No --> Auditar[Persistir y auditar en transacción]
    Auditar --> Proyectar
```

### Clases

```mermaid
classDiagram
    PublicRequestController --> PublicCatalogService
    PublicRequestController --> PublicRequestWorkspace
    PublicCatalogService --> PublicRequestWorkspace : proyecciones
    PublicRequestWorkspace --> PublicCatalogService : TRANSITIONS
    PublicCatalogService --> AuditService
    PublicCatalogService --> PosDraftService
    PublicCatalogService --> DeliveryFeeService
    PublicRequestWorkspace --> InventoryAccess
    PublicRequestWorkspace --> AuthorizationService
    PublicRequestWorkspace --> Notifications : lectura individual
    PublicRequestWorkspace --> InventoryAudits : actividad existente
    publicRequestWorkspaceJS --> PublicRequestController : sesión y CSRF
```

### Casos de uso

```mermaid
flowchart LR
    Cajero[Empleado autorizado] --> Consultar[Buscar y filtrar solicitudes]
    Cajero --> Leer[Consultar ficha y actividad]
    Cajero --> Tomar[Tomar para revisión]
    Cajero --> Preparar[Preparar venta suspendida]
    Administrador[Administrador autorizado] --> Asignar[Buscar y reasignar responsable]
    Administrador --> Revisar[Confirmar revisión regulatoria]
    Administrador --> Tarifa[Revisar dirección y tarifa]
    Despacho[Administrador con permiso de despacho] --> Entrega[Autorizar entrega explícitamente]
    Tomar & Preparar & Asignar & Revisar & Tarifa & Entrega --> Control[Permisos, revisión vigente, propiedad y auditoría]
```

## Pruebas y aceptación

- **114 pruebas PHP / 1,097 aserciones aprobadas**: bandeja, búsqueda acentuada, filtros, paginación, lectura individual, permisos, selección de empleado, reasignación, transiciones inválidas, confirmación regulatoria, revisión obsoleta, propietario concurrente, auditoría, UTF-8, CSV, reparación de catálogo, borradores, checkout y sitio público.
- **35 pruebas Node aprobadas**: 30 de regresión POS y salida protegida, 5 de la nueva ficha (errores en español, búsqueda fuera de orden, conservación de captura, autorizaciones explícitas e importes exactos).
- **Chrome / HTTP y CSRF reales, SQLite desechable:** cuatro tamaños 1280×800, 768×1024, 1024×768 y 390×844; bandeja, detalle, modo accesible, acción visible y enfocable con altura mínima de 44 px, ausencia de desbordamiento horizontal, búsqueda, conflicto de revisión, reasignación, preparación, tarifa, autorización y cierre; sin nuevas ventas ni movimientos por el flujo de solicitudes. **13 capturas**.
- Regresión Chrome del POS existente aprobada: recuperación, precio manual, suspensión, consignación, valoración y solicitud pública; cuatro tamaños. [Resultados](../M01-mejoras-pos-2026-12/evidencia/resultados.json).
- Build, Pint, compilación Blade, sintaxis JS y `git diff --check` aprobados. Persiste la advertencia de tamaño del bundle administrativo mayor de 500 kB; sin dependencias nuevas.

[Salida PHP](evidencia/phpunit.txt) · [Salida Node](evidencia/node.txt) · [Build](evidencia/build.txt) · [Resultados Chrome](evidencia/resultados.json).

| Vista | Escritorio | iPad vertical | iPad horizontal | Teléfono |
| --- | --- | --- | --- | --- |
| Bandeja | [Captura](evidencia/escritorio-bandeja.png) | [Captura](evidencia/ipad-vertical-bandeja.png) | [Captura](evidencia/ipad-horizontal-bandeja.png) | [Captura](evidencia/telefono-bandeja.png) |
| Detalle | [Captura](evidencia/escritorio-detalle.png) | [Captura](evidencia/ipad-vertical-detalle.png) | [Captura](evidencia/ipad-horizontal-detalle.png) | [Captura](evidencia/telefono-detalle.png) |
| Accesible | [Captura](evidencia/escritorio-accesible.png) | [Captura](evidencia/ipad-vertical-accesible.png) | [Captura](evidencia/ipad-horizontal-accesible.png) | [Captura](evidencia/telefono-accesible.png) |

[Solicitud completada](evidencia/solicitud-completada.png). Se inspeccionaron visualmente escritorio, teléfono e iPad accesible. Las capturas contienen datos sintéticos. No se dispone de una captura previa del modal tomada en esta iteración.

Archivos de pruebas: `tests/Feature/Authorization/PublicCatalogRequestTest.php`, `tests/Feature/Products/ProductCsvTest.php`, `tests/Browser/pos-startup.test.mjs`, `tests/Browser/public-request-workspace-unit.test.mjs`, `tests/Browser/public-request-workspace.test.mjs` y `tests/Browser/seed-public-request-workspace.php`.

Comandos reproducibles:

```sh
php85 -d memory_limit=512M vendor/bin/phpunit tests/Feature/Authorization/PublicCatalogRequestTest.php tests/Feature/Authorization/PosDraftTest.php tests/Feature/Authorization/PosMixedCheckoutTest.php tests/Feature/Authorization/CashierResolutionTest.php tests/Feature/Products/ProductCsvTest.php tests/Feature/Products/ProductCatalogRepairTest.php tests/Feature/Website/PublicWebsitePageTest.php
node --test tests/Browser/public-request-workspace-unit.test.mjs tests/Browser/pos-catalog-capture.test.mjs tests/Browser/pos-discounts.test.mjs tests/Browser/pos-draft.test.mjs tests/Browser/pos-layout.test.mjs tests/Browser/pos-startup.test.mjs tests/Browser/pos-viewport.test.mjs
# Solo sobre la base desechable del fixture, sin archivo previo:
php85 tests/Browser/seed-pos-improvements.php
php85 tests/Browser/seed-public-request-workspace.php
php85 -S 127.0.0.1:8797 -t public tests/Browser/serve-pos-improvements.php
# En otra terminal:
node tests/Browser/public-request-workspace.test.mjs
```

### Límites pendientes

La emulación Chrome no certifica Safari/iPad físico, VoiceOver ni todas las combinaciones de zoom. Las pruebas de revisión obsoleta y propietario concurrente verifican conflictos observables secuenciales; SQLite no acredita contención simultánea de bloqueos MySQL. Los avisos del POS mantienen su sondeo existente. Buscar datos cifrados recorre candidatos y la selección de empleados evalúa los permisos existentes por usuario: medir con un volumen mayor antes de introducir índices alternativos o cachés. La asignación y entrega mantienen las reglas existentes; no se añaden autorizaciones implícitas.

No se desplegó a producción, no se aplicaron migraciones operativas ni se modificaron solicitudes históricas para corregir texto. Los 50 campos señalados necesitan cotejo y aceptación humana.
