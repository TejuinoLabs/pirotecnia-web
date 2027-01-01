# Productos: ficha comercial y multimedia

Implementación local del 30 de diciembre de 2026. No desplegada a producción.

Actualización del 31 de diciembre: [detalle y reproducción de video desde las tarjetas del catálogo público](catalogo-publico/README.md), con carrito conservado y evidencias responsive.

## Cómo usarlo

1. En **Configuración → Productos**, abre **Editar** en el producto principal. La referencia física redirige al editor principal.
2. En **Multimedia**, agrega varias fotos, arrástralas desde el dispositivo o elige archivos de la biblioteca. Selecciona la principal y reordena con arrastre o botones. Las acciones y textos alternativos están en los detalles de cada tarjeta.
3. Usa **Agregar enlace de video** para pegar un enlace HTTPS autorizado. El proveedor se identifica sin capturar IDs ni HTML. Puedes agregar varios videos y reproducirlos bajo demanda.
4. El selector **Contenido de** permite preparar fotos, videos y descripciones para una presentación concreta. Sin contenido propio, hereda el general.
5. En **Información comercial**, captura los textos y celebraciones recomendadas. El nombre se edita en Información general; los colores y familias en Clasificación; los términos en Alias y búsqueda.
6. **Guardar sección** aplica únicamente la sección actual. **Guardar borrador** conserva captura privada. **Ver ficha del producto** abre la consulta administrativa sin entrar en edición.
7. Para publicar, confirma derechos y visibilidad de los recursos y publica la ficha con el permiso correspondiente. El producto debe mantener la autorización independiente del catálogo público. El alta rápida sigue permitiendo crear productos sin estos campos.

## Diagnóstico inicial

- `Product` y `ProductPresentation` ya representan el catálogo y sus referencias físicas; no se duplicaron.
- El producto admitía una imagen principal y una descripción operativa, insuficientes para la galería y los textos públicos opcionales.
- El organizador ya tenía perfiles y asociaciones comerciales, biblioteca compartida, subida privada, miniaturas y enlaces de proveedores autorizados. Se reutilizaron.
- Se detectó que la limpieza de `admin_media` no contemplaba todas las referencias de la biblioteca y del contenido comercial. Ahora las protege.
- El middleware genérico trataba el editor de productos como una ruta administrativa de plataforma. Se asignó su permiso de productos y se mantuvieron los permisos independientes de publicación y revisión documental.
- No están presentes los documentos sugeridos `docs/PROJECT_CONTEXT.md`, `ARCHITECTURE.md`, `BUSINESS_RULES.md`, `DATA_MODEL.md` ni `API_CONTRACTS.md`. Se consultaron el código, las pruebas, la documentación existente y los estándares centralizados.

## Funcionalidades e integraciones

- Editor existente con pestañas Multimedia e Información comercial, campos opcionales y sin duplicar clasificación o búsqueda.
- Carga múltiple con progreso por archivo y reintento idempotente; miniaturas, ampliación, reemplazo, selección principal, orden, derechos, visibilidad y desvinculación segura.
- Biblioteca paginada; fotos compartidas con paquetes sin copiar archivos.
- Varios videos de YouTube, Vimeo o hosts ya autorizados; validación local de URL, miniatura cuando está disponible y reproducción solicitada por el usuario.
- Herencia por presentación, con fotografías y descripciones específicas opcionales.
- Ficha administrativa de consulta con galería, videos, publicaciones, familias y alias, separada de la tabla operativa.
- Ficha pública con contenido autorizado, selección de presentación, fotos, videos, características y relacionados por familia.
- Organizador con selección opcional de referencias de productos publicados. Sus IDs son IDs del perfil comercial y no crean partidas operativas.
- Principal reutilizada por POS y resolución de fotos de referencias físicas. Los listados conservan respuestas compactas.
- API aditiva, sin cambios requeridos en Flutter para sus campos actuales. No se implementó una nueva pantalla Flutter.

## Archivos y arquitectura

La decisión de reutilización, relaciones, esquema y reglas de acceso se encuentra en [el ADR](../../adr/2026-12-30-contenido-multimedia-productos.md).

