# CAT-09–15 — Creación y edición de productos

## 1. Estado y alcance

**EN_VALIDACION**, 2026-12-06. Implementado en Laravel/Blade/Alpine sobre el sistema de diseño institucional. No cambia la captura compacta del POS ni sustituye sus permisos. Las tareas nuevas están implementadas y probadas automáticamente; M02 global permanece PARCIAL por sus pendientes previos de equivalencias y remediación ambigua.

| Tarea | Resultado |
| --- | --- |
| CAT-09 | Wizard de cuatro pasos, avance/retroceso, validación por sección y progreso. |
| CAT-10 | Página de edición con ocho secciones, lateral de escritorio y pestañas móviles. |
| CAT-11 | Presentaciones dinámicas, matriz por tipo real, familias múltiples, chips y switches compartidos. |
| CAT-12 | Borradores privados recuperables, conflictos de revisión, solicitudes congeladas y protección de salida. |
| CAT-13 | Atributos por tipo explícitamente configurado y conservación de atributos heredados. |
| CAT-14 | Fotografía, historial de cambios, estado e indicación de cambios; acciones persistentes. |
| CAT-15 | Alta POS independiente; regresiones y controles de catálogo, stock, precio y autorización conservados. |

## 2. Auditoría de dominio y compatibilidad

| Superficie existente | Decisión implementada |
| --- | --- |
| `Product.name`, `catalog_name`, `catalog_parent_id`, referencias físicas hijas | El nombre comercial agrupado conserva `catalog_name`. Se utiliza la identidad principal y referencias físicas existentes; no se fusionan IDs ni se reescribe historia. |
| `products.sku`, presentaciones, referencias CSV | La referencia inicial coincide con la primera presentación. En edición se cambia desde Presentaciones, usando su servicio y validación de unicidad. |
| `product_presentations` y `inventory_product_id` | `ProductPresentationCatalog` sigue siendo la fuente de presentaciones. La primera reutiliza el stock principal y las adicionales usan el modelo físico independiente vigente. No se borran presentaciones con historia; se desactivan. |
| Precio base y campos históricos por volumen | Se conservan, rotulados por separado. No se calcula un precio por equivalencia física ni se sustituye un precio por tipo con un precio base. |
| `price_list_items.client_type_id/product_presentetion_id` | La matriz por presentación/tipo es única y común a puestos. Se reutilizan `PresentationPriceMatrix`, `PosPriceService` y los tipos reales; la grafía heredada de la columna no se renombra. |
| `category_id`, familias, alias y palabras clave | Categoría y familias tienen responsabilidades distintas. Pivote muchos-a-muchos y `ProductSearchCatalog` existentes siguen vigentes. No se duplican catálogos ni se crean productos por alias. |
| `shape`, `duration`, `shots` y `product_attribute_values` | Los tres atributos integrados conservan sus columnas y validadores. Las definiciones dinámicas continúan en sus tablas. El editor presenta una sola vez cada atributo, sin migrar valores heredados. |
| Aplicabilidad de atributos sin relación por tipo | Pivote nuevo `product_attribute_roles`: una definición sin restricciones se aplica a todos; una asignación explícita limita tipos. Configuración protegida con `rules.manage`; no se adivinan tipos por nombre ni se precargan ejemplos. |
| Inventario operativo, legado `productables`, reservas, consignaciones | Sin edición de cantidades desde el formulario. Las políticas del artículo se guardan por su servicio y los conteos/movimientos por Inventario. Los controles físicos de la sección principal corresponden a su referencia física; cada presentación conserva sus controles. |
| Rutas HTML antiguas | Las rutas de crear/editar muestran la nueva página. POST/PUT antiguos delegan en `ProductCatalogService` con autorización y campos compatibles. DELETE desactiva lógicamente; conserva referencias. |
| Fotografías temporales | Servicio de medios existente y relación de borrador protegen imágenes guardadas en trabajo pendiente frente a la limpieza de huérfanos. |

No se elimina ninguna columna. Las migraciones de este incremento son aditivas; no clasifican, renombran ni activan productos históricos.

## 3. Creación desde el catálogo

Ruta: `/settings/products/create`, desde **Nuevo artículo**.

