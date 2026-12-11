# Pedidos: edición, venta, seguimiento y guardado explícito

Estado: IMPLEMENTADO y verificado localmente; aceptación humana y dispositivos físicos pendientes. Complementa y sustituye las políticas de cierre y persistencia descritas en las iteraciones anteriores de [solicitudes](../M01-solicitudes-ux/README.md) y [tienda](../M01-catalogo-tienda/README.md).

## Comportamiento funcional

### Confirmar la venta

Antes, **Completar atención** cerraba administrativamente una solicitud sin registrar una venta. Por decisión del propietario, la acción final es ahora **Confirmar venta en POS**: abre una única operación vinculada y permite revisar artículos, importes, modalidad y medios de pago antes de confirmar. Se conserva la autorización regulatoria y de despacho donde corresponde; crear un borrador no equivale a cobrar.

- Si existe una venta en curso, el puente conserva su registro preparatorio como suspendido antes de abrir la solicitud. Un cobro pendiente bloquea el cambio hasta recuperarlo.
- La selección de punto se solicita solo si hace falta; no se inventa una sucursal.
- El puente reutiliza la identidad del dispositivo del POS y el borrador vinculado. Reintentar no genera otro borrador ni otra venta.
- La URL de entrada del POS contiene únicamente la referencia UUID del borrador y se limpia después de abrirlo. Si hay un carrito en memoria, se conserva y se solicita terminarlo o suspenderlo antes de reemplazarlo.
- Confirmar desde el POS crea la venta de contado o la operación comercial correspondiente mediante los servicios existentes. Registra el vínculo y un evento de auditoría dentro de la misma transacción.
- Si el pedido estaba listo o con entrega autorizada, la confirmación lo pasa a completado. Si todavía estaba en preparación, permanece en esa etapa operativa; después se puede completar con la venta ya confirmada. La autorización de transporte sigue siendo independiente.
- El servidor rechaza completar sin venta confirmada. Una solicitud histórica completada sin venta puede abrir su operación una sola vez; su cierre histórico se conserva. Una operación cancelada/rechazada no se puede cobrar desde ese vínculo.
- Los borradores heredados sin dispositivo se reclaman solo al abrir explícitamente la solicitud, usando el mecanismo existente y manteniendo propietario, trazabilidad y protección del cobro. No se transfieren borradores de otros usuarios o dispositivos.

### Cambiar productos sin un formulario administrativo adicional

En la ficha, **Cambiar productos** permite buscar por nombre o nombre popular, agregar presentaciones, quitar partidas y cambiar cantidades. Un único botón persistente **Guardar productos** envía el cambio. No exige marcar el checklist regulatorio ni redactar un motivo para editar.

Las presentaciones conservadas mantienen su precio cotizado. Las nuevas usan exclusivamente el precio público del catálogo existente; si falta, quedan pendientes. El servidor ignora importes enviados por el navegador y calcula subtotales con la aritmética decimal existente.

Los cambios conservan el contenido anterior en auditoría y respetan revisión vigente y responsable asignado. Una edición toma para revisión una solicitud nueva; si modifica una composición ya aprobada, regresa a revisión e invalida el indicador de aprobación anterior. El historial anterior no se borra. Los cambios no generan ventas ni movimientos.

Una vez preparada la operación en POS, los cambios se hacen en esa venta para evitar dos carritos diferentes. No se permiten cambios de productos en solicitudes entregadas/autorizadas, canceladas o cerradas. Las restricciones automáticas de servidor no agregan pasos al formulario de edición. Las acciones administrativas quedan inertes mientras hay productos sin guardar.

### Enlace privado del cliente

La confirmación del catálogo muestra **Consultar estado de mi pedido**. En la ficha del empleado aparecen **Copiar enlace** y **Ver seguimiento**, para compartirlo por el medio elegido; no se envían mensajes automáticamente.

`/pedido/{token}` muestra referencia, estado actual y última actualización en español. Funciona sin iniciar sesión y permite actualizar la consulta. El token cifrado y autenticado por Laravel incluye propósito y vínculo con la solicitud; no se accede enumerando IDs. Manipularlo o usar otro propósito devuelve 404. No depende de que el catálogo siga habilitado.

La página no muestra nombre, teléfono, correo, dirección, geografía, empleado, notas internas, precios privados ni UUID interno. Usa `private, no-store`, `noindex,nofollow` y política de referencia `no-referrer`. El enlace funciona mientras exista la solicitud y siga vigente la clave de la aplicación; no se implementó un sistema adicional de cuentas de cliente o revocación individual.

### Guardar el carrito: desactivado por defecto en ambos sitios

**POS web:** el check **Guardar este carrito para continuar después** está disponible solo para un administrador con `settings.manage`. Cada venta nueva inicia desmarcada. Sin el check, agregar/quitar artículos no programa autoguardado; recargar no restaura un carrito común. Al activarlo se guarda y se recupera el carrito del propietario/dispositivo. Al desactivarlo se detiene el guardado y la siguiente carga no restaura ese carrito. La autorización se vuelve a comprobar en servidor y el cambio se audita.

