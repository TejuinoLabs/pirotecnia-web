# M07 · Impresión de etiquetas Code 39

Fecha: 12 de diciembre de 2026. Estado: implementación local verificada mediante pruebas automáticas, navegador y PDF. **Pendiente la aceptación con impresora, consumible y lector físicos.** No se ha desplegado en producción.

## Funcionalidad y acceso

Catálogo → **Etiquetas y códigos de barras**, `/settings/products/labels`. También se conserva Productos → selección múltiple → Etiquetas de barras: la selección abre este mismo módulo. Se requiere `products.manage`; se comprueba nuevamente en cada operación y salida. No se duplica el catálogo ni se crea un segundo módulo.

La pantalla presenta selección, configuración y vista previa simultáneas. La búsqueda reutiliza nombre, referencia, código, alias y familias del catálogo existente, sin registrar búsquedas fallidas. Permite elegir una presentación, todas las de un producto o varios productos; quitar filas y asignar copias individuales o a toda la cola. La cola no cambia al rotar o redimensionar la pantalla.

Flujo rápido: seleccionar referencias → revisar la plantilla compacta predeterminada → imprimir o descargar PDF. No es necesario configurar medidas en cada uso.

| Modo | Identificación del producto y presentación | Interior del rectángulo de corte |
| --- | --- | --- |
| Exterior, predeterminado | Guía encima del rectángulo | Barras y valor legible opcional |
| Interior | Dentro del rectángulo | Identificación, barras y valor opcional |
| Solo código | No se dibuja | Barras y valor opcional |

Los nombres completos se distribuyen en líneas según las métricas de la fuente. No se acortan para ocultar una presentación. Los códigos no se traducen, convierten a mayúsculas, normalizan ni reasignan.

## Configuración

| Opción | Predeterminado / comportamiento |
| --- | --- |
| Papel | Carta; también A4, personalizado y rollo térmico |
| Orientación | Vertical u horizontal |
| Etiqueta física | 40 × 15 mm |
| Separaciones | 3 mm horizontal, 2 mm vertical |
| Márgenes | 6 mm en los cuatro lados, editables independientemente |
| Altura de barras | 8 mm, mínimo 5 mm y validación según longitud |
| Barra estrecha | 0.254 mm, rango 0.25–1 mm; barra ancha 3 módulos |
| Ancho máximo de código | 0 utiliza el ancho disponible; nunca comprime barras |
| Fuentes | Identificación y referencia independientes, 7 pt iniciales |
| Copias | 1–500 por presentación; aplicación global explícita |
| Líneas de corte / valor legible | Activados, interruptores independientes |

Las plantillas iniciales son compacto, estándar, grande, térmica y personalizado. Las personales permiten crear, modificar, duplicar y eliminar, hasta 30 por usuario. Se almacenan en servidor y solo su propietario puede consultarlas o modificarlas. La revisión evita sobrescribir cambios concurrentes. La última configuración se recuerda en `localStorage`, clave `psr:label-printing:v1:<user_id>`, conforme al patrón de preferencias del catálogo. No se guarda allí la cola ni se publica información comercial. Si el navegador impide persistir, la configuración permanece en pantalla.

El rollo representa una página de ancho y paso configurables; la plantilla térmica utiliza papel 58 × 25 mm con etiqueta 50 × 25 mm. El controlador de la impresora debe admitir ese tamaño.

## Referencias, presentaciones y validaciones

La cola envía claves canónicas `presentation:<id>` o `product:<id>`, cantidades y configuración; el servidor vuelve a consultar las referencias. La segunda forma se permite únicamente cuando un producto raíz no tiene presentaciones registradas y utiliza su referencia existente, sin crear una presentación artificial en la base.