1. **Información general:** nombre, tipo real de artículo, unidad, referencia, calibre, descripción y fotografía.
2. **Presentaciones y precios:** altas dinámicas identificadas, códigos, precio base, costo y precios por tipo real. Los espacios vacíos conservan precios pendientes.
3. **Clasificación y búsqueda:** categoría, grupo de venta, familias con búsqueda y selección múltiple, efectos/colores, alias y palabras clave como chips.
4. **Inventario y configuración:** controles de la referencia, mínimo, empaques y opciones avanzadas colapsables; atributos y estado.

Anterior conserva la captura. Siguiente valida la sección y guarda un borrador. **Guardar borrador** admite una captura vacía. Los textos de alias aún sin convertir en chip se incluyen al guardar. El borrador no aparece en POS, búsqueda ni stock. **Crear producto** exige identidad válida, al menos una presentación y las validaciones de dominio. Por defecto la creación administrativa está inactiva; la activación se elige explícitamente y no elimina controles documentales, legales o de identificación.

## 4. Edición por secciones

Ruta: `/settings/products/{id}/edit`; una referencia física hija redirige al principal. Navegación directa a Información general, Presentaciones, Precios, Clasificación, Alias y búsqueda, Inventario, Configuración avanzada e Historial. También admite `?section=...`.

El encabezado muestra nombre, fotografía y estado publicado, con cambios pendientes separados. **Guardar sección** afecta solo esa sección; conserva los cambios locales de otras y sus versiones originales. La barra de acciones permanece accesible al desplazarse. Los conflictos no sobrescriben cambios ajenos: se conserva la captura y puede guardarse como borrador antes de recuperar la versión publicada. El historial ofrece actor, fecha, campo, valor anterior y posterior. Cuando el registro histórico no contiene un valor previo se muestra **No registrado**, sin inferirlo.

Los registros existentes no se activan por editar un código o presentación. Se corrigió la reactivación implícita de `is_sellable` al editar una presentación: conserva su control existente salvo cambio explícito autorizado.

## 5. Arquitectura, contratos y persistencia

`ProductAuthoringController` adapta HTTP. `ProductAuthoringService` coordina servicios existentes y calcula versiones por sección. `ProductCatalogService.validatePayload` es el validador compartido con guardado; los chequeos de stock, custodia, identificación y autorización permanecen en el dominio.

| Ruta relativa a `/api/products` o `/inventory/operations/products` | Función |
| --- | --- |
| GET `/authoring/context` | Catálogos reales y capacidades del actor. |
| GET `/authoring/{id}` | Secciones, versiones y vista previa autorizada. |
| PUT `/authoring/{id}/{section}` | `request_id`, `expected_version`, `data`; transacción e idempotencia. |
| POST `/authoring/validate/{section}` | Validación por sección antes del avance. |
| GET `/authoring/drafts?product_id=...` | Borradores abiertos exclusivamente del propietario. |
| GET/PUT `/authoring/drafts/{uuid}` | Recuperación/guardado con revisión y UUID de solicitud. |
| POST `/authoring/drafts/{uuid}/publish` | Publicación atómica, sin duplicación de producto, presentaciones ni precios. |
| GET `/authoring/{id}/history` | Historial paginado de producto y presentaciones. |
| POST `/authoring/media` | Imagen validada por el servicio de medios existente. |
| PUT `/attribute-applicability/{definition}` | Tipos reales aplicables, con `rules.manage`. |

`product_authoring_drafts` conserva propietario, producto opcional, estado, revisión, paso y copia de trabajo cifrada. La respuesta idempotente del borrador también se cifra en su caché. Sus datos son preparación temporal, nunca una fuente operativa paralela. Una publicación escribe las tablas canónicas mediante sus servicios dentro de `InventoryTransaction` y marca el borrador publicado en la misma transacción. Una edición aplica únicamente la sección elegida. La copia de edición conserva versiones/base originales para detectar conflictos después de recuperarla.

`product_authoring_media` relaciona borrador y medio existente para proteger archivos; no duplica imágenes. Las fotos recuperadas renuevan su enlace firmado. La consulta y todas las mutaciones revalidan permisos en servidor; ocultar un switch no concede autorización. Desactivar revisión documental o cambiar un tipo regulado conserva `inventory.capture.regulated`. Los precios incompletos se resuelven por el flujo autorizado de M01.

## 6. Diagramas de flujo

