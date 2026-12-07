# POS-23/24 y ACC-07 — Distribución del catálogo del POS

**EN_VALIDACION — web**, 2026-12-06. Reorganización de presentación sobre `sergio/new-design`. M01 y M04 globales permanecen PARCIAL; no implica certificación de hardware, Flutter ni lector de pantalla humano.

## Alcance y decisiones de diseño

La medición inicial con productos de prueba situaba el primer producto después del 45.5% de la altura en tablet vertical, 45.9% en horizontal y 65.3% en teléfono. El problema no requería sustituir servicios ni reglas: se reorganizan Blade, CSS y estado visual Alpine. No se modifican modelos, servicios Laravel, API, esquema ni datos de negocio.

El encabezado conserva identidad, estado de red, accesibilidad y Más opciones. En línea significa disponibilidad de red del navegador; no equivale a venta confirmada. El diálogo contextual contiene temporada actual, responsable, abonos autorizados, guardado, historial, pantalla completa, modo venta, alta rápida y ajustes. El estado técnico de un borrador preparado deja de ocupar espacio permanente; sus fallos de guardado/recuperación y la incertidumbre del cobro siguen visibles. Los avisos de éxito se anuncian sin añadir otra fila permanente; se pueden consultar en Opciones. Errores, bloqueo de configuración y cobro por recuperar conservan presentación visible y acciones.

Punto de venta y tipo de cliente comparten fila, con etiquetas y señal de selección pendiente. El aviso pide únicamente el dato que falta: punto, tipo o ambos; desaparece cuando las selecciones requeridas están completas. Se mantienen los handlers de cambio, sus confirmaciones y resolución de precios; no se selecciona un tipo por defecto. La representación del valor se sincroniza después de cargar sus opciones para evitar que un valor ya seleccionado aparezca como vacío. Cambiar de punto conserva el procedimiento previo de confirmación/descarte, sin introducir otra regla.

La barra de búsqueda reúne campo, limpieza interior, escáner conectado al flujo de lectura existente y acceso a filtros. El diálogo de filtros conserva grupos y categoría; las etiquetas horizontales permiten retirar filtros activos. Se mantiene búsqueda por nombre, alias, referencia, código, familia y presentación, así como selección exacta y descarte de respuestas obsoletas.

En vertical se usa una barra inferior persistente con partidas (filas distintas del carrito) e importe total. El número de unidades se conserva en el carrito. Alternar panel no recrea el catálogo ni su estado de desplazamiento. En horizontal con ancho suficiente (`>=960px`) se muestran catálogo/carrito 70/30, con desplazamiento independiente de catálogo y contenido del carrito; cobro sigue accesible. En teléfono estrecho horizontal se conserva una sola vista con barra inferior: forzar dos paneles volvería inoperables los controles.

Las tarjetas mantienen identificación, presentaciones y precios, cantidad, disponibilidad y advertencias de bloqueo. Si falta la foto o falla su carga aparece una indicación pequeña; no se reserva el área de imagen. Tarifas y alta de presentación pasan a Más opciones; la tarifa seleccionada distinta de la base conserva indicación visible de su importe. Nombre completo y estado se consultan en diálogo, además del nombre accesible del botón de producto. Las advertencias de autorización/configuración y los flujos de precio/stock no se eliminan. Los productos bloqueados siguen pasando por el handler de dominio existente; compactar una tarjeta no permite agregarlos.

## Densidades y accesibilidad

Cuatro opciones: Compacta, Normal, Accesible y Lista. Se guardan en la preferencia visual existente `pos.accessibility.{user_id}`. Las preferencias históricas (contraste, tema, tamaño, texto, imágenes, botones, columnas, sonido y vibración) se conservan; sin densidad válida se utiliza Normal. Accesible XL permanece como ampliación adicional. El botón visible de accesibilidad permite volver a la densidad anterior, o a Normal si se había elegido Accesible expresamente.

`posCatalogColumns` limita columnas por ancho real del catálogo, tamaño de texto y densidad; una preferencia manual es un máximo, no fuerza tarjetas estrechas. `ResizeObserver` observa el catálogo y cambios del tamaño de texto, y se libera al desmontar. Lista usa una columna y filas distribuidas horizontalmente cuando el espacio real lo permite. No se guarda carrito ni precio en estas preferencias.

No hay altura fija de tarjeta. Los paneles de viewport son desplazables; texto ampliado, menús y diálogos pueden ocupar más espacio que la meta normal. Se mantienen 64 px de controles de producto en accesibilidad y mayor tamaño en XL; foco visible, nombres accesibles, diálogos nativos, estados con texto y temas existentes. El teclado mantiene el adaptador `visualViewport`: búsqueda y cobro permanecen dentro del área visible. Los errores obligatorios tienen prioridad sobre las metas de ocupación.

## Componentes modificados

| Componente | Responsabilidad |
| --- | --- |
| `resources/views/panel/cashier/index.blade.php` | Ubicación de controles, contexto compacto, diálogos, barra inferior y tarjetas. |
| `resources/css/cashier-pos.css` | Shell, scroll independiente, orientación, densidades y adaptación de texto. Estilos aislados del administrador. |
| `resources/js/cashier-pos.js` | Estado exclusivamente visual, menús, observador y composición con los módulos operativos existentes. |
| `resources/js/pos-layout.js` | Número de columnas y observación del espacio real. |
| `resources/js/pos-preferences.js` | Validación de la densidad dentro de las preferencias actuales. |

