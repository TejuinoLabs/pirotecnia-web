# Búsqueda de productos, alias y familias

Implementación local del 5 de diciembre de 2026. No se ejecutó la migración en la base de operación ni se desplegaron cambios en producción.

## Diagnóstico y solución

La búsqueda estaba repartida entre condiciones `LIKE name/sku`, filtros de presentaciones y un resolvedor de inventario inteligente. Este último tenía alias globalmente únicos: no podía representar un nombre ambiguo para varios productos. No existían familias comerciales ni etiquetas reutilizables para palabras clave. Las categorías ya tenían un propósito propio y se conservaron.

`ProductSearch` centraliza normalización, coincidencia, relevancia y metadatos. Cada módulo proporciona primero su consulta autorizada, incluidos estado, categoría y restricciones operativas. El motor examina una proyección estrecha del catálogo autorizado y carga alias, familias, categorías y presentaciones por lotes. No consulta relaciones por cada resultado, no cambia datos comerciales y pagina la consulta resultante.

Se eligió esta solución para el catálogo de cientos o miles de productos, sin servicios externos, dependencias nuevas, índices derivados susceptibles de quedar desactualizados ni duplicación de reglas de búsqueda en los clientes. Los cambios de nombre, alias, familia y categoría se reflejan en la siguiente consulta.

## Uso desde la plataforma

1. Abrir **Configuración → Productos → Editar → Nombres alternativos y búsqueda**. La edición anterior de productos también comparte el editor.
2. Agregar nombres alternativos y palabras clave. Cada etiqueta puede editarse o eliminarse. Guardar con **Guardar nombres alternativos y búsqueda**; este guardado es independiente de los datos generales del artículo.
3. Buscar y seleccionar familias; crear una nueva si es necesario. Las familias tienen nombre, alias y estado activo propios.
4. Para asignar una familia a varios productos, seleccionar sus casillas en el listado y abrir **Familias, búsqueda y asignación masiva**. La selección se conserva entre páginas y búsquedas. Se admite asignar o quitar una familia a hasta 500 productos por operación.
5. En ese mismo administrador se editan familias, se importa/exporta el CSV de términos y se revisan búsquedas sin resultados. Cada término pendiente se asocia explícitamente a un alias, palabra clave o alias de familia.

Un alias puede pertenecer a varios productos. La búsqueda muestra todas las coincidencias; no crea equivalencias ni selecciona automáticamente un producto por alias, familia o aproximación. Los nombres oficiales permanecen visibles.

Las relaciones Cometa/Cebollita y la familia Cañones con Cañón R-15, Cañón mini garra, Hulk y M-1000 se validan únicamente en pruebas controladas. No se cargaron asociaciones en el catálogo real.

## Modelo de datos y migración

`database/migrations/2026_12_05_000001_extend_product_search_catalog.php`:

| Estructura | Cambio |
|---|---|
| `inventory_product_aliases` | Reutilizada; añade texto original `alias`, `kind` (`alias`/`keyword`), `active` y `updated_by`. Conserva creador y fechas. Sustituye la unicidad global por `(product_id, kind, normalized)` y añade índice de consulta por normalizado/estado. |
| `product_families` | Nombre original, nombre normalizado único, lista JSON de alias, estado, creadores/responsables y fechas. |
| `product_family_product` | Asociación múltiple producto/familia con unicidad compuesta, responsable y fechas; índice inverso familia/producto. |
| `product_search_misses` | Término, normalizado único, contador y última búsqueda. Sin usuario, IP ni datos del carrito. |
| `product_presentations.qr_code` | Contenido opcional del QR registrado; indexado. Configurable junto al SKU y código de barras en el administrador de presentaciones. |

No se eliminan productos, precios, referencias, existencias ni historial. Los alias anteriores conservan su texto normalizado como etiqueta cuando no existía el original. Los alias históricos de presentaciones consolidadas se muestran en el editor del producto principal; al guardar explícitamente, se adoptan como términos del principal y sus filas originales se archivan, conservando autoría y auditoría.

El `down()` se bloquea deliberadamente: restaurar la antigua unicidad global descartaría alias ambiguos válidos. Para revertir, se necesita una restauración revisada del respaldo; no ejecutar un rollback automático de esta migración.

## Coincidencias y seguridad