```mermaid
flowchart TD
    A[Catalogo] --> B{Accion}
    B -->|Nuevo| C[Wizard de cuatro pasos]
    C --> D[Validar seccion y conservar captura]
    D --> E[Guardar borrador privado incompleto]
    D --> F[Publicar con identidad y controles validos]
    F --> G[Transaccion sobre servicios canonicos]
    G --> H[Pagina de edicion por secciones]
    B -->|Editar| H
    H --> I[Elegir cualquier seccion]
    I --> J{Version vigente}
    J -->|Si| K[Guardar solo esa seccion]
    J -->|No| L[Conservar cambios y revisar conflicto]
    B -->|Alta POS| M[Captura compacta independiente]
    M --> O[Continuar en el POS compacto]
```

## 7. Diagrama de clases

```mermaid
classDiagram
    ProductAuthoringController --> ProductAuthoringService
    ProductAuthoringService --> ProductCatalogService
    ProductAuthoringService --> ProductPresentationCatalog
    ProductAuthoringService --> PresentationPriceMatrix
    ProductAuthoringService --> ProductSearchCatalog
    ProductAuthoringService --> IdempotencyService
    ProductAuthoringService --> InventoryTransaction
    ProductAuthoringService --> AdminMediaService
    PresentationPriceMatrix --> PosPriceService
    PosCatalogCaptureService --> ProductPresentationCatalog
    PosCatalogCaptureService --> ProductCatalogService
```

Las relaciones persistidas se describen en la sección 5. Los componentes Blade `product-field`/`product-switch` y las secciones parciales se comparten entre wizard y edición. `product-authoring.js` coordina estado, navegación, borradores, guardado por sección, foco y solicitudes congeladas; no calcula stock ni determina autorizaciones.

## 8. Casos de uso

```mermaid
flowchart LR
    A[Administrador de catalogo] --> B[Crear por pasos]
    A --> C[Guardar o recuperar borrador incompleto]
    A --> D[Editar cualquier seccion]
    A --> E[Agregar o desactivar presentaciones]
    A --> F[Asignar familias alias y palabras clave]
    A --> G[Consultar cambios]
    P[Permiso de precios] --> H[Editar matriz real por presentacion y tipo]
    R[Permiso regulado] --> I[Modificar controles documentales autorizados]
    Q[Permiso de reglas] --> J[Configurar atributos aplicables a tipos]
    V[Vendedor autorizado] --> K[Alta POS compacta]
```

## 9. Criterios de aceptación y pruebas

- Borrador vacío recuperable sin crear producto, precio ni movimiento; propietario y revisión verificados.
- Cuatro pasos con retroceso conservan datos, precios y chips; indicador de progreso accesible.
- Primera presentación reutiliza el stock principal; adicionales usan referencias vigentes sin duplicar el producto comercial.
- Publicación repetida devuelve el mismo producto. Un precio/tipo inválido revierte toda la publicación y conserva el borrador.
- Edición permite ocho accesos directos; guardar uno no borra cambios pendientes de otro ni actualiza silenciosamente su versión obsoleta.
- Conflicto, validación y fallo de red conservan captura; un reintento incierto utiliza el mismo cuerpo y UUID.
- Tipos de cliente/familias/roles provienen de la base. Matriz de precios mantiene autorización, comparación de valores y precisión existentes, incluso en preparación de productos inactivos.
- Cambiar una presentación no reactiva su disponibilidad de venta. No se permite editar presentaciones de otro producto ni retirar controles documentales sin permiso.
- Fotografías de borradores sobreviven a la limpieza; no se borra historia ni se editan cantidades físicas desde autoría.
- Móvil/escritorio y texto al 200% conservan controles; errores anunciados, foco, etiquetas y guardado persistente comprobados con el alcance de la evidencia.

Resultados y comandos ejecutados en [evidencia de autoría](../../evidencia/M02-autoria-productos.json). PHP incluye las regresiones existentes de catálogo, CSV, importación, inventario, POS, precios y autorizaciones. Chrome usa Blade realmente compilado con SQLite aislado y APIs simuladas; no representa una compra/venta real.

## 10. Despliegue y límites

Aplicar las migraciones aditivas 2026_12_19 y 2026_12_20 antes del código de autoría. En MySQL local se aplicaron con respaldo cifrado verificado y comparación de filas originales: 323 productos conservados, sin productos de prueba ni modificaciones de stock. La comprobación posterior fue solo lectura con catálogos reales.

