# CAT-22–25 · Matriz editable de precios

Fecha: 2026-12-06. Estado: **EN_VALIDACION**. Implementación web; aceptación administrativa pendiente. M02 sigue PARCIAL. Sin migraciones ni despliegue.

## Uso funcional

La ficha del producto, sección **Precios**, el paso de presentaciones del wizard y la matriz general reutilizan el mismo componente. Cada fila corresponde a un tipo real de cliente y cada columna a una presentación existente. El encabezado identifica presentación, SKU y equivalencia registrada. Una equivalencia no verificada se indica expresamente; un contenido de empaque registrado no se confunde con conversión entre presentaciones. Nunca se deducen unidades del nombre histórico.

En teléfonos menores de 640 px se elige una presentación y se muestran sus precios por tipo. Ambas vistas editan las mismas celdas en memoria; cambiar de presentación, tamaño u orientación conserva la captura. La tabla permite desplazamiento horizontal dentro de su región, sin ensanchar la página. Se conserva el tema institucional, foco visible, etiquetas, encabezados semánticos y objetivos táctiles mínimos de 44 px; el componente admite el contenedor de accesibilidad y contraste del sistema operativo. No se crea una preferencia de accesibilidad paralela.

Tab sigue el orden de controles; Enter/Mayús+Enter cambian de fila y Alt+flechas permiten navegar entre celdas. Las flechas sin modificador conservan el movimiento del cursor. Los contadores distinguen configurados positivos, pendientes vacíos, cero, valores por revisar y cambios sin guardar. Los cambios tienen contorno y texto, sin depender solo del color. Un nulo sigue vacío y un cero se muestra explícitamente.

Hay una sola acción de guardado canónico por pantalla: **Guardar cambios** en la matriz general y **Guardar cambios de precios** en la ficha. El guardado de borradores de autoría conserva su finalidad de copia de trabajo. Se mantienen las reglas existentes: solo se pueden persistir precios positivos; vaciar una celda no elimina el precio y cero no habilita ventas gratuitas. Un error conserva los valores para corregirlos.

Los filtros generales seleccionan productos; se muestra completa su matriz para evitar falsos pendientes por recorte de página. El filtro de tipo limita los tipos mostrados. La paginación es de cinco productos completos. Cambiar de consulta con captura o CSV pendiente exige confirmar su descarte; salir de la página activa la protección del navegador. El CSV conserva revisión previa y utiliza el mismo botón principal para confirmar.

## Auditoría de tipos de cliente

La lista del documento maestro es ilustrativa conforme a RN-001 y la decisión del propietario; la base de datos es la autoridad. La instantánea local de solo lectura contiene:

| ID | Nombre registrado | Decisión |
|---|---|---|
| 1 | Mayorista | Conservar |
| 2 | Mayorista Crédito | Conservar; el nombre no selecciona automáticamente crédito |
| 3 | Medio Mayorista | Conservar sin normalización de nombre |
| 4 | Público | Conservar sin renombrar a Público general |
| 5 | Organizador | Conservar; no equiparar a Cliente especial |

No existen registros con nombre exacto Distribuidor o Cliente especial en esta instantánea. No se crean ni se asignan por posición a Mayorista Crédito u Organizador. Los tipos clasifican al cliente; contado, crédito y consignación son modalidades de operaciones comerciales independientes.

Se inspeccionaron modelos, servicio, seeder y referencias tipadas de `clients`, `sales`, `operational_sale_items`, `price_list_items` y `pos_drafts`. Hay cinco claves foráneas, incluyendo borrado en cascada desde `sales.client_type_id`; no se ejecutó ningún borrado. Solo aparece una referencia directa del tipo 4 en borradores locales. Que los tipos 2 y 5 no tengan referencias directas en esta muestra no demuestra ausencia en JSON, texto, instantáneas o producción ni autoriza su eliminación. Cualquier remediación posterior requiere una auditoría específica y autorización.

[Instantánea sin datos personales](../../evidencia/M02-tipos-cliente-matriz.json). [Script reproducible de lectura](../../evidencia/M02-matriz-precios/auditar-tipos.php): ejecutar desde la raíz del proyecto con `php docs/implementacion/evidencia/M02-matriz-precios/auditar-tipos.php`; exige entorno local y MySQL, usa transacción de solo lectura y no cambia catálogos.

## Arquitectura y compatibilidad

`editable-price-grid.js` y el componente Blade `editable-price-grid` presentan referencias a los mismos objetos de precios de sus respectivos padres. Solo mantienen como estado visual la presentación seleccionada. En el wizard, adaptadores de lectura/escritura apuntan directamente a `sections.presentations[].prices`, usando las claves temporales ya existentes de borrador; no crean IDs de base de datos ni otra copia de los precios. No hay almacén, tabla ni caché adicional de precios. `product-authoring.js` y `price-matrix.js` continúan siendo los responsables del flujo de guardado.

