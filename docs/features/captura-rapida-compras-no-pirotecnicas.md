# Captura rápida de compras no pirotécnicas

> Actualización del flujo de recepción: al confirmar una compra desde captura rápida se registra la recepción completa y se ingresa el inventario en la ubicación destino obligatoria. Guardar un borrador no mueve existencias. Las descripciones de recepción independiente de esta implementación inicial quedan sustituidas por [Registro de compra con entrada de inventario](registro-compras-con-entrada-inventario.md).

Implementación local, 28 de diciembre de 2026. Alcance confirmado por el usuario: exclusivamente productos no pirotécnicos. Sin commits, despliegues ni migraciones sobre la base operativa durante esta implementación.

## Auditoría y decisión

El recorrido actual utiliza `PurchaseController` → `InventoryPanelView` → `purchaseWorkspace` → `OperationalInventoryController` → `PurchaseReceiptService`. El registro administrativo ya se separa de la recepción con `administrative_only`; el parser PDF existente requiere texto seleccionable y cantidades/importes completos. Se conservan ambos flujos.

Se reutilizan el servicio de compras/recepciones, `Fixed`, `createLiveSearch`, almacenamiento privado `local`, autorización y auditoría existentes. El cliente `StructuredCaptureClient` ya admite evidencias visuales; se reutiliza para la fase 3 sin añadir proveedor, SDK ni dependencia.

La captura incompleta necesita un estado propio, pues el servicio actual exige cantidad, costo e impuestos válidos para crear la compra. Los borradores POS y de inventario inteligente pertenecen a otros dominios y no representan sus costos/documentos. Se añade una tabla de borradores específica, sin duplicar compras, recepciones ni sus movimientos.

## Acceso y clasificación explícita

**Inventario → Compras → Captura rápida no pirotécnica** (`/panel/purchases/quick-capture`). También hay acceso desde Nueva compra. El formulario anterior y las compras históricas se conservan.

La rama eliminó la migración de `products.is_decoration` antes de este trabajo. No se recrea ni se consulta esa columna. Una oferta no regulada no equivale por sí sola a un producto no pirotécnico; no se deduce elegibilidad por categoría, nombre, alias o ausencia de datos técnicos.

Para participar, el producto raíz necesita una autorización administrativa existente en `public_catalog_entries` que cumpla simultáneamente:

- `non_regulated_offering=true`.
- `approved_by` registrado y `authorization_reference` con prefijo **`NO_PIROTECNICO:`**, seguido del motivo/referencia de revisión. Es una declaración explícita del administrador sobre el producto; no una etiqueta inferida por el buscador.
- Producto raíz activo y sin archivar; presentación y referencia física activas.
- Raíz y referencia física sin revisión documental, calibre ni disparos.

La autorización se gestiona mediante los mecanismos existentes de revisión del catálogo y sus permisos, también reutilizados en el alta dentro de la captura rápida. No se modifica masivamente ninguna clasificación ni se obliga a publicar: una autorización en borrador puede servir manteniendo la publicación desactivada. Los fixtures hacen esta declaración únicamente sobre materiales sintéticos.

La restricción se aplica en búsquedas, resolución por lotes, guardado del borrador y nuevamente bajo bloqueo antes de confirmar. Cambiar la clasificación invalida la confirmación, aunque el navegador conserve una selección anterior. Los métodos de pago y otros validadores no se reutilizan como prueba de elegibilidad.

## Fase 1: teclado y edición

- Búsqueda remota por nombre, alias, SKU, código de barras y presentación; máximo 20 coincidencias. La nueva página carga ubicaciones autorizadas, no el catálogo entero ni precios del POS.
- Flechas y Enter seleccionan. Escape cierra. Tab/Shift+Tab conservan navegación nativa.
- Seleccionar enfoca cantidad; Enter en cantidad enfoca costo. Enter en costo o importe válido agrega/enfoca el siguiente renglón; un renglón vacío existente se reutiliza.
- Selección automática del contenido numérico al recibir foco. Sigue disponible Agregar concepto.
- Tabla con cabecera fija y edición directa; tarjetas por renglón en móvil. La recepción no es una columna de captura.
- No se fusionan renglones repetidos; se conserva descripción original, referencia física, presentación y costo individual.
- La cantidad corresponde a la referencia física independiente elegida. La equivalencia se muestra como información; no se multiplica ni se convierte stock automáticamente.

