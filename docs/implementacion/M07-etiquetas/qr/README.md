# Etiquetas QR y lectura unificada del POS

## Uso

En **Catálogo → Etiquetas y códigos de barras**, selecciona productos y presentaciones. Elige Code 39 (compatibilidad), Code 128, QR o ambos. «Ambos» imprime dos etiquetas separadas por copia, una de cada formato, con el mismo SKU. No imprime ambos símbolos dentro de una etiqueta.

QR y Code 128 contienen **únicamente el SKU existente de la presentación**, como texto exacto: `0523480123`. Si el producto no tiene presentaciones registradas, se usa su SKU existente. No se crean productos, presentaciones, referencias ni movimientos. Code 39 conserva la precedencia histórica de código de barras registrado/importado/referencia. Un lector externo USB/Bluetooth sigue entrando por el campo de búsqueda del POS.

«Tamaño de etiqueta QR» ofrece 10, 15, 20, 25 y 30 mm cuadrados. Las plantillas QR iniciales imprimen solo el símbolo, sin texto ni líneas de corte. «Micro» designa la etiqueta de 10 mm; el símbolo es QR convencional, no la simbología Micro QR. Para personalizar, ajusta el tamaño QR y abre las medidas avanzadas. Los textos de producto, presentación y SKU se pueden mostrar u ocultar independientemente; el nombre del producto continúa visible en la selección aunque no se imprima.

El tamaño QR **incluye la zona blanca de cuatro módulos por lado**. Se elige la versión más pequeña que admite el texto; para el SKU numérico de diez dígitos es versión 1, corrección M, 21 módulos de contenido y 29 incluyendo zona libre. Negro sobre blanco, sin decoraciones ni deformación. Para reducir el riesgo, empezar con 20 mm a 300 DPI y validar la impresión real.

| Tamaño QR | Puntos/módulo a 203 DPI | A 300 DPI | A 600 DPI |
|---|---:|---:|---:|
| 10 mm | 2.76 | 4.07 | 8.15 |
| 15 mm | 4.13 | 6.11 | 12.22 |
| 20 mm | 5.51 | 8.15 | 16.29 |
| 25 mm | 6.89 | 10.18 | 20.36 |
| 30 mm | 8.27 | 12.22 | 24.44 |

Valores para versión 1; textos más largos generan más módulos y reducen estos valores. Se recomienda al menos cuatro puntos por módulo. La advertencia por resolución baja permite continuar tras revisión; una combinación geométrica incompatible bloquea impresión y PDF. La resolución declarada debe corresponder a la impresora. Los módulos vectoriales no se redondean al píxel ni se cambia la medida física para ocultar advertencias. Ningún tamaño garantiza lectura con toda cámara, superficie o impresora.

Los cambios inválidos conservan la última vista válida claramente identificada. No se pueden imprimir hasta corregirlos. La vista ampliada comparte el mismo SVG. Imprimir al **100 %, sin ajustar al papel**, sin encabezados/pies del navegador; comprobar con regla. Las etiquetas internas continúan sin sustituir identificación obligatoria ni etiquetado de seguridad.

Las plantillas previas conservan Code 39 al carecer del nuevo campo `format`. Guardar como nueva o duplicar no sobrescribe otra plantilla. Actualizar exige la confirmación existente y la revisión vigente. No requiere migración nueva.

## Arquitectura y decisiones