| Área | Archivos principales |
|---|---|
| Esquema y relaciones | `database/migrations/2027_01_21_000001_extend_product_commercial_media.php`, `ProductPresentation`, `WebsiteCommercialMedia` |
| Servicio | `app/Services/Products/ProductContentService.php`, `ProductAuthoringService`, registro scoped en `AppServiceProvider` |
| Archivos privados y biblioteca | `AdminMediaService`, `ProductAuthoringController` |
| Editor | `resources/js/product-content-editor.js`, `product-authoring.js`, parciales `authoring/multimedia.blade.php` y `commercial.blade.php` |
| Consulta | `components/product-content-view.blade.php`, `product-content-viewer.js`, `product-content.css`, detalle administrativo y `public-site/products/show.blade.php` |
| Proyección pública | `CommercialContent`, `PublicCatalogService`, `VideoUrl`, `OrganizerController`, `OrganizerAdminController` |
| Referencias visuales | `OrganizerInput`, `OrganizerPresentation`, `organizer-flow.js`, `event-organizer.js`, preferencias del organizador |
| API | `OperationalInventoryController`, `routes/inventory_api.php` |
| Assets | `vite.config.js`, entradas CSS/JS y carga en `app.js`/`app.css` |

## Contratos aditivos

Los siguientes endpoints conservan su autenticación existente. Para el panel, el prefijo equivalente es `/inventory/operations` con sesión web.

| Método / ruta API | Contenido y autorización |
|---|---|
| `GET /api/products/authoring/context` | Habilitación del esquema, permisos de contenido y tipos de evento; `products.manage`. |
| `GET /api/products/authoring/{id}` | Secciones `commercial`, `multimedia` y sus hashes; referencias físicas se resuelven al principal. |
| `PUT /api/products/authoring/{id}/{commercial\|multimedia}` | Sobre existente `request_id`, `expected_version`, `data`; guardado atómico. |
| `POST /api/products/authoring/media` | Subida existente, añade `upload_id` UUID opcional para reintentar la misma carga. |
| `GET /api/products/authoring/library` | Búsqueda paginada en biblioteca existente y su permiso independiente. |
| `POST /api/products/authoring/video-preview` | `{url}`; devuelve normalización segura, sin consultar ese servidor. |
| `GET /api/products/authoring/content-media/{id}` | Miniatura asociada; `?full=1` original; lectura de productos autorizada. |
| `GET /api/products/authoring/primary-image/{id}` | Principal compacta heredada; `?full=1` original. |
| `GET /api/products/{id}` | Conserva campos del detalle y añade `content`, con comercial, medios y presentaciones; `?presentation_id=` opcional y validado. |
| `GET /api/products` | Conserva paginación y campos previos, añade `thumbnail_url`; sin galería ni videos. |
| `GET /organiza-tu-evento/opciones?kind=products` | Hasta seis referencias autorizadas por página: identificación, resumen, portada y primer video; sin stock, costos o cantidades. |

El campo `data` al guardar la sección `multimedia` contiene `items` y `presentations`. Cada recurso indica asociación existente o archivo propio/autorizado de biblioteca, presentación opcional, título, alt, descripción, principal, visibilidad y confirmación de derechos. El servidor valida pertenencia, límites y proveedores. Los IDs de otras asociaciones/presentaciones se rechazan; reemplazar la lista solo desvincula los recursos omitidos.

El organizador admite `organizer.product_reference_ids[]` (hasta doce referencias combinadas con portafolio), guarda una instantánea comercial y verifica de nuevo su publicación al validar la solicitud.

## Verificación y evidencias

Ver [evidencias visuales](evidencia/) y [resultado del navegador](evidencia/resultado.json). Son fotografías sintéticas generadas en el fixture y una referencia de video sin reproducción externa. La prueba usa Laravel real, SQLite desechable y Chrome, sin datos de negocio. Valida carga múltiple, principal, orden, guardado, publicación explícita, ficha pública, ausencia de autoplay y conservación de los contadores y saldos operativos.

| Verificación | Resultado |
|---|---|
| `ProductContentTest` | 16 pruebas, 181 aserciones correctas. |
| Unitarias JS de editor de productos y multimedia | 22 pruebas correctas. |
| Navegador Laravel + SQLite (`product-content-e2e.mjs`) | Carga, principal, orden, video, publicación, ampliación y tres tamaños correctos. Sin escrituras operativas. |
| Organizador (`render-organizer-flow.php` + `organizer-flow.test.mjs`) | Correcto: seis anchos de pantalla y recuperación/reintentos existentes. Fixtures regenerados con código actual. |
| Regresión amplia, sin excluir casos | 308 pruebas, 4521 aserciones; 302 correctas, tres errores y tres fallos preexistentes. |
| Regresión excluyendo únicamente los seis casos del baseline | 300 pruebas, 4472 aserciones correctas. Después se verificaron también los dos casos nuevos adicionales. |
| Compilación `npm run build` | Correcta. |
| Sintaxis PHP y `pint --test` | 21 archivos correctos. |
| `git diff --check` | Correcto. |
| Migración Herd | Siete columnas disponibles y conteos de negocio conservados. |