Los registros técnicos necesarios para validar precios, abrir solicitudes y confirmar/recuperar un cobro conservan su trazabilidad. No equivalen a habilitar la recuperación automática de un carrito común. Los borradores no conservados no se ofrecen como ventas suspendidas ordinarias; las solicitudes vinculadas y recuperaciones de cobro mantienen su procedimiento operativo. Un cobro iniciado o comprobante confirmado se recupera aunque el check esté desmarcado. No se borran recibos, ventas o registros históricos para aplicar esta preferencia.

**Catálogo público:** un administrador autenticado encuentra el mismo check en **Mi carrito**. Por defecto la selección vive únicamente en memoria. Buscar, filtrar y paginar actualiza los productos dentro de la pantalla para conservar la selección sin escribirla en almacenamiento. Al recargar o salir se pierde el carrito no guardado. Activar el check guarda únicamente referencias, cantidades, nombres y precios públicos en una clave por administrador del navegador; nunca datos personales. Desactivarlo retira esa copia. Un visitante sin permiso no ve el check ni restaura carritos administrativos. Tras enviar la solicitud se limpia la copia y el check vuelve a estar apagado para el siguiente carrito. El UUID de reintento de solicitudes permanece independiente del carrito.

## Persistencia y compatibilidad

La única migración nueva es `2026_12_25_000001_add_explicit_cart_retention.php`: añade `pos_drafts.preserve_cart`, booleano con valor predeterminado falso. Se aplicó exclusivamente esa migración a la base local, tras verificar entorno y host locales y guardar metadatos previos: **3 registros antes, 3 después y 0 carritos activados por defecto**. No se aplicaron otras migraciones operativas ni cambios en precios, inventarios o comprobantes.

No hay tabla de pedidos paralela ni una segunda fuente de precios. La edición usa `public_catalog_requests`, la historia usa `inventory_audits`, el cierre reutiliza `pos_drafts`/ventas/operaciones comerciales, y el seguimiento proyecta el estado existente. El hash de la solicitud original no se sobrescribe al editar. Las autorizaciones de fotografías se conservan.

Los clientes API antiguos pueden omitir `preserve_cart`; el permiso se exige también si intentan conservar un valor verdadero ya existente. No se cambió código Flutter en esta iteración: la opción visual y la regla de restauración descritas corresponden al POS web y al catálogo público.

## Archivos principales

| Área | Archivos |
| --- | --- |
| Edición, resolución de precio público, enlace, vínculo y cierre transaccional | `app/Services/PublicCatalog/PublicCatalogService.php` |
| Estado de edición/venta, acciones, historial y aprobación invalidada | `app/Services/PublicCatalog/PublicRequestWorkspace.php` |
| Transporte y rutas | `app/Http/Controllers/API/PublicRequestController.php`, `app/Http/Controllers/Website/PublicCatalogController.php`, `routes/cashier.php`, `routes/web.php` |
| Confirmación y preferencia persistida | `app/Services/Cashier/PosDraftService.php`, `app/Services/Cashier/PosDraftPresenter.php`, migración indicada |
| Ficha y consulta del cliente | `resources/views/panel/public-requests/index.blade.php`, `resources/views/public-site/request-tracking.blade.php` |
| Interacción del pedido y entrada al POS | `resources/js/public-request-workspace.js`, `resources/js/pos-draft.js`, `resources/js/cashier-pos.js` |
| Identidad compartida de dispositivo | `resources/js/pos-device.js` |
| Check y selección pública en memoria / navegación sin recarga | `resources/views/public-site/catalog.blade.php`, `resources/js/public-catalog.js` |
| Check POS y estilos institucionales | `resources/views/panel/cashier/index.blade.php`, `resources/css/cashier-pos.css`, `resources/css/app.css`, `resources/css/public-site.css` |

## Diagramas afectados

```mermaid
flowchart LR
    Catalogo[Cliente envía solicitud] --> Solicitud[Solicitud existente]
    Solicitud --> Editar[Empleado cambia productos con un guardado]
    Editar --> Revision[Revisión requerida de la composición vigente]
    Revision --> Lista[Preparar / marcar lista]
    Lista --> Abrir[Confirmar venta en POS]
    Abrir --> Borrador[Reutilizar operación única y dispositivo]
    Borrador --> Pago[Revisar importes y forma de pago]
    Pago --> Confirmar[Confirmar venta en transacción]
    Confirmar --> Vinculo[Registrar vínculo y auditoría]
    Vinculo --> Completar[Completar si estaba lista]
    Solicitud --> Enlace[Enlace privado de seguimiento]
    Completar --> Enlace
```

```mermaid
stateDiagram-v2
    [*] --> Memoria: Check apagado
    Memoria --> Conservado: Administrador marca Guardar
    Conservado --> Memoria: Administrador desmarca
    Memoria --> RegistroOperacion: Confirmar operación o recuperar cobro
    Conservado --> RegistroOperacion: Confirmar operación
    RegistroOperacion --> Comprobante: Confirmación del servidor
    RegistroOperacion --> Recuperacion: Respuesta no confirmada
    Recuperacion --> Comprobante: Reintentar misma operación
    Comprobante --> Memoria: Nueva venta con check apagado
```