`PresentationPriceMatrix.index` incorpora el parámetro optativo `matrix=1`: pagina IDs de producto agrupados y obtiene sus combinaciones completas con consultas por lote. Sin ese parámetro conserva la respuesta y paginación histórica de 50 combinaciones. La proyección añade metadatos ya existentes de unidades y empaque. No hace consultas por celda ni crea combinaciones durante la lectura.

Se reutilizan `product_presentations`, `client_types`, `price_list_items`, `PosPriceService` y el servicio de autoría. La columna heredada `product_presentetion_id` conserva su identidad. No se renombra esquema, se infiere precio desde `products.price` ni se reescribe catálogo o ventas históricas. El PUT, validadores y permisos existentes no cambian: autorización `products.manage` + `prices.view`, comparación `expected_price`, transacción, auditoría y UUID idempotente. El límite general sigue en 200 cambios por operación; la ficha conserva su contrato de hasta 1000 filas. Un exceso conserva la captura y muestra el límite.

Una respuesta de escritura incierta bloquea nuevas ediciones y reintenta exactamente el UUID y cuerpo originales. Una validación definitiva permite corregir sin perder captura. Tras confirmar la escritura se actualiza la referencia local antes de refrescar la consulta: fallar esa lectura posterior no vuelve a enviar una escritura ya confirmada. Los precios históricos de comprobantes permanecen intactos.

## Diagramas

```mermaid
flowchart TD
    A[Consultar producto y tipos reales] --> B[Proyectar celdas canónicas]
    B --> C{Ancho de pantalla}
    C -->|Escritorio o tablet| D[Tabla tipos por presentaciones]
    C -->|Teléfono| E[Selector de presentación y tipos]
    D --> F[Editar misma celda en memoria]
    E --> F
    F --> G[Identificar cambios y guardar una vez]
    G --> H[Autorización validación UUID y precio esperado]
    H -->|Conflicto o validación| I[Conservar captura y mostrar error]
    H -->|Respuesta incierta| J[Bloquear y recuperar mismo guardado]
    H -->|Confirmado| K[Actualizar referencia y consultar]
```

```mermaid
classDiagram
    EditablePriceGrid --> ProductAuthoring : referencias a sections.prices
    EditablePriceGrid --> PresentationPriceMatrixUI : referencias a rows
    ProductAuthoring --> ProductAuthoringService : guardado por sección
    PresentationPriceMatrixUI --> PresentationPriceMatrixController
    PresentationPriceMatrixController --> PresentationPriceMatrix
    ProductAuthoringService --> PresentationPriceMatrix
    PresentationPriceMatrix --> PosPriceService
    PresentationPriceMatrix --> IdempotencyService
    PresentationPriceMatrix --> AuditService
    PresentationPriceMatrix --> PriceListItem : persistencia existente
    PriceListItem --> ClientType
    PriceListItem --> ProductPresentation
```

```mermaid
flowchart LR
    A[Administrador autorizado] --> B[Consultar matriz del catálogo]
    A --> C[Editar precios en ficha]
    A --> D[Elegir presentación en teléfono]
    A --> E[Navegar con teclado]
    A --> F[Revisar pendientes cero y cambios]
    A --> G[Guardar lote o CSV revisado]
    A --> H[Recuperar solicitud incierta]
    V[Usuario sin permiso] --> R[Acceso rechazado por servidor]
```

## Criterios de aceptación y pruebas

- CAT-22: la ficha y la matriz general usan el componente compartido, identidades existentes y guardado canónico único. Sin escrituras desde consultas, sin migraciones ni cambios históricos.
- CAT-23: teclado, indicadores y etiquetas permiten operar sin depender de color. Selector móvil y rotación conservan precio e identidad; ampliación del texto al 200 % no desborda la página.
- CAT-24: nombres e IDs reales documentados y conservados; sin convertir clasificaciones en modalidades comerciales ni migrar Mayorista Crédito/Organizador.
- CAT-25: consultas completas por producto, autorización, cero/nulo, conflicto, validación y recuperación mantienen compatibilidad. Verificación visual de escritorio, iPad vertical/horizontal y teléfono mediante tamaños emulados en Chrome.

Las pruebas PHP usan base aislada; las de navegador renderizan Blade real con CSS compilado y API simulada. La lectura MySQL local verifica datos reales sin escribir. Las capturas corresponden al componente implementado, sin datos de clientes. La emulación no sustituye validación física en Safari/iPad, lector de pantalla o aceptación del operador. [Resultados y límites](../../evidencia/M02-matriz-editable.json); [capturas](../../evidencia/M02-matriz-precios/README.md).

Incremento posterior: [CAT-39: vincular precios existentes a un tipo y Público predeterminado](CAT-39-vincular-precios-publico.md).