La regresión amplia incluye todos los tests de `tests/Feature/Products`, los de organizador comercial, flujo público y paquetes, además de `PosAccountsTest`, `CatalogStockBatchTest` y `OperationalInventoryTest`. Se usó SQLite en memoria y almacenamiento temporal separado mediante `TEST_TOKEN` para evitar interferencias entre suites. No se usó una base de negocio para pruebas ni factories.

Los seis casos pendientes se reprodujeron en una copia aislada de **HEAD `ac7e704c`**, antes de estos cambios, con los mismos tres errores y tres fallos:

- `ProductDecorationTest`: falta la migración `2026_12_27_000001_add_is_decoration_to_products.php`, falta el campo `is_decoration` en dos contratos y no se valida ese campo en el editor (cuatro casos).
- `ProductAdminCatalogTest::test_publication_requires_review_and_settings_permission_and_rolls_back_ineligible_selection`: el baseline no devuelve el error esperado para `authorization_reference`.
- `ProductCatalogRepairTest::test_explicit_review_of_one_reference_matches_its_pos_option_without_changing_its_sibling`: el endpoint anterior de revisión no devuelve el 403 esperado ante una denegación de `inventory.capture.regulated`.

Estos casos no se corrigieron como parte del contenido multimedia. La nueva ruta del editor mantiene una comprobación independiente de revisión documental y tiene regresión de permisos.

Las capturas incluyen escritorio (1440 px), iPad (768 px) y móvil (390 px), tanto en edición como en consulta pública. Se comprobaron imágenes cargadas, estilos aplicados y ausencia de desbordamiento horizontal. [Editor móvil](evidencia/multimedia-movil.png), [editor iPad](evidencia/multimedia-ipad.png), [editor escritorio](evidencia/multimedia-escritorio.png), [ficha móvil](evidencia/ficha-movil.png), [ficha iPad](evidencia/ficha-ipad.png), [ficha escritorio](evidencia/ficha-escritorio.png).

## Instalación local y límites

La migración aditiva ya se aplicó en Herd por su ruta específica, después de comprobar MySQL loopback y una URL local `.test`. Se verificaron las siete columnas nuevas y que los conteos de productos, presentaciones, ventas, saldos, movimientos, precios y contenido comercial conservaron sus valores. No ejecutar una migración general de pendientes ni usar `migrate:fresh` en una base de negocio. No se alteran registros operativos para crear contenido de demostración.

- Publicar la ficha no sustituye la autorización del catálogo. Cambiar su principal no autoaprueba la nueva imagen de las tarjetas del catálogo.
- No se verifica remotamente que un video exista o permita inserción. El proveedor comunica restricciones al reproducir; se ofrece enlace al proveedor y se mantiene el resto de la ficha disponible.
- Vimeo no dispone de miniatura remota automática; evita incorporar oEmbed o solicitudes arbitrarias. YouTube usa su miniatura estática y los otros casos conservan tarjeta de proveedor.
- Los perfiles comerciales antiguos siguen disponibles. Usuarios con gestión de productos llegan al editor integrado desde el acceso comercial anterior; los contratos anteriores siguen aceptándose.
- Se conservan los recursos retirados de una asociación en la biblioteca para sus otros usos y revisiones. Archivarlos requiere el permiso de biblioteca y ausencia de referencias.
- No hubo despliegue ni commits en esta tarea.

## Estándares aplicados

TejuinoLabs: principios de corrección, integridad, compatibilidad e incrementos pequeños; estándares Laravel `ARCHITECTURE.md`, `DATA_AND_SECURITY.md` y `UI_AND_TESTING.md`. Skills `laravel-expert`, `laravel-eloquent-expert`, `laravel-ui-auditor` y `laravel-test-expert`. Se mantuvieron servicios de dominio existentes, autorización de backend, validaciones, consultas agrupadas, pruebas de regresión, auditoría visual y documentación del esquema.