```mermaid
classDiagram
    PublicRequestController --> PublicCatalogService : productos y edición
    PublicCatalogController --> PublicCatalogService : solicitud y seguimiento
    PublicCatalogService --> PosPriceService : precio público real
    PublicCatalogService --> PosDraftService : abrir y suspender
    PosDraftService --> PublicCatalogService : venta confirmada
    PublicCatalogService --> AuditService
    PublicRequestWorkspace --> PublicCatalogService : acciones y dominio
    publicRequestWorkspaceJS --> PosDevice : misma instalación
    PosDraftJS --> PosDevice
    PublicTrackingView --> PublicCatalogService : proyección sin datos personales
```

```mermaid
flowchart LR
    Cliente --> Consultar[Consultar estado con enlace privado]
    Cliente --> Seleccionar[Seleccionar artículos en memoria]
    Empleado --> Editar[Editar pedido antes de preparar venta]
    Empleado --> Cobrar[Abrir POS y confirmar medios de pago]
    Administrador --> Conservar[Activar / desactivar guardado del carrito]
    Administrador --> Revisar[Autorizar revisión regulatoria]
    Cobrar --> Auditoria[Vínculo e historial existentes]
    Editar --> Auditoria
```

## Criterios de aceptación y verificación

- Pedido completado asociado a una operación confirmada; no se inventan cobros o modalidades. Reintentos conservan una sola venta y vínculo.
- El empleado sustituye artículos, modifica cantidades y guarda sin otro formulario administrativo; permanece la revisión por versión/propietario y la historia anterior.
- Los productos nuevos usan su precio público y los conservados mantienen su cotización; importes del navegador no sustituyen precios.
- El cliente consulta el estado sin autenticarse mediante un enlace válido; ID numérico, token alterado o propósito incorrecto no conceden acceso ni exponen datos personales.
- Ambos checks comienzan apagados; un administrador puede conservar el carrito y los visitantes no pueden activar esa funcionalidad. La recuperación de pagos continúa funcionando.
- La búsqueda pública conserva la selección en memoria con el guardado apagado y no borra contacto capturado al navegar entre carrito/datos.

**122 pruebas PHP /1,189 aserciones aprobadas** y **37 pruebas Node aprobadas**, incluyendo permisos del check, sustitución real de producto, precios, auditoría, vínculo/confirmación única, solicitud heredada, privacidad del seguimiento, no restauración por defecto y recuperación protegida de cobros.

Chrome aprobó el flujo nuevo contra HTTP, sesión/CSRF y SQLite desechable: cuatro tamaños de edición, carritos con/sin check, navegación de filtros sin persistencia, venta real desde la solicitud y seguimiento actualizado sin datos del cliente. **10 capturas**. Las regresiones completas de POS y tienda también se ejecutaron; se actualizó el escenario que espera persistencia para marcar el check explícitamente. Build, Pint, Blade, sintaxis JS y diff check aprobados. Persiste el aviso de tamaño del bundle administrativo mayor de 500 kB, sin dependencias nuevas.

[PHP](evidencia/phpunit.txt) · [Node](evidencia/node.txt) · [Build](evidencia/build.txt) · [Resultados Chrome](evidencia/resultados.json).

| Vista | Captura |
| --- | --- |
| Editar productos, escritorio | [Ver](evidencia/escritorio-editar-productos.png) |
| Editar productos, iPad vertical | [Ver](evidencia/ipad-vertical-editar-productos.png) |
| Editar productos, iPad horizontal | [Ver](evidencia/ipad-horizontal-editar-productos.png) |
| Editar productos, teléfono | [Ver](evidencia/telefono-editar-productos.png) |
| Venta abierta / confirmada | [Abierta](evidencia/telefono-venta-abierta.png), [confirmada](evidencia/telefono-venta-confirmada.png) |
| Seguimiento del cliente | [Escritorio](evidencia/escritorio-seguimiento.png), [teléfono](evidencia/telefono-seguimiento.png) |
| Guardado explícito | [POS](evidencia/pos-guardado-explicito.png), [catálogo](evidencia/catalogo-guardado-explicito.png) |

Se revisaron visualmente edición de escritorio, recuperación explícita del POS y seguimiento móvil. Los registros y capturas son sintéticos. No se certifica Safari/dispositivo físico o lector de pantalla. Las pruebas de conflicto no certifican contención simultánea MySQL. El precio de entrega y autorización de transporte conservan su procedimiento independiente; no se añadió un cargo automático de envío. La corrección de texto histórico señalada en la iteración anterior sigue pendiente de cotejo. No hubo despliegue productivo ni envío de mensajes externos.

Prueba de navegador nueva: `tests/Browser/public-request-followup.test.mjs`. Requiere los fixtures aislados de POS y solicitudes, y el servidor loopback documentado en la [iteración anterior](../M01-solicitudes-ux/README.md). Las pruebas PHP nuevas están en `PublicCatalogRequestTest` y `PosDraftTest`; las pruebas Node de guardado en `pos-draft.test.mjs`.