Los módulos `pos-draft`, `pos-commercial`, `pos-catalog-capture`, `pos-viewport` y los servicios de servidor permanecen vigentes; los cambios de densidad/orientación no llaman a creación, confirmación ni actualización de ventas.

## Diagrama de flujo

```mermaid
flowchart TD
    A[Recuperar venta y preferencias existentes] --> B[Elegir punto y tipo con reglas actuales]
    B --> C[Buscar o filtrar productos]
    C --> D[Catalogo protagonista]
    D --> E{Espacio y orientacion}
    E -->|Vertical o estrecho| F[Catalogo y barra inferior de carrito]
    E -->|Horizontal amplio| G[Catalogo 70 y carrito 30]
    F --> H[Unico carrito y borrador actuales]
    G --> H
    H --> I[Precio stock permisos y confirmacion existentes]
    D --> J[Opciones: temporada responsable abonos ajustes]
    D --> K[Cambiar densidad o rotar]
    K --> D
    I -->|Respuesta incierta| L[Conservar y recuperar la misma operacion]
```

## Diagrama de componentes y clases

```mermaid
classDiagram
    CashierPOS --> PosLayout : ancho y columnas
    CashierPOS --> PosPreferences : preferencias visuales
    CashierPOS --> PosViewport : teclado visible
    CashierPOS --> PosDraft : carrito y recuperacion
    CashierPOS --> PosCommercial : modalidades y abonos
    CashierPOS --> PosCatalogCapture : alta compacta
    CashierPOS --> LiveSearch : busqueda existente
    PosDraft --> CashierController : contratos existentes
```

Los nombres PosLayout/PosPreferences/PosViewport representan los módulos JavaScript y CashierPOS el componente Alpine, no nuevas clases ni modelos Laravel.

## Casos de uso

```mermaid
flowchart LR
    O[Operador autorizado] --> A[Buscar y leer codigo]
    O --> B[Consultar y retirar filtros]
    O --> C[Ver nombre completo y advertencias]
    O --> D[Elegir densidad o accesibilidad]
    O --> E[Alternar carrito o rotar sin perder venta]
    O --> F[Consultar temporada y responsable]
    O --> G[Registrar abono con permisos existentes]
    O --> H[Resolver precios stock y cobro existentes]
```

## Criterios de aceptación

1. Temporada, responsable y abonos continúan disponibles mediante Más opciones con sus controles actuales; no hay banner técnico permanente de venta preparada.
2. Punto y tipo conservan sus valores representados después de cargar opciones; ninguna acción visual cambia el tipo ni su resolución de precios.
3. Limpieza, escáner, grupos y categoría conservan handlers y capacidades; filtros secundarios se despliegan a demanda.
4. Barra inferior muestra partidas e importe en vertical; horizontal amplia muestra ambos paneles 70/30 con scroll independiente.
5. Las cuatro densidades persisten por usuario y no alteran el carrito; texto ampliado reduce columnas y conserva controles alcanzables.
6. Sin foto no hay bloque vacío grande; se conserva identificación y nombre completo accesible. Precios pendientes, tarifa elegida y advertencias de disponibilidad/bloqueo siguen consultables.
7. Con operación normal configurada en tablet se busca <=25% antes del primer producto, >=70% de altura para la región desplazable y al menos dos filas completas. Avisos obligatorios y accesibilidad pueden exceder esas metas.
8. Cambiar orientación, filtros, densidad o panel conserva partidas, cantidades, contexto y solicitudes inciertas; cobro y precio/stock conservan idempotencia, precisión y permisos.
9. Teclado emulado, foco/Tab/Escape, texto al 200%, temas, alto contraste, cliente/tipo, alta rápida, descuentos, efectivo/transferencia y recuperación se verifican con el alcance de la evidencia.

## Mediciones, comparativas y límites

[Evidencia y comandos](../../evidencia/M01-M04-distribucion-pos.json) y [galería antes/después](../../evidencia/POS-distribucion/README.md).

La región de catálogo se mide como `catalog-scroll.height / pos.height`; el porcentaje superior va del inicio del shell al borde superior de la primera tarjeta. Puede existir una pequeña diferencia entre ambas métricas por padding. Las tarjetas completas deben quedar totalmente dentro de la región visible; las filas se cuentan por su coordenada superior. Son mediciones con 24 productos de prueba sin fotografía, textos y precios deterministas, selecciones configuradas y sin avisos obligatorios; no representan una auditoría de todos los productos reales. Las diferencias de casos con fotos, nombres extensos, avisos o presentaciones múltiples se priorizan a favor de identificación y accesibilidad.

Chrome emula tamaños 820×1180, 1180×820, 1440×1000 y 390×844; no se afirma haber probado hardware iPad/Safari real. Los eventos `visualViewport` del teclado se simulan, mientras la rotación cambia el viewport real de Chrome. Pendientes: aceptación de operador, lector de pantalla humano, Safari/iPad físico, impresora/escáner y condiciones reales de red. Sin despliegue ni escrituras de negocio en base local; PHP usa SQLite aislado y Chrome APIs simuladas. Flutter no se modifica en este incremento.