- Prioridad: identificador exacto, nombre oficial exacto, alias exacto, familia exacta, presentación, coincidencia parcial y palabras clave/categoría; aproximaciones al final.
- Normalización Unicode cuando está disponible, minúsculas, acentos, separadores y espacios. Singular/plural usa reglas acotadas del español; no modifica los textos originales.
- SKU, barras y QR se comparan como identificadores exactos, conservando mayúsculas, signos y ceros iniciales. Nunca se les aplica distancia ortográfica.
- Texto aproximado: como máximo un cambio para palabras de 4–6 letras o dos para palabras más largas. No se aproxima un token numérico ni uno de menos de cuatro caracteres. El catálogo puede mostrar resultados aproximados; no se agregan automáticamente.
- Los resultados incluyen `search_match` con motivo, término, rango y presentación identificada. POS web y Flutter conservan el nombre oficial y pueden mostrar un motivo breve.
- Cuando coincide exactamente un código de presentación, se preselecciona su presentación física. El lector de teclado existente conserva la comprobación de ambigüedad y no convierte un alias en una selección automática.
- Preparar el carrito y autorizar una operación siguen siendo responsabilidades diferentes. Permanecen las validaciones de precio, stock, consignación, ubicación, regulación y permisos de sus servicios.
- Administración y CSV requieren `products.manage`. La aprobación de alias del protocolo anterior conserva su permiso existente `packages.manage`. El endpoint de selección operativa permite únicamente usuarios con acceso a los módulos correspondientes y no devuelve costos ni precios.
- Guardados, cambios de familia, asignaciones masivas y adopción de alias históricos se auditan mediante `AuditService`.

El POS mantiene debounce, indicador de búsqueda, limpieza, protección frente a respuestas atrasadas, teclado, enfoque y carrito. Los selectores de captura de compras usan el mismo servicio por API y exigen selección explícita; una respuesta fallida no ofrece crear un producto como si no hubiera coincidencias.

## Integraciones y archivos

### Núcleo y administración

- `app/Services/Products/ProductSearch.php`: motor compartido, normalización, relevancia y contador de búsquedas sin resultados.
- `app/Services/Products/ProductSearchCatalog.php`: administración, familias, asignación masiva y auditoría.
- `app/Http/Controllers/API/ProductSearchController.php`: consultas administrativas, selección operativa, resolución de términos pendientes y CSV.
- `routes/inventory_api.php`: endpoints compartidos entre sesión web y API móvil.
- `resources/js/product-search-admin.js`: etiquetas editables, familias con búsqueda, asignación masiva, CSV y pendientes.
- `resources/js/inventory-panel.js`, `catalog-autocomplete.js`: editor del catálogo, selección y búsqueda central mediante API.
- `resources/views/panel/settings/products/edit.blade.php`: integración en la edición anterior.

### Consumidores del mismo motor

- `ProductPresentationCatalog`: catálogo administrativo y POS canónico, sin duplicar productos por presentación.
- `CashierService`: compatibilidad con el catálogo anterior.
- `InventoryStockService`, `OperationalInventoryController`: inventario y catálogo operativo/API.
- `CommercialController`, `AdjustmentRequestController`: consignaciones y entradas/ajustes con sus permisos anteriores.
- `IntelligentInventoryController`, `CatalogResolver`: protocolo de inventario; aproximaciones y familias requieren elección humana.
- `EventForm`, `MaterialInPackageForm`, `Core/Data/Services/ProductService`, `Panel/SearchController`: búsquedas anteriores conectadas al motor; se mantienen filtros técnicos y búsqueda global adicional por otros campos.
- `resources/js/cashier-pos.js` y vista POS: motivo de coincidencia y presentación exacta.
- Flutter: `lib/features/pos/pos_model.dart`, `pos_screen.dart`; consume la misma API y metadatos. No implementa un motor paralelo ni descarga alias para resolverlos localmente.

Las pantallas de inventario que muestran referencias físicas conservan sus filas por referencia. La agrupación de productos y presentaciones del POS/catálogo sigue usando la relación canónica ya existente.

## API y CSV

Bajo los prefijos operativos existentes (`/api` o `/inventory/operations`):

- `GET products/search/options?q=...`: selección operativa autorizada.
- `GET|PUT products/{product}/search-terms`: listas `aliases`, `keywords`, `family_ids`.
- `GET|POST products/search/families`, `PUT products/search/families/{family}`.
- `POST products/search/assign`: `product_ids`, `family_id`, `remove` opcional.
- `GET products/search/misses`, `POST products/search/misses/{miss}/resolve`.
- `GET products/search/export`, `POST products/search/import` con archivo multipart `file`.