Sin despliegue a producción ni cambios de dependencias. No se certifican impresora, lector de pantalla humano, iPad físico ni concurrencia MySQL mediante SQLite/Chrome. Las equivalencias de empaque, controles especiales y remediación ambigua mantienen los procedimientos del plan. La experiencia nativa Flutter no se rediseña en este incremento web; sus servicios y contratos existentes se conservan. El alta rápida del POS no incorpora formularios administrativos ni borradores del wizard.

## Matriz editable compartida (CAT-22–25)

La sección de precios y la matriz general presentan tipos reales por filas y presentaciones por columnas; en teléfono comparten la captura mediante selector de presentación. [Interacción, auditoría, arquitectura, diagramas, aceptación y pruebas](CAT-22-matriz-editable.md). Estado EN_VALIDACION, sin migraciones ni cambios de tipos o importes históricos.

## Corrección de selección de familias con Enter · 2026-12-06

El campo de familias filtra registros existentes; no crea nombres al escribirlos. Enter y el botón **Agregar familia** agregan una coincidencia exacta o única, ignorando diferencias de mayúsculas y acentos solo para buscar. Repetir Enter no quita ni duplica una familia. Varias coincidencias requieren selección explícita; un nombre inexistente muestra cómo crear una familia mediante **Familias → Crear familia → Guardar familia** en el catálogo. Después se vuelve a abrir la ficha para cargar el catálogo actualizado, se selecciona la familia y se pulsa **Guardar sección**. Antes de salir de una ficha con cambios, guardarlos o conservar un borrador.

Se mantienen casillas, chips y guardado de clasificación con los servicios y permisos existentes. No hay creación automática, reactivación de familias ni escritura en base de datos desde el buscador. Un mensaje con `role=status` confirma la selección; el campo referencia instrucciones accesibles. Se conserva el flujo de clasificación del diagrama existente; solo se añade la interacción de teclado antes del mismo guardado.

Validación: 48 pruebas Node aprobadas, build aprobado y fixture Chrome de edición en 1440×1000 y 390×844 con 17 aserciones por escenario, incluyendo Enter, repetición y persistencia mediante el contrato de sección con API simulada. [Evidencia de la corrección](../../evidencia/M02-familias-teclado.json). Estado EN_VALIDACION; sin cambios de esquema, permisos ni datos locales del negocio.

## Corrección de fotografía en edición (2026-12-07)

El endpoint de medios conserva su contrato `{id, url}` en el nivel superior, mientras las demás respuestas de autoría usan `{data: ...}`. La ficha interpretaba la subida con el segundo contrato: el archivo quedaba almacenado, pero fallaba al leer `url`, sin mostrar ni asociar la foto. El cliente ahora solicita explícitamente la respuesta directa solo al subir medios y verifica que incluya una URL antes de modificar la fotografía actual. No cambian el endpoint, permisos, almacenamiento privado, firmas ni límites. El selector ofrece los formatos ya admitidos por el servidor: JPG, PNG y WebP, hasta 10 MB.

Después de seleccionar el archivo, **Guardar sección** en Información general aplica la fotografía al producto. Ante un error o respuesta incompleta se conserva la foto previa y se permite reintentar. Prueba Node reproduce el fallo con la respuesta real sin envolver y comprueba el manejo de errores; prueba PHP sube un PNG, lo asocia a un producto existente y verifica su consulta posterior. Se extiende el fixture Chrome para recorrer selección mediante input de archivo y guardado de sección en escritorio/teléfono. Sin migraciones ni escrituras en datos de negocio locales.

Validación de la corrección: 13 pruebas PHP / 99 aserciones de autoría, 60 pruebas Node y build aprobados. Chrome con API simulada: 20 aserciones por escenario de edición en 1280×800 y 390×844, incluyendo el evento del selector de archivos, vista previa capturada, guardado y layout con texto ampliado. La asociación y consulta posterior reales se verifican en SQLite mediante PHPUnit; no se afirma prueba en dispositivos físicos.

## Presentación única y precios adaptativos (2026-12-07)

La edición y el wizard reutilizan las mismas filas para vista individual o múltiples. Una presentación muestra la tabla sencilla de precios; varias mantienen la matriz. Los productos sin referencias disponen de preparación explícita sin crear precios ni existencias. [Auditoría, estrategia reversible, arquitectura, diagramas y criterios CAT-40–43](CAT-40-presentacion-unica.md). EN_VALIDACION; no se aplica regularización masiva ni se infieren equivalencias.