- `ProductLabelCode`: BaconQrCode **3.1.1** para la matriz QR y Picqer Barcode Generator **3.3.1** para Code 128. Dependencia transitiva: `dasprid/enum` 1.0.7. Compatibles con PHP 8.5; versiones fijadas en Composer lock. Se conserva el generador Code 39 existente. Referencias: [BaconQrCode](https://github.com/Bacon/BaconQrCode), [Picqer](https://github.com/picqer/php-barcode-generator).
- `ProductLabelService`: consulta existente, validación del identificador según formato y de sus propietarios, combinación de medidas, avisos DPI y expansión de copias. QR/128 requieren SKU existente; Code 128 admite ASCII imprimible. QR admite hasta 255 bytes UTF-8 sin controles. No normaliza ni reemplaza el valor.
- `ProductLabelLayout`: esquema compartido de rangos, presets y cuadrícula en mm. Las medidas individuales y las combinaciones incompatibles son errores distintos.
- `ProductLabelRenderer`: una secuencia vectorial en mm para SVG/impresión y PDF nativo CPDF. La matriz completa se rellena en **una operación** en ambos formatos para evitar juntas blancas por antialias entre cuadrados contiguos. No se superponen módulos ni se altera su tamaño. Si la etiqueta QR ocupa todo el rectángulo se omite la línea de corte para no contaminar la zona libre.
- `product-labels.js` y las vistas existentes: formato, tamaños, DPI, textos opcionales; conservan selección múltiple, cantidades, plantillas, pantalla completa y validación accesible.
- `pos-barcode-decoder.js`: se evaluó el ZXing instalado (`@zxing/browser` 0.1.5 y `@zxing/library` 0.21.3). Su lector UPC-E experimental no superó la prueba con un símbolo válido. Se sustituyó por **`zxing-wasm` 3.1.9**, ZXing-C++ para navegador, y se retiraron esas dos dependencias antiguas. [Documentación del lector](https://github.com/Sec-ant/zxing-wasm). El módulo lector y su WASM (~959 kB, ~416 kB comprimido) se cargan al abrir cámara, se cachean y se sirven mediante Vite desde la aplicación. No se usa el CDN predeterminado de la biblioteca. Si no se puede cargar, se detienen los tracks y queda el ingreso manual. `BarcodeDetector` se usa únicamente si admite **todos** los formatos solicitados, incluyendo Code 39; de lo contrario ZXing local. Una falla nativa también activa ese respaldo.
- `PosBarcodeResolver` sigue como autoridad común del escaneo, conservando presentación exacta, permisos, precios y punto de venta. El resultado pasa por el `add` existente del carrito y sus revisiones; no hay carrito ni búsqueda de productos paralelos para QR. Se agregó `scan_format` validado para reconocer la equivalencia física UPC-A/EAN-13 únicamente en campos de códigos de barras, con detección de propietarios ambiguos; SKU, QR y referencias se comparan exactamente. El formato se conserva en la cola y la repetición explícita. El texto de UPC-E se obtiene de su metadato compacto porque ZXing-C++ expande el texto genérico a EAN-13.

```mermaid
flowchart TD
    A[Seleccionar productos y presentaciones] --> B[Leer SKU o código histórico]
    B --> C[Validar propietario e identificador existente]
    C --> D[Elegir formato, tamaño, textos y DPI]
    D --> E[Codificar matriz QR o barras]
    E --> F[Validar zona libre, textos y papel]
    F -->|Incompatible| G[Errores en español y última vista válida]
    F -->|Válido| H[Secuencia vectorial en mm]
    H --> I[Vista SVG y documento imprimible]
    H --> J[PDF CPDF sin rasterizar]
```

## Cámara, permisos y flujo

Formatos de lectura configurados: QR, Code 128, Code 39, EAN-13, EAN-8, UPC-A, UPC-E y Data Matrix. Leer una simbología no crea una asociación: el contenido debe coincidir exactamente con un identificador registrado. No se abren enlaces QR, no se eliminan ceros ni se convierte a número. Las reglas de precios e inventario continúan siendo las del POS. UPC-A puede ser reportado como su EAN-13 equivalente: el resolver consulta ambas representaciones únicamente como códigos de barras. Si pertenecen a registros distintos, rechaza la lectura ambigua. Esta equivalencia no modifica datos ni amplía la comparación de un QR/SKU.

Abrir el lector solicita cámara trasera preferida por `getUserMedia`, en HTTPS o localhost. Se puede elegir cámara, activar linterna o zoom **si el navegador y el dispositivo exponen la capacidad**. Si fallan, aparece explicación y sigue disponible el ingreso manual. Escaneo continuo está activo inicialmente; se respeta la preferencia explícita del usuario. No cambia la política de guardar carrito.

Se requieren dos lecturas estables. Un símbolo estacionario no vuelve a agregarse por paso del tiempo: debe desaparecer y reaparecer de forma estable, o el usuario debe pulsar «Agregar otra unidad del último código». La repetición usa el mismo resolver y reglas del carrito. Las lecturas distintas pendientes se serializan, con un máximo de ocho; los errores no reejecutan adiciones ya confirmadas. Una revisión de precio pausa cámara hasta concluir y respeta el resultado real del carrito.

```mermaid
flowchart TD
    A[Abrir escáner] --> B[Permiso y cámara trasera preferida]
    B -->|Error| C[Mensaje en español e ingreso manual]
    B --> D[Detector completo o ZXing local]
    D --> E[Leer imagen en memoria local]
    E --> F[Presencia estable y control de repetición]
    F --> G[Resolver identificador en servidor]
    G -->|Desconocido o ambiguo| H[Explicar sin modificar carrito]
    G -->|Reconocido| I[Flujo existente de agregar]
    I --> J[Confirmación visual y sonido opcional]
    J --> E
```

```mermaid
sequenceDiagram
    actor Persona
    participant Lector
    participant Resolver as PosBarcodeResolver
    participant POS as Carrito existente
    Persona->>Lector: Presentar QR o barras
    Lector->>Lector: Decodificar y filtrar detección repetida
    Lector->>Resolver: Identificador textual y contexto del POS
    Resolver->>Resolver: Autorización, propietario y presentación
    Resolver-->>Lector: Producto y opción de precio existente
    Lector->>POS: add con presentación exacta
    opt Revisión necesaria
        POS-->>Persona: Diálogo existente de precio o inventario
        Persona->>POS: Confirmar o cancelar
    end
    POS-->>Lector: Agregado o rechazado
    Lector-->>Persona: Resultado real, último producto y cámara continua
```

```mermaid
stateDiagram-v2
    [*] --> Cerrado
    Cerrado --> Solicitando: Abrir
    Solicitando --> Leyendo: Permiso y decodificador listos
    Solicitando --> Manual: Sin permiso o cámara
    Leyendo --> Resolviendo: Código estable
    Resolviendo --> Leyendo: Agregado o mensaje de error
    Resolviendo --> Revision: Diálogo del POS
    Revision --> Leyendo: Terminar revisión
    Manual --> Resolviendo: Escribir identificador
    Leyendo --> Cerrado: Cerrar, ocultar página o navegar
    Resolviendo --> Cerrado: Cerrar o destruir componente
    Solicitando --> Cerrado: Cancelar; detener stream tardío
    Cerrado --> [*]: Desconectar observadores y listeners
```

Se conserva `wire:ignore`, control de instancia, cancelación de consultas y limpieza de tracks en cierre, pérdida de visibilidad, navegación Livewire, `pagehide` o desmontaje. No se suben ni guardan imágenes. Preferencias locales contienen opciones, no fotogramas ni códigos. El último código se mantiene solo durante la sesión abierta y se borra al cerrar. El servidor sigue validando todo identificador.

## Compatibilidad y comprobación física pendiente

Destinos: Safari en iPhone/iPad, Chrome en Android y escritorio con cámara, permisos y contexto seguro. ZXing-C++ con WebAssembly evita depender exclusivamente de BarcodeDetector. Se necesita soporte WebAssembly y acceso al archivo `.wasm` del build. La disponibilidad real de linterna y zoom varía según navegador, cámara y versión. Las pruebas Chrome con cámara simulada verifican el flujo de software; **no prueban hardware ni Safari físico**.

Checklist para cada iPhone/iPad y versión de Safari disponible:

- Abrir por HTTPS. Denegar permiso, ingresar SKU manual y comprobar carrito conservado. Autorizar después desde ajustes del navegador y reabrir.
- Imprimir QR de 10, 15 y 20 mm con SKU `0523480123` y distintas presentaciones. Medir lado y zona libre, al 100 %, en el papel y a los DPI reales. Revisar nitidez, adhesivo, superficie curva, reflejos y contraste.
- Leer cada tamaño, con luz buena y baja. Documentar dispositivo/iOS, impresora/DPI, papel, distancia, tamaño y resultado. Empezar por 20 mm; si 10 mm falla, ampliar.
- Alternar QR y Code 128/Code 39 ya registrados. Comprobar presentación y precio exactos. Probar desconocidos, QR con URL y colisiones; nunca abrir enlaces ni modificar carrito en rechazo.
- Mantener símbolo quieto: una sola adición. Retirarlo, reintroducirlo y usar repetición explícita: una adición por intención. Cambiar de código rápidamente.
- Probar permisos, cámara frontal/trasera, capacidades ausentes, zoom/linterna cuando existan, rotación vertical/horizontal, teclado manual, lector USB/Bluetooth y modo de baja visión.
- Cancelar diálogos de revisión; cerrar cámara, cambiar de pestaña y navegar Livewire. Confirmar indicador de cámara apagado y carrito intacto. Reabrir sin instancias ni tracks duplicados.

## Verificación reproducible

Ejecutar desde la raíz del repositorio. Los fixtures usan bases SQLite sintéticas nuevas en `/private/tmp`, nunca la base operativa.

```sh
php85 -d memory_limit=512M vendor/bin/phpunit --no-progress
node --test tests/Browser/pos-*.test.mjs
npm run build
PSR_FIXTURE_DB=/private/tmp/qr-labels-nuevo.sqlite php85 tests/Browser/seed-product-labels.php
PSR_FIXTURE_DB=/private/tmp/qr-labels-nuevo.sqlite php85 -S 127.0.0.1:8797 -t public tests/Browser/serve-pos-improvements.php
# En otra terminal:
node tests/Browser/product-label-configuration.test.mjs http://127.0.0.1:8797 /private/tmp/qr-config-evidencia
node tests/Browser/product-label-qr.test.mjs http://127.0.0.1:8797 /private/tmp/qr-ui-evidencia
PSR_FIXTURE_DB=/private/tmp/qr-labels-nuevo.sqlite php85 tests/Browser/render-product-qr.php /private/tmp/qr-vector
# Entorno Python de pruebas con pymupdf, numpy y zxing-cpp:
python tests/Browser/validate-product-qr.py /private/tmp/qr-vector
```

Para POS, crear otro fixture con `seed-pos-camera.php`, servirlo mediante el mismo router en el puerto 8798 y ejecutar `node tests/Browser/pos-camera-e2e.mjs http://127.0.0.1:8798 /private/tmp/qr-pos-evidencia`. El flujo final decodifica un QR real desde vídeo simulado y pasa por resolver HTTP y carrito; también conserva la prueba de cámara Code 39. El harness comprueba limpieza, revisión de precios, lecturas serializadas, permiso denegado y temas/tamaños. Para regenerar los SVG sintéticos: `php85 tests/Browser/generate-label-code-fixtures.php`.

Los PDF/SVG se rasterizan a 203, 300 y 600 DPI y se decodifican con un lector independiente, comprobando papel en mm, valor exacto, zona libre y ambos formatos. Esto valida geometría y codificación; no garantiza impresión, óptica o lectura física.


## Archivos y resultados de esta implementación

Servicios: `app/Services/Products/ProductLabelCode.php`, `ProductLabelLayout.php`, `ProductLabelService.php`, `ProductLabelRenderer.php` y `app/Services/Cashier/PosBarcodeResolver.php`. Dependencias: `composer.json`, `composer.lock`, `package.json` y `package-lock.json`.

Interfaz: `resources/js/product-labels.js`, `pos-barcode-decoder.js`, `pos-camera-scanner.js`, `pos-scanner.js`; vistas `resources/views/panel/products/labels.blade.php`, `label-sheet.blade.php` y `resources/views/panel/cashier/partials/scanner.blade.php`.

Regresión: `tests/Feature/Products/ProductLabelPrintingTest.php`, `tests/Feature/Authorization/PosCameraScannerTest.php`, `tests/Browser/product-label-qr.test.mjs`, `pos-camera-scanner.test.mjs`, `pos-camera-e2e.mjs`, `seed-pos-camera.php`, `render-product-qr.php`, `validate-product-qr.py`, generadores y SVG sintéticos en `tests/Fixtures/barcodes`. La prueba de navegador decodifica los ocho formatos con imágenes reales, además del recorrido QR/cámara/HTTP/carrito. Los scripts de generación de formatos EAN/UPC/Data Matrix requieren `zxing-cpp` solo en el entorno Python de pruebas.

Despliegue habitual: instalar las dependencias de Composer del lock y generar/publicar **todo** `public/build` mediante `npm ci && npm run build`, incluido `assets/zxing_reader-*.wasm`. No se requiere migración de base nueva. Si existe una CSP propia, debe permitir cargar WASM desde el mismo origen. No se modifican permisos de producción ni límites de PHP del servidor.

Verificado en desarrollo: **707 pruebas PHP / 8,833 aserciones**, **50 pruebas Node**, compilación Vite y Pint. La suite PHP completa requiere 512 MB en este entorno (consumo observado ~216 MB); con 128 MB se agotó memoria durante otra prueba PDF. No se alteró configuración del servidor. Pasaron los recorridos Chrome de validación anterior y configuración QR, sin desbordamiento en escritorio, iPad vertical/horizontal y teléfono, persistencia de plantillas y vista ampliada. La matriz de impresión pasó **36 combinaciones** de seis diseños (cinco tamaños QR y ambos formatos) × PDF/SVG × 203/300/600 DPI. Se inspeccionaron las páginas y capturas generadas. Safari/impresión física siguen sujetos al checklist anterior.