## Fase 2: borradores y pegado

Los borradores se cifran en servidor, se separan por usuario y organización configurada y tienen revisión optimista. Hay una copia local de recuperación con espacio de nombres por usuario/organización; no contiene credenciales. Los datos capturados durante una petición de guardado se conservan y se guardan después sobre la revisión siguiente. El guardado automático no deshabilita la escritura.

Una respuesta perdida conserva el UUID y payload de la misma operación. Los conflictos exigen consultar y elegir una versión; la captura no se sobrescribe automáticamente. El listado de borradores se carga en páginas de 20.

`Pegar datos` acepta TSV, CSV o punto y coma, encabezados explícitos, comillas y hasta 200 conceptos. Encabezados: Descripción/Producto/Material, Presentación, Cantidad, Costo/Costo unitario, Importe. Los números no llevan separadores de miles; se admite coma decimal en TSV/punto y coma. Un encabezado o número ambiguo produce un error, no una adivinación.

La coincidencia por lote usa consulta acotada de referencias y una consulta de alias. Coincidencias múltiples requieren elección; cada renglón necesita revisión expresa antes de incorporarse. Incorporar modifica solo el borrador.

## Fase 3: original y visión

Se admite JPEG, PNG, WebP o PDF hasta 10 MB; las imágenes tienen límites de dimensiones/píxeles. Un original por borrador, almacenado privadamente y conservado tras registrar la compra. El detalle de la compra ofrece Consultar original de captura rápida. El original de un borrador solo es visible a su dueño; tras registrar la compra, su consulta requiere el permiso existente `purchases.view` dentro de la organización del servidor.

La extracción utiliza el cliente de visión existente con esquema cerrado, límites de campos y entradas tratadas como datos no confiables. Proveedor, fecha, cantidades y costos ausentes siguen siendo `null`; no se usan valores inferidos como hechos. Se preservan descripción, cantidad, presentación, costo e importe por línea. Una reserva temporal evita procesamientos simultáneos del mismo original; el resultado se conserva cifrado para reintentos. No se mantiene una transacción abierta durante la llamada externa.

Se compara original y propuesta en la misma vista. Los estados son Identificado, Requiere revisión y Sin coincidencia. Ninguna presentación ambigua se selecciona automáticamente; los indicadores de incertidumbre de la extracción obligan a revisar. Los mensajes de error no exponen cuerpos ni secretos del proveedor.

La visión está **deshabilitada por defecto**. Para habilitarla se necesita `PURCHASE_CAPTURE_VISION_ENABLED=true` y la configuración existente `INVENTORY_AI_API_KEY` / `INVENTORY_AI_MODEL`. La interfaz informa del envío al servicio configurado antes de solicitar extracción. No se contactó a proveedores reales en las pruebas. Con visión deshabilitada se puede adjuntar el original y capturar manualmente o pegar información.

## Importes, confirmación e inventario

Subtotal conocido, cantidad de renglones pendientes y total incompleto se muestran por separado. Ausente y cero son distintos. Si solo se conoce importe y cantidad, se propone/deriva costo unitario únicamente cuando el redondeo existente a dos decimales reproduce exactamente ese importe; si no, se exige revisión. No se distribuyen diferencias silenciosamente.

La confirmación revalida en servidor, bajo bloqueo del borrador, permisos, revisión, clasificación y referencias. Reutiliza `PurchaseReceiptService::create` con `administrative_only=true` y `status=ordered`. No confirma recepción, pago, impuestos ausentes ni costos del catálogo. Se conservan las reglas financieras del servicio existente. No se guardan compras incompletas: se recuperan como borrador.

`purchase_id` en el borrador y una restricción única de original confirmado por organización evitan dos compras por reintento o por el mismo archivo en borradores distintos. La recepción sigue usando el procedimiento y permisos actuales, con cantidades verificadas físicamente.

