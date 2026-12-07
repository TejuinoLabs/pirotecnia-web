# CAT-39 / POS-25 · Precios existentes y Público predeterminado

2026-12-07 · EN_VALIDACION (implementado, pruebas automáticas aprobadas; aceptación administrativa y dispositivos físicos pendientes). Alcance: Laravel, POS web y consumo del predeterminado en Flutter. Sin migraciones ni asignación automática en la base real.

## Uso

En **Catálogo → Presentaciones y precios**, abrir **Vincular precios existentes a un tipo de cliente**, antes de las matrices. Elegir un tipo registrado, por ejemplo **Público**, y pulsar **Revisar precios sin vincular**. Se muestran producto, presentación, SKU e importe original. La búsqueda de producto/SKU superior también limita esta revisión.

Seleccionar las filas deseadas y pulsar el único **Guardar cambios** de la pantalla. Solo se copian precios positivos de presentaciones y productos activos a combinaciones que no tienen precio para ese tipo. Un precio existente, incluso cero, nunca se reemplaza mediante esta herramienta. Los originales y las ventas anteriores se conservan. La nueva combinación se guarda en la misma tabla y mediante el mismo servicio utilizado por la matriz; los cambios posteriores se administran en la matriz/ficha de precios, sin sincronización automática desde el precio heredado.

Cada revisión prepara hasta 200 precios y muestra el total pendiente. Para un catálogo mayor, repetir la revisión después de guardar; las combinaciones recién configuradas ya no aparecen. Puede desmarcarse una fila, seleccionar la página completa o descartar la revisión sin escribir. Una respuesta incierta congela el mismo UUID/contenido hasta recuperar el resultado; no genera asignaciones duplicadas. La navegación protege cambios y revisiones sin guardar. Los artículos que no tienen presentación se completan desde su ficha, sin inferir equivalencias ni crear otra identidad de producto.

Al iniciar una venta nueva el POS selecciona el tipo público existente. No se cambia el tipo elegido explícitamente, el de un cliente registrado, un carrito recuperado ni un cobro pendiente. Nueva venta vuelve a Público. Web y Flutter usan el valor enviado por Laravel; Flutter no contiene un ID o lista de nombres alterna.

## Auditoría local de solo lectura

En esta revisión se observaron cinco tipos reales: IDs 1 Mayorista, 2 Mayorista Crédito, 3 Medio Mayorista, 4 Público y 5 Organizador, todos con lista aún nula. Había 203 presentaciones con precio positivo, 204 productos con precio de venta positivo y **cero filas en `price_list_items`**, tanto con tipo como sin él. Por ello el origen a revisar es **`product_presentations.price`**, utilizado por el catálogo heredado, no una supuesta lista anónima existente. Las cantidades son una observación de esta fecha, nunca constantes de implementación.

Se conservan los tipos, IDs y modalidades comerciales. No se crea un tipo “Público general” adicional ni se asignan todos los precios al ID 4 en código. `PosPriceService` consulta los registros y reconoce de forma exacta, normalizando acentos/mayúsculas/espacios, Público, Público general o Público en general. Solo adopta un resultado único; si falta o es ambiguo, conserva la selección manual requerida en vez de elegir otro precio por azar.

## Implementación y seguridad

- `PresentationPriceMatrix::legacyPreview`: revisión paginada por lotes de hasta 200 con filtros de identidad/actividad, existencia de precio positivo y exclusión de combinaciones configuradas; no escribe.
- `POST products/price-matrix/legacy-preview`, tanto en API como bajo `/inventory/operations`: acción del controlador actual, con la frontera y capacidades actuales (`platform.admin`, `products.manage`, `prices.view`). No hay otro módulo de precios.
- `PresentationPriceMatrix::save`: el PUT existente recibe las filas seleccionadas con `legacy_price` como instantánea de revisión. Bajo los bloqueos y transacción idempotente existentes, revalida precio original, actividad y ausencia del destino. Cualquier cambio rechaza el lote completo. `PosPriceService::saveMissing` conserva la creación/validación de lista y el almacenamiento monetario en centavos. Los importes originales en unidades monetarias se convierten mediante `Fixed`; no se multiplican arbitrariamente valores históricos.
- Auditoría `presentation_type_price_updated` registra `source=legacy_presentation_price` al copiar; un guardado normal conserva `source=matrix`. El UUID y permiso se vuelven a comprobar antes de cualquier efecto.
- `PosPriceService::context` publica `default_client_type_id` y `selected_client_type_id`, y cotiza con el tipo seleccionado. No hay fallback silencioso del precio heredado cuando falta un precio del tipo.
- `PosDraftService::open` aplica el predeterminado solo al crear; el borrador existente se recupera intacto. POS web y Flutter adoptan el valor únicamente sin tipo, cliente, partidas o confirmación pendiente; Nueva venta usa el predeterminado conocido.
- Se mantienen intactos importación CSV, edición normal de la matriz, permisos, listas existentes, inventario, costos, comprobantes e instantáneas históricas. No hay índices, tablas ni permisos nuevos. No se realizaron operaciones comerciales en MySQL local.