Prioridad de código: código no vacío de la presentación → código importado existente → SKU de esa referencia. El valor `0` es válido y se conserva; no se evalúa como ausencia. Cuando el código importado y el registrado difieren se bloquea la salida. Los duplicados se buscan también fuera de la selección, sobre las referencias y relaciones canónicas, para evitar lecturas ambiguas.

El orden inicial usa equivalencias verificadas, unidades y tamaño de empaque existentes: individual, empaques menores, mayores, cajas y datos desconocidos. No se deducen equivalencias del nombre ni se alteran relaciones de inventario, precios, existencias o importación. Las consultas de presentaciones y metadatos se agrupan por lote.

Se conserva el generador existente de **Code 39 básico**, sin checksum Mod 43, con 1–30 caracteres: números, letras mayúsculas, espacio y `- . $ / + %`. Los delimitadores de inicio y fin se dibujan como parte del símbolo; no se agregan al valor almacenado. QR y Code 128 quedan fuera de esta entrega; eran extensiones opcionales de este refactor y continúan pendientes en el alcance general M07.

Antes de imprimir se comprueban códigos ausentes, incompatibles, fuentes conflictivas, duplicados, relaciones inexistentes, UTF-8 dañado, ancho, altura, texto legible, papel y márgenes. Los errores se muestran por presentación y deshabilitan ambas salidas. Se permiten hasta 200 productos, 1,000 filas, 2,000 etiquetas y 500 páginas por lote; los límites se validan en servidor. Un código demasiado largo requiere una etiqueta mayor; nunca se fuerza su ancho.

