# Escáner de cámara del POS web

> Documento histórico. El lector actual se sustituyó por el [módulo independiente de identificación](../../scanner/IDENTIFICACION.md), que no modifica el carrito. Las capturas y pruebas de este directorio corresponden al comportamiento anterior.

12 de diciembre de 2026. Implementado localmente en el POS existente, junto al campo de búsqueda. No desplegado en producción.

## Funcionalidad

**Escanear** abre un diálogo del mismo tema del POS, con cámara preferentemente trasera, guía, selección de cámara, linterna si el dispositivo la declara, modo continuo configurable, sonido/vibración opcionales y último producto/presentación/cantidad realmente agregado. En teléfono utiliza el tamaño completo disponible; el encabezado de cierre permanece accesible al desplazar el contenido. Se conserva el modo de baja visión y el tema elegido por el usuario.

En modo individual se cierra únicamente después de agregar el producto. En modo continuo conserva el carrito y espera otra lectura intencional. Para sumar de nuevo un mismo código hay que retirarlo y presentarlo otra vez; las cantidades también se pueden editar con los controles existentes. La preferencia de modo se guarda por usuario, sin guardar imágenes ni códigos.

La entrada manual utiliza el mismo resolvedor y la misma incorporación al carrito, incluso si no se pudo cargar el módulo de cámara. No crea productos desconocidos. La búsqueda manual y el teclado del POS conservan su funcionamiento anterior.

## Dependencias y elección