El CSV de búsqueda es complementario al importador comercial existente. Su cabecera es:

```text
product_id,sku,aliases,families,keywords
```

Descargar la plantilla desde la plataforma para usar IDs/SKU reales. `aliases` y `keywords` son listas JSON. `families` admite una lista de nombres o una lista de objetos `{ "name": "…", "aliases": ["…"], "active": true }`. La exportación genera esos objetos y protege identificadores que podrían interpretarse como fórmulas de hoja de cálculo.

La importación valida la identidad del producto, opera en una transacción y añade términos/asociaciones sin eliminar los anteriores. Repetir el archivo no duplica productos, alias, familias, enlaces ni auditorías de términos sin cambios. Un error revierte toda la importación. Los productos deben existir; no se toca precio, presentación ni stock. La importación no reactiva familias existentes desactivadas. Límite: 2 MB y 5000 filas.

## Pruebas y rendimiento

- Suite completa Laravel: **380 pruebas y 3789 aserciones**, incluyendo 12 casos nuevos de búsqueda con múltiples aserciones.
- Casos: nombres, alias múltiples/ambiguos, las cuatro referencias de Cañones, varias familias, palabras clave, categoría, SKU, barras, QR, presentaciones, Unicode compuesto, acentos, mayúsculas, plural, guiones, errores menores, relevancia, alcance, permisos, pendientes, CSV repetido/atómico e invariantes comerciales.
- Chrome: 27 aserciones del editor de términos, familias, asignación, pendientes y selector remoto con debounce/respuestas atrasadas. Catálogo: 11 aserciones; presentaciones: 12.
- POS real Blade + Livewire/Alpine instalado: **141 aserciones** en Estándar y Accesible sobre 1194×834; **140** en XL claro/alto contraste sobre 390×844, más Tab/Escape/restauración de enfoque. Incluye motivo del alias, presentación exacta y conservación del carrito.
- Seis pruebas JavaScript de debounce y control de respuestas.
- Flutter: **209 pruebas** completas; dos nuevas validan presentación exacta sin agregar al carrito y nombre oficial/motivo con texto del sistema al 200 %. Análisis del módulo y pruebas sin incidencias; compilaciones Android debug e iOS Simulator arm64.
- Medición controlada con 2002 productos: **13 consultas**, aproximadamente **0.2 s** en SQLite en memoria durante las ejecuciones locales. No es una medición de MySQL de producción, red, concurrencia ni carga sostenida. El número de consultas se comprueba por prueba; no se fija un umbral de tiempo sensible a la máquina.

No se probó VoiceOver, TalkBack, equipos físicos ni el lector comercial. Se conservan controles nativos, etiquetas, enfoque y escalado; las comprobaciones fueron automatizadas. No se ejecutaron consultas de carga sobre el catálogo real ni se configuraron relaciones reales sin revisión del negocio.

## Despliegue y reproducción

1. Respaldar la base y desplegar la migración junto con el código. En el entorno de despliegue autorizado, ejecutar `php artisan migrate --force` antes de habilitar la nueva administración.
2. Ejecutar `npm ci --include=dev && npm run build`; publicar **todo `public/build` y su manifiesto** junto con PHP, Blade y JavaScript. Los assets compilados están ignorados por Git.
3. Ejecutar `php artisan view:clear` y `php artisan view:cache`; actualizar las cachés/servicios persistentes conforme al procedimiento habitual.
4. Comprobar permisos y configurar las relaciones desde el catálogo. No hay seeders automáticos de alias o familias comerciales.
5. Distribuir Flutter por el proceso de compilación y firma existente. Las compilaciones debug/simulador son validaciones locales.

Reproducción local con PHP/Flutter fijados por el proyecto:

```sh
php -d memory_limit=512M vendor/bin/phpunit
npm run build
node --test tests/Browser/live-search.test.mjs
node tests/Browser/run-inventory-constraints.mjs ./product-search-admin.html 1194x834
node tests/Browser/run-inventory-constraints.mjs './cashier-accessibility.html?mode=xl&theme=light&contrast' 390x844 /tmp/pos-search.png keyboard
# En el repositorio Flutter:
flutter test --concurrency=1
flutter analyze lib/features/pos test/features/pos
```

No se añadieron dependencias ni servicios externos. Para catálogos mucho mayores que el tamaño validado, medir la proyección y las búsquedas aproximadas con datos representativos antes de ampliar el despliegue; esta implementación no afirma una prueba de carga de producción.