Se conservan zonas silenciosas de al menos 10 módulos a ambos lados. Referencias técnicas: [Zebra, requisitos de códigos](https://docs.zebra.com/us/en/printers/software/zpl-pg/c-zpl-font-barcodes-fonts-andbar-codes/c-zpl-font-barcodes-basic-format-bar-codes.html), [Keyence, estructura de códigos](https://www.keyence.com/ss/products/auto_id/codereader/basic/mechanism.jsp). Son reglas geométricas, no una certificación de calidad del resultado físico.

## Cálculo físico y arquitectura

Todas las coordenadas se calculan en milímetros en `ProductLabelLayout`. La conversión al PDF usa `pt = mm × 72 / 25.4`.

```text
ancho disponible = papel − margen izquierdo − margen derecho
alto disponible = papel − margen superior − margen inferior
alto celda = alto etiqueta + alto guía exterior (solo modo exterior)
columnas = floor((ancho disponible + separación horizontal) /
                 (ancho etiqueta + separación horizontal))
filas = floor((alto disponible + separación vertical) /
             (alto celda + separación vertical))
capacidad = columnas × filas
páginas = ceil(total etiquetas / capacidad)
```

La guía exterior utiliza la mayor altura necesaria en el lote; esta cuadrícula uniforme mantiene alineados los cortes, aunque deja más espacio cuando algunos nombres son largos. Se llena cada fila y luego la página siguiente. Una celda completa nunca se divide entre páginas. El resumen muestra capacidad, páginas, filas, columnas, medidas, altura de guía y superficie imprimible sin ocupar; esta última incluye separaciones y huecos de la última página. No incluye márgenes no imprimibles.

`ProductLabelRenderer::commands()` produce una única secuencia de instrucciones vectoriales de barras, bordes y texto. La vista previa SVG, el documento de impresión y el PDF consumen estas mismas instrucciones y coordenadas. Se utiliza DejaVu Sans existente en Dompdf tanto en navegador como en PDF. El PDF usa rectángulos vectoriales nativos y fuente incrustada; no rasteriza las barras. Dompdf ya era dependencia del proyecto. No se añadió ninguna dependencia de ejecución.

Cada vista previa genera una huella de configuración y referencias. PDF e impresión recalculan los datos y exigen esa huella; si el catálogo cambió desde la vista previa, responden 409 y obligan a revisarla. La interfaz cancela vistas previas obsoletas y deshabilita salidas mientras recalcula. Los documentos son privados y sin caché. La hoja de impresión no contiene navegación de la aplicación; instrucciones y botones se ocultan al imprimir.

```mermaid
flowchart LR
  C[Catálogo] --> P[Productos: selección múltiple]
  C --> E[Etiquetas y códigos de barras]
  P --> E
  E --> S[Seleccionar presentaciones]
  S --> V[Vista previa]
  V --> D[Descargar PDF]
  V --> I[Imprimir al 100%]
```

```mermaid
flowchart TD
  A[Buscar producto o referencia] --> B[Elegir presentaciones y copias]
  B --> C[Usar plantilla o ajustar medidas]
  C --> D[Calcular cuadrícula y validar]
  D -->|Incidencias| C
  D -->|Válido| E[Revisar páginas]
  E --> F[Reconsultar catálogo y huella]
  F -->|Cambió| D
  F -->|Coincide| G[PDF o impresión]
  G --> H[Comprobar impresión y lectura física]
```

```mermaid
flowchart LR
  R[IDs canónicos] --> Q[Consulta de referencias existentes]
  Q --> V[Validar Code 39, duplicados y UTF-8]
  V --> M[Métricas de texto y geometría]
  M --> L[Cuadrícula mm y paginación]
  L --> C[Instrucciones vectoriales]
  C --> S[SVG por página]
  C --> P[Canvas PDF en puntos]
```

```mermaid
flowchart TD
  UI[Blade + product-labels.js] --> HTTP[ProductAdminCatalogController]
  HTTP --> SERVICE[ProductLabelService]
  SERVICE --> SEARCH[ProductSearch existente]
  SERVICE --> BAR[ProductBarcode existente]
  SERVICE --> LAYOUT[ProductLabelLayout]
  HTTP --> RENDER[ProductLabelRenderer]
  HTTP --> TEMPLATE[ProductLabelTemplates]
  TEMPLATE --> AUDIT[AuditService existente]
  RENDER --> DOM[Dompdf existente]
```

```mermaid
erDiagram
  users ||--o{ product_label_templates : posee
  products ||--o{ product_presentations : agrupa
  products ||--o| product_csv_variants : metadatos_importados
  product_presentations ||--o| product_csv_variants : referencia_canonica
  product_label_templates {
    uuid id PK
    bigint user_id FK
    string name
    json configuration
    int revision
    timestamp created_at
    timestamp updated_at
  }
```

## Migración y archivos

Migración nueva: `database/migrations/2026_12_31_000001_create_product_label_templates.php`, aplicada únicamente a la base **local** durante esta implementación. Agrega tabla de plantillas personales con UUID, propietario, JSON validado y revisión; eliminación del usuario elimina sus plantillas. No modifica productos, códigos ni existencias. En el despliegue se requiere ejecutar la migración y compilar los recursos de Vite.

| Área | Archivos creados o modificados |
| --- | --- |
| Dominio | `app/Services/Products/ProductLabel{Service,Layout,Renderer,Templates}.php`, `ProductBarcode.php` |
| HTTP y permisos | `app/Http/Controllers/API/ProductAdminCatalogController.php`, `app/Http/Middleware/AuthorizationBoundary.php`, `routes/{web,inventory_api}.php` |
| Interfaz | `resources/views/panel/products/{labels,label-sheet}.blade.php`, `resources/{js,css}/product-labels.*`, `config/panel-navigation.php`, `vite.config.js` |
| Persistencia | Migración `create_product_label_templates` |
| Pruebas | `tests/Feature/Products/ProductLabelPrintingTest.php`, `tests/Browser/{seed-product-labels,render-product-labels}.php`, `product-labels.test.mjs`, `validate-product-labels.py` |
| Documentación | Este informe, evidencias y `docs/PLAN_MAESTRO_PIROTECNIA_SAN_RAFAEL.md` |

Los cambios previos de aprobación de eventos permanecen independientes y sin alterar su alcance.

## Auditoría UTF-8 y M02

Se reutilizó `catalog:audit-text` en modo de solo lectura. Resultado local: **41 campos señalados**, 20 nombres de productos (IDs 149–168), 20 nombres base de metadatos importados (IDs 29–48) y un campo histórico de artículos de solicitud (ID 1). Estos IDs pertenecen a la base local y no describen producción.

Los caracteres de reemplazo no permiten reconstruir las letras originales. No se hizo conversión masiva, reemplazo por semejanza ni escritura sobre datos históricos. Deben cotejarse con archivo/fuente original y corregirse mediante los flujos del catálogo. El módulo bloquea texto inválido o con carácter de reemplazo y avisa ante indicios de doble codificación. `Cañón Bebé` válido se conserva en SVG y texto del PDF. La configuración de MySQL utiliza `utf8mb4`; el importador existente rechaza entradas no UTF-8. Una corrección del catálogo no reescribe los artículos históricos de una solicitud.

## Comparación antes/después

Se generaron muestras sintéticas; no contienen datos de clientes. El PDF histórico utiliza la plantilla anterior del repositorio, con 60 etiquetas; los nuevos ejemplos usan tres presentaciones y 20 copias de cada una. La comparación mide disposición, no equivalencia física de las etiquetas antiguas.

| Aspecto | Antes | Después |
| --- | --- | --- |
| Página Carta, lote de 60 | 3 páginas, 20 etiquetas por página | Exterior 40 × 15 mm: 2 páginas, capacidad de 48 por página |
| Solo código, lote de 60 | Sin modo específico | 1 página, capacidad de 60 |
| Identificación | Siempre dentro de una caja con altura mínima | Exterior, interior o ausente; tamaño físico explícito |
| Barras | SVG limitado por CSS al ancho del contenedor | Módulo físico fijo, sin compresión, quiet zones validadas |
| Salida | HTML de impresión | Vista previa compartida, impresión y PDF vectorial |
| Configuración | Fija | Papel, márgenes, medidas, fuentes, copias y plantillas |

Ver [todas las páginas renderizadas](evidencia/todas-las-paginas.png), [escritorio](evidencia/escritorio.png), [iPad vertical](evidencia/ipad-vertical.png), [iPad horizontal](evidencia/ipad-horizontal.png) y [teléfono](evidencia/telefono.png). Los PDF de ejemplo están en `evidencia/`: `antes.pdf`, `external.pdf`, `internal.pdf`, `barcode.pdf` y `thermal.pdf`; `planos.json` contiene sus medidas.

## Pruebas y criterios de aceptación

- Suite completa: **648 pruebas / 7,324 aserciones correctas**, incluidos los cambios previos de eventos y la regresión del catálogo.
- 18 pruebas específicas / 753 aserciones: conservación exacta de códigos y ceros, relaciones, copias, posiciones, tres modos, milímetros, paginación, límites, inválidos, duplicados, UTF-8, importación, aislamiento/revisión de plantillas, permisos/revocación, PDF y huellas obsoletas.
- Regresión de navegación: todos los enlaces visibles alcanzan pantallas autorizadas. Se corrigió la frontera de permisos del nuevo enlace para operadores con `products.manage`.
- Navegador Chrome real: escritorio 1440, iPad 768/1024, teléfono 390 px, sin desbordamiento horizontal; selección conservada, tres modos, copias globales, persistencia de plantilla y última configuración, errores bloqueantes. Se conservan formularios semánticos, etiquetas accesibles, anuncios de estado y controles táctiles de al menos 44 px (52 en modo accesible).
- **372 lecturas independientes correctas** con ZXing-C++: las 186 etiquetas de los cuatro ejemplos nuevos, rasterizadas desde el PDF a 203 y 300 dpi, cotejadas una por una con su valor exacto, incluidos ceros iniciales. `evidencia/validacion-lectura.json` registra los resultados.
- PDF: tamaño Carta, A4 horizontal, personalizado y térmico comprobado con FPDI; renderizadas e inspeccionadas las páginas de los ejemplos, sin cortes ni superposición. UTF-8 validado también por extracción de texto.
- Compilación Vite, compilación Blade y formato PHP verificados. La advertencia existente de Vite sobre paquetes superiores a 500 kB permanece informativa.

Reproducción del conjunto PHP: `php85 -d memory_limit=768M vendor/bin/phpunit --no-progress`. Pruebas específicas: `php85 vendor/bin/phpunit tests/Feature/Products/ProductLabelPrintingTest.php`.

Para las evidencias de navegador, crear **una base SQLite temporal nueva** con `tests/Browser/seed-product-labels.php`, pasando `PSR_FIXTURE_DB`; el script rechaza archivos existentes o fuera de `/private/tmp`. Usar el router de pruebas `serve-pos-improvements.php` en loopback puerto 8797, con esa misma variable. Ese router autentica datos sintéticos y **no debe desplegarse**. Ejecutar `node tests/Browser/product-labels.test.mjs`. El generador `render-product-labels.php` utiliza la misma base temporal. `validate-product-labels.py` requiere solamente para validación `pymupdf`, `numpy` y `zxing-cpp` en un entorno virtual; no son dependencias de Laravel.

## Validación física pendiente

No se dispone de acceso a la impresora, papel y lector reales. La lectura digital no sustituye esta prueba. M07 conserva estado parcial por esta aceptación pendiente y por QR del alcance general.

- [ ] Elegir el tamaño de papel y orientación exactos en el controlador de la impresora.
- [ ] Imprimir una hoja de prueba a **tamaño real / 100%**, sin ajustar, reducir ni ampliar.
- [ ] Desactivar encabezados y pies automáticos del navegador; comprobar que no aparecen URL, fecha ni navegación.
- [ ] Medir con regla el rectángulo físico: ancho y alto deben coincidir con la configuración; comprobar separaciones y márgenes.
- [ ] Confirmar que nombre y presentación quedan fuera del corte en modo exterior y no invaden la fila siguiente.
- [ ] Revisar contraste negro sobre blanco, barras sin huecos ni manchas, y zonas blancas laterales intactas.
- [ ] Activar Code 39 básico en el lector y desactivar la exigencia de checksum Mod 43 si la tuviera.
- [ ] Leer al menos una etiqueta por presentación, incluidos códigos con ceros iniciales, en primera y última fila/página.
- [ ] Comparar el valor exacto leído con la referencia existente y comprobar que POS/inventario resuelve la presentación correcta.
- [ ] Repetir con cada impresora, resolución, consumible y tamaño de etiqueta que vaya a usarse; ajustar módulo/altura y guardar su plantilla validada.
- [ ] Anotar impresora, controlador, dpi, lector, plantilla, fecha y responsable antes de aceptar la operación en producción.

No se envían comandos directos ZPL/ESC-POS ni se calibra automáticamente el hardware. Las etiquetas preimpresas requieren configurar el paso real y los márgenes. Los nombres largos pueden reducir la capacidad por su guía completa. Los códigos incompatibles o demasiado anchos exigen revisar su ficha o elegir mayor etiqueta; no se generan valores alternativos automáticamente.

## Ajuste de validación y configuración

La configuración ahora separa opciones básicas y avanzadas, muestra errores españoles por campo y conserva explícitamente la última vista válida. Guardar crea una plantilla nueva; actualizar requiere confirmación. Consulta [causas, archivos y pruebas del ajuste](validacion-configuracion/README.md).

## QR y lectura unificada

La ampliación conserva las plantillas Code 39 y permite QR, Code 128 o etiquetas separadas de ambos formatos con el SKU existente. Consulta [configuración, arquitectura, pruebas y checklist físico](qr/README.md).