## Criterios y evidencia

- [x] Revisión sin escrituras, precios exactos y destino real; origen heredado intacto tras copiar.
- [x] Unicidad, repetición idempotente y exclusión de combinaciones existentes.
- [x] Precio original cambiado rechaza todo el lote y revierte incluso la lista creada durante él.
- [x] Permiso revocado y tipo inexistente rechazados; cero no se convierte en precio positivo.
- [x] Revisión de 201 presentaciones entrega 200 y luego una restante tras guardar.
- [x] Predeterminado con ID de prueba 73, contexto cotizado con ese tipo, borrador nuevo y tipo recuperado conservado; ausencia/ambigüedad sin asignación inventada.
- [x] Web/Flutter preservan elección y recuperación; Nueva venta usa el valor del servidor.
- [x] Suite PHP: **484 pruebas / 4981 aserciones**; Node: **53 pruebas**; Flutter POS: **90 pruebas**, análisis de los tres archivos afectados sin incidencias; build y Pint aprobados.
- [x] Chrome con Blade real/API simulada: **34 aserciones** de matriz, CSV y vinculación por viewport (1280×800 y 390×844), Tab y cambio de orientación; POS web **30 aserciones** y rotación, incluida selección inicial pública.
- [ ] Aceptación humana, Safari/iPad físico y operación administrativa real. La vinculación masiva real queda a elección del administrador en la herramienta.

Reproducir web: `php tests/Browser/render-price-matrix.php`, `node tests/Browser/run-inventory-constraints.mjs price-matrix.html 1280x800 /private/tmp/precios.png price-grid-orientation`; añadir `?legacy-review=1` para dejar visible una revisión simulada y capturarla sin el modo de orientación. Flutter: `flutter test test/features/pos` y `flutter analyze lib/features/pos/pos_model.dart lib/features/pos/pos_draft_sync.dart test/features/pos/pos_draft_test.dart`.

[Captura de revisión en escritorio](../../evidencia/M02-vincular-precios/escritorio.png) · [Teléfono](../../evidencia/M02-vincular-precios/telefono.png).

## Flujo

```mermaid
flowchart TD
    Catalogo[Presentaciones y precios] --> Tipo[Elegir tipo real]
    Tipo --> Revisar[Revisar hasta 200 precios originales positivos]
    Revisar --> Seleccion[Seleccionar filas; revisión sin escrituras]
    Seleccion --> Guardar[Guardar cambios con UUID y precio original esperado]
    Guardar --> Validar{Permiso, origen vigente y destino vacío}
    Validar -->|No| Rechazar[Rechazar todo el lote; conservar revisión]
    Validar -->|Sí| Copiar[Guardar combinación canónica y auditoría]
    Copiar --> Restantes[Revisar restantes o consultar matriz]
    InicioPOS[Nueva venta] --> Publico[Resolver tipo público único existente]
    Publico --> Contexto[Cotizar contexto y seleccionar en web/Flutter]
    Recuperar[Recuperar borrador] --> Conservar[Conservar tipo y datos guardados]
```

## Clases

```mermaid
classDiagram
    PresentationPriceMatrixController --> PresentationPriceMatrix
    PresentationPriceMatrix : legacyPreview(User, input)
    PresentationPriceMatrix : save(User, input)
    PresentationPriceMatrix --> IdempotencyService
    PresentationPriceMatrix --> PosPriceService
    PosPriceService : defaultClientTypeId(types)
    PosPriceService : context(context, type)
    PosPriceService : saveMissing(product, type, input)
    PresentationPriceMatrix --> AuditService
    PosDraftService --> PosPriceService
    PosModel --> PosDraftSync
    PosModel --> CashierController : contexto API
    CashierController --> PosPriceService
```

## Casos de uso

```mermaid
flowchart LR
    Admin[Administrador autorizado] --> Revisar([Revisar precios sin tipo comercial configurado])
    Admin --> Seleccionar([Elegir tipo y presentaciones])
    Admin --> Vincular([Confirmar copia sin sobrescribir destinos])
    Admin --> Descartar([Descartar revisión sin cambios])
    Vendedor[Vendedor autorizado] --> Nueva([Iniciar venta con Público])
    Vendedor --> Elegir([Elegir otro tipo o cliente])
    Vendedor --> Recuperar([Recuperar tipo del borrador])
    Vincular --> Servidor([Revalidar permisos, concurrencia e idempotencia])
```