Se evaluaron las versiones publicadas de [ZXing Browser](https://github.com/zxing-js/browser/releases) y [ZXing Library](https://github.com/zxing-js/library/releases), comprobando sus metadatos de npm. La pareja final es **`@zxing/browser` 0.1.5 + `@zxing/library` 0.21.3**, fijada en el manifiesto y el lock. Las versiones recientes 0.2.1/0.23.0 exigen Node 24 en la librería; se eligió la pareja compatible con el Node 22 de este proyecto. No se modificó la versión requerida de Node ni se añadieron servicios externos.

El módulo de cámara y ZXing se importan bajo demanda. El decodificador final pesa aproximadamente 412 kB minificado / 108 kB gzip y no se descarga al cargar inicialmente el POS. `BarcodeDetector` se utiliza solo si declara `code_39`; de lo contrario se utiliza ZXing. Si el detector nativo falla, se cambia a JavaScript. Se habilitan Code 39, Code 128, EAN-13, EAN-8 y QR; la prueba real de decodificación de esta entrega cubre **Code 39**.

La instalación también sincronizó un `package-lock.json` que no correspondía al manifiesto actual: contenía, entre otras diferencias, Vite 5 mientras `package.json` ya declaraba Vite 7 y carecía de dependencias Tiptap declaradas. Las únicas dependencias nuevas declaradas para esta funcionalidad son las dos de ZXing.

## Resolución y reglas de negocio

`GET /cashier/barcode` está disponible bajo los prefijos web/API existentes. Recibe `scan_code` como texto, punto de venta y tipo de cliente. Autoriza `sales.record_own`, `prices.view` y el alcance del punto **antes** de revelar resultados. Responde como contenido privado, sin caché.

El valor se compara exactamente con SKU, código de barras, QR y referencias importadas existentes. No se convierte a número, no se cambian mayúsculas ni se deducen presentaciones del nombre. Se exceptúa únicamente `scan_code` del recorte automático de espacios de Laravel. Las coincidencias se deduplican por identidad canónica de presentación; dos presentaciones con el mismo código, incluso dentro del mismo producto principal, producen **ambiguous**. También se detectan colisiones con registros inactivos para evitar una elección arbitraria.

Una coincidencia única reutiliza `CashierService`, `ProductPresentationCatalog` y `PosPriceService`, limitando la proyección a su producto raíz e identificando la presentación exacta. No utiliza una búsqueda aproximada ni depende de la primera página del catálogo. Devuelve solo esa oferta con el precio del tipo de cliente actual. No escribe identificadores, borradores ni inventario durante la consulta.

La incorporación utiliza `add()` y `appendLine()` del POS actual. Conserva cantidades máximas, precios manuales, precios pendientes, revisión de existencias y permisos. Si se requiere revisión, la cámara se detiene y se abre el diálogo habitual del POS. Cancelar o rechazar un límite no se anuncia como éxito. Al aprobar la revisión, solo la mutación efectiva del carrito completa el escaneo.

Si el usuario activó guardar carrito, se usa su `flushDraft()` habitual y el mismo dispositivo/usuario. Si ese guardado falla después de la incorporación local, se informa que el producto ya está en el carrito y el guardado está pendiente; **no se repite la incorporación**. Cobros, restricciones regulatorias, auditoría y confirmación del servidor permanecen en los servicios existentes.

## Cámara, privacidad y concurrencia

- `getUserMedia()` se solicita solo al abrir el escáner y requiere HTTPS o localhost. Se solicita vídeo sin audio.
- Los permisos pendientes se serializan. Si llega una cámara después de haber cerrado el escáner, sus pistas se detienen inmediatamente.
- Solo se procesa una consulta e incorporación a la vez. Las lecturas de cámara diferentes y estables que llegan durante esa consulta se encolan, hasta ocho pendientes, y se procesan en orden. No se permiten dobles envíos manuales mientras hay una operación pendiente. Al cerrar o fallar la red se descartan lecturas todavía no procesadas, con orientación para volver a presentarlas; el carrito ya agregado se conserva. Las respuestas de generaciones anteriores no pueden agregar productos después de cerrar o cambiar la sesión.
- La detección requiere dos lecturas estables. Un código sostenido queda retenido; no se vuelve a procesar por el simple paso del tiempo. Se requieren al menos tres cuadros sin lectura y 450 ms de ausencia antes de rearmar ese mismo código. Un código diferente también necesita estabilidad. Una imagen con varios códigos nativos no se procesa arbitrariamente.
- Se procesa aproximadamente un cuadro cada 160 ms **después** de terminar el anterior, a un máximo de 960 píxeles de ancho; no hay decodificaciones solapadas ni solicitudes Livewire por cuadro.
- Las imágenes permanecen en un canvas local temporal. Se eliminan sus dimensiones y referencia de vídeo al detener la cámara. Las solicitudes de resolución envían identificador y contexto comercial; no envían imágenes.
- Cerrar, ocultar la página, salir, navegar con Livewire o retirar el nodo del POS detiene las pistas y cancela la consulta pendiente. `wire:ignore` protege el vídeo de renderizados ajenos. El cambio de cámara libera la anterior.
- El sonido y la vibración son opcionales y dependientes del navegador. El fallo de esos mecanismos no cambia el carrito. En dispositivos táctiles se devuelve el foco al botón Escanear; con puntero de escritorio se devuelve a búsqueda.

## Diagramas

### Navegación

```mermaid
flowchart LR
    POS[POS: búsqueda] --> B[Escanear]
    B --> D[Diálogo de escáner]
    D --> C[Cámara]
    D --> M[Entrada manual]
    D --> X[Cerrar y conservar carrito]
    C --> I[Modo individual]
    C --> S[Modo continuo]
```

### Resolución del identificador

```mermaid
flowchart TD
    A[Código como cadena exacta] --> P[Permisos y punto autorizado]
    P --> R[Referencias existentes y presentación canónica]
    R --> N{Número de identidades}
    N -->|Cero| U[Código no registrado]
    N -->|Más de una| D[Varios registros: no agregar]
    N -->|Una| V[Producto y presentación activos]
    V --> O[Oferta y precio del contexto actual]
    O --> C[Carrito existente]
```

### Ciclo de vida

```mermaid
stateDiagram-v2
    [*] --> Cerrado
    Cerrado --> Permiso: Abrir
    Permiso --> Activo: Cámara concedida
    Permiso --> Manual: Cámara denegada o no disponible
    Activo --> Revision: Regla del POS exige intervención
    Revision --> Activo: Continuo y revisión terminada
    Activo --> Cerrado: Cerrar, ocultar, navegar o retirar componente
    Permiso --> Cerrado: Cerrar; detener cualquier stream tardío
    Manual --> Cerrado: Agregado en modo individual o cerrar
    Revision --> Cerrado: Cerrar página o componente
```

### Prevención de duplicados

```mermaid
flowchart TD
    F[Cuadro] --> E{Lectura estable}
    E -->|No| A[Acumular ausencia observable]
    E -->|Sí| H{Mismo código retenido}
    H -->|Sí| I[Ignorar sin solicitud]
    H -->|No| Q[Una consulta en curso]
    Q --> L[Retener código]
    Q --> P[Encolar códigos diferentes mientras hay consulta pendiente]
    A --> T{Tres cuadros y 450 ms sin lectura}
    T -->|Sí| R[Permitir nueva presentación del mismo código]
    T -->|No| I
```

### Carrito

```mermaid
flowchart TD
    R[Presentación exacta] --> A[add del POS]
    A --> B{Requiere revisión}
    B -->|Sí| P[Pausar cámara y usar diálogo habitual]
    P -->|Aprobado| L[appendLine]
    P -->|Cancelado| N[Sin agregado ni éxito]
    B -->|No| L
    L --> V{Mutación efectiva}
    V -->|Rechazada| N
    V -->|Correcta| G[Guardar con política habitual del carrito]
    G --> E[Mostrar producto, presentación y cantidad]
    G -->|Falla el guardado| W[Carrito local agregado; guardado pendiente, no repetir alta]
```

### Errores

```mermaid
flowchart TD
    E[Incidencia] --> C{Origen}
    C -->|Permiso o cámara| M[Explicación y entrada manual]
    C -->|Desconocido o ambiguo| N[No agregar; búsqueda o revisión administrativa]
    C -->|Red o servidor| R[Conservar carrito y permitir reintento intencional]
    C -->|Regla comercial| D[Diálogo habitual del POS]
    C -->|Página cerrada o respuesta obsoleta| X[Cancelar procesamiento y liberar cámara]
```

## Archivos modificados

| Archivo | Cambio |
| --- | --- |
| `resources/js/pos-camera-scanner.js` | Cámara, decoder nativo/fallback, generaciones, cierre y linterna |
| `resources/js/pos-barcode-decoder.js` | ZXing bajo demanda y formatos admitidos |
| `resources/js/pos-scan-presence.js` | Retención, estabilidad y rearme por ausencia |
| `resources/js/pos-scanner.js` | Integración Alpine, modo, entrada manual y revisión del carrito |
| `resources/js/cashier-pos.js` | Reutilización de add/appendLine, notificación de resultado y limpieza |
| `resources/views/panel/cashier/index.blade.php` | Botón junto a búsqueda y diálogo incluido |
| `resources/views/panel/cashier/partials/scanner.blade.php` | Interfaz accesible de escaneo |
| `resources/css/cashier-pos.css` | Temas, foco, táctil y tamaño móvil |
| `app/Services/Cashier/PosBarcodeResolver.php` | Resolución canónica exacta, sin escrituras |
| `app/Services/Cashier/CashierService.php`, `app/Services/Products/ProductPresentationCatalog.php` | Filtro interno de raíz exacta para reutilizar el catálogo |
| `app/Http/Controllers/API/CashierController.php`, `routes/cashier.php` | Endpoint de resolución |
| `bootstrap/app.php` | Conservar espacios de scan_code |
| `package.json`, `package-lock.json` | Dependencias fijadas y lock coherente |
| `tests/Feature/Authorization/PosCameraScannerTest.php` | Resolución, permisos, alcance y precios |
| `tests/Browser/pos-camera-scanner.test.mjs` | Duplicados, concurrencia, integración y ciclo de vida |
| `tests/Browser/pos-camera-e2e.mjs`, `seed-pos-camera.php` | Prueba completa con cámara simulada y servidor real aislado |
| `tests/Fixtures/barcodes/code39-00002.svg` | Etiqueta Code 39 del generador existente |

No se requieren nuevas migraciones ni cambios a Flutter.

## Pruebas y evidencia

- Suite PHP completa: **698 pruebas, 7,773 aserciones**.
- Casos nuevos del resolvedor: **9 pruebas, 50 aserciones**. Incluyen ceros iniciales, espacios, nombres que no son códigos, desconocidos, duplicados dentro de un mismo producto agrupado, inactivos, no vendibles, precios por cliente, permisos, puntos no asignados y enlaces importados inconsistentes.
- Pruebas Node del POS: **46 pruebas** correctas, incluyendo 14 del escáner y regresiones de borradores, aislamiento del dispositivo, búsqueda, descuentos, captura y preferencias.
- Regresión de navegador existente del POS (`pos-improvements-e2e.mjs`): **6 escenarios** correctos de recuperación, precios, confirmación, modos y solicitud pública, ejecutados con la base sintética.
- Chrome con Laravel real y SQLite sintético: etiqueta SVG y fotograma de vídeo Code 39 decodificados realmente por **ZXing final**, incluyendo `00002`; cuadro blanco sin lectura; escaneo sostenido sin duplicar; retirada y repetición intencional; cola serial de lecturas diferentes rápidas; desconocidos y ambiguos; revisión de precio; persistencia del precio manual; cámara denegada con entrada manual; fallo de red sin alta; modo individual; linterna y cambio de cámara simulados; navegación y retirada del componente liberando pistas.
- Tamaños emulados: escritorio 1440 × 900, iPhone 390 × 844, iPad 768 × 1024 y 1024 × 768, Android 412 × 915. Sin desbordamiento horizontal. Baja visión con controles de al menos 64 px y tema claro explícito. Capturas revisadas visualmente en [evidencia](evidencia/).
- Vite, Pint, sintaxis JS y `git diff --check` correctos. El paquete general conserva la advertencia de tamaño de Vite.

Los flujos de cámara de esta evidencia utilizan un `MediaStream` generado desde canvas y un detector nativo simulado para controlar repeticiones y errores. La prueba independiente del SVG y una ejecución completa de vídeo → canvas → ZXing → servidor → carrito utilizan el decodificador ZXing real, con BarcodeDetector deshabilitado. **No equivalen a una prueba física con cámara o impresora.**

## Compatibilidad y límites

Se implementaron las rutas estándar para Safari iPhone/iPad, Chrome Android y webcams, con vídeo silenciado e inline, HTTPS y fallback JavaScript. **No se verificaron dispositivos físicos ni Safari real.** Falta aceptar lectura de etiquetas impresas, enfoque, distancia, orientación, iluminación, linterna real y escaneo continuo en esos dispositivos. Code 128, EAN y QR están habilitados, pero no se certificó su lectura física en esta entrega.

La ausencia se basa en cuadros sin decodificación y estabilidad; iluminación deficiente puede afectar la detección. No hay procesamiento comercial sin conexión: la resolución y las validaciones requieren servidor. Se conserva el límite compartido de solicitudes del POS y su mensaje de espera ante 429.

`npm audit --omit=dev` informa vulnerabilidades en dependencias transitivas de edición/CSS (`postcss`, `nanoid`, `source-map-js`), ajenas a ZXing. No se aplicó una actualización forzada general. No hay vulnerabilidades de ZXing señaladas en esa revisión. El seguimiento de esas dependencias queda separado de esta funcionalidad.

## Despliegue

Instalar con el lock (`npm ci`), compilar (`npm run build`) y desplegar recursos junto con controlador, servicio, rutas y configuración de middleware. No requiere migración. Si el despliegue utiliza rutas/configuración cacheadas, reconstruir esas cachés siguiendo el procedimiento habitual. El origen debe servir HTTPS y permitir cámara. Producción no fue modificada.

## Ampliación QR y formatos

El lector incorpora UPC-A, UPC-E y Data Matrix además de QR, Code 128, EAN y Code 39. El detector nativo debe cubrir todos los formatos; ZXing es el respaldo local. Escaneo continuo está activo inicialmente, con repetición explícita del último código y zoom opcional según capacidades. Consulta [etiquetas QR, flujos y comprobación física](../M07-etiquetas/qr/README.md).