## Migración, contratos y compatibilidad

Migración: `2027_01_14_000001_create_purchase_capture_drafts.php`.

- Añade `purchase_capture_drafts` con contenido cifrado, revisión, autor, organización, original, extracción y vínculo único a compra.
- Añade `presentation_id` y `presentation_label` nullable a `operational_purchase_items`. Las filas existentes no se alteran ni se convierten.
- El rollback elimina las nuevas evidencias/metadatos; respaldarlos antes de considerar una reversión real. La reversión de aplicación debe conservar las tablas si ya hay documentos relacionados.
- La configuración `PURCHASE_CAPTURE_ORGANIZATION` es una clave del despliegue, no un campo del navegador; valor predeterminado `san-rafael`. El sistema actual no representa un tenant por compra: no se afirma una migración multiempresa del resto del inventario.

Endpoints bajo `/inventory/operations/purchase-capture` y su alias API del inventario:

| Método/ruta | Función |
| --- | --- |
| GET `catalog?q=...`, POST `catalog/match` | Búsqueda y resolución no pirotécnica |
| GET `suppliers?q=...` | Nombres existentes, sin crear proveedores |
| GET `drafts?before={uuid}` | Borradores propios paginados |
| GET/PUT `drafts/{uuid}` | Recuperación/guardado con revisión y operación UUID |
| POST `drafts/{uuid}/attach`, `/extract` | Original privado y propuesta de lectura |
| POST `drafts/{uuid}/confirm` | Registro administrativo idempotente |
| GET `drafts/{uuid}/document` | Original del borrador propio |
| GET `purchases/{id}/document` | Original asociado a compra autorizada |

## Verificación y pendientes

Las pruebas usan exclusivamente `DB_CONNECTION=sqlite DB_DATABASE=:memory:` y fixtures nuevos bajo `/private/tmp/psr-collaboration-...sqlite`. No se aplicó la migración sobre datos operativos.

Se prueban límites de elegibilidad y permisos, aislamiento usuario/organización, coincidencias ambiguas, costo ausente/cero, derivación de importes, borradores, conflictos, idempotencia, archivo privado, duplicados de original y fallo/concurrencia del proveedor. La visión se simula en la frontera del cliente existente. La regresión incluye el módulo previo de compras y PDF.

Pendientes antes de habilitar en otro entorno: ensayo de DDL/locks y concurrencia real en MySQL/MariaDB; respaldo; declaración administrativa de los productos elegibles; política de conservación/limpieza de borradores y copias locales en dispositivos compartidos; configurar y validar visión con un documento no pirotécnico autorizado; dispositivos físicos y medición humana con un documento representativo. No se borran automáticamente documentos ni borradores de negocio.

Estándares aplicados: TejuinoLabs core (seguridad, concurrencia, accesibilidad, errores, documentación), Laravel datos/UI/pruebas y workflow NEW_FEATURE; skill `laravel-expert`.

## Alta de productos sin salir de la captura

Al buscar un concepto sin seleccionar una coincidencia, **Crear producto** abre un formulario en la misma pantalla con el nombre precargado. También está disponible en la revisión de pegado y extracción. Permite indicar nombre, tipo, presentación, unidad y SKU opcional (se genera si está vacío), motivo y confirmación explícita de clasificación no pirotécnica. Guarda y selecciona la nueva presentación sin modificar cantidad, costo, importe ni descripción original. En previsualización sigue siendo necesaria la revisión expresa antes de incorporar.

`POST /inventory/operations/purchase-capture/catalog` requiere acceso a captura y los permisos existentes `products.manage`, `settings.manage` e `inventory.capture.regulated`. Se reutilizan los servicios de catálogo, presentaciones y autorización administrativa en una transacción idempotente (`request_id` UUID). Los reintentos de una respuesta perdida usan el mismo payload. Una validación rechazada conserva el formulario para corregirlo. El alta no crea compras ni movimientos de inventario, y conserva la publicación pública desactivada. Los usuarios sin estos permisos reciben una indicación para solicitar el alta.
