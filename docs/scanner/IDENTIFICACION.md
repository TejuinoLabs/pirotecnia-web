# Identificación de productos con cámara

## Alcance y causas verificadas

El lector anterior analizaba el fotograma completo reducido a 960 píxeles: la guía era decorativa y no limitaba el decodificador. `ScanPresence` aceptaba dos observaciones sin un mínimo temporal; existían una cola de lecturas y un callback `process` que terminaba llamando a `add` del POS. Esto permitía seleccionar códigos vecinos y vinculaba la cámara a operaciones comerciales.

El nuevo módulo es de **solo lectura**. No recibe callbacks para modificar carritos, pedidos, precios, pagos ni existencias. El módulo no agrega productos directamente. El POS dispone de un [consumidor opcional para decoración y accesorios](INTEGRACION_POS.md); Inventario conserva la consulta de solo lectura. Hay una entrada independiente en **Inventario → Identificar productos**, URL `/inventory/identify`, permiso `products.view`. La página y el endpoint comprueban el permiso en servidor. Las denegaciones explícitas se respetan. No requiere permisos de venta ni de precios.

## Componentes y archivos

| Responsabilidad | Archivo en `resources/js/product-identification/` |
|---|---|
| Adquirir, configurar y liberar cámara | `CameraManager.js` |
| Normalizar esquinas y formatos; fallback | `QRCodeDecoder.js` |
| Recorte real y transformación cover/espejo | `RegionOfInterest.js` |
| Estabilidad, ambigüedad y rearme | `ScanValidator.js` |
| Transiciones permitidas | `ScannerStateMachine.js` |
| Contrato de consulta independiente | `ProductResolver.js` |
| Resolución serial, historial y revisión | `ScanSession.js` |
| Ciclo de fotogramas y ciclo de vida del DOM | `ScannerUI.js` |

`pos-scanner.js` adapta la interfaz Alpine existente al módulo. Su consumidor POS opcional se documenta por separado y permanece fuera del motor de identificación. `pos-camera-scanner.js` conserva una exportación de compatibilidad sin callback de transacciones. `product-identification-page.js` monta la misma interfaz en Inventario. Se mantiene el tema oscuro, controles de 48 px, foco visible, anuncios accesibles, texto grande y las preferencias de baja visión existentes del POS. No se desactiva el zoom del navegador.

Servidor: `ProductIdentificationController`, `ProductIdentifierLookup`, rutas en `inventory_api.php` y `web.php`, autorización por acción en `AuthorizationBoundary`. `PosBarcodeResolver` reutiliza el mismo buscador exacto de identidades; conserva sus verificaciones comerciales existentes para sus consumidores anteriores. El identificador compartido nunca calcula precios ni crea productos.

## Contrato de integración

```js
import {ScannerUI} from './resources/js/product-identification/ScannerUI.js';
const scanner = new ScannerUI({
    video, guide, root,
    resolve: async (code, signal, format) => lookupReadOnly(code, signal, format),
    state: updateAccessibleInterface,
    feedback: playIdentificationSignal,
    config: {stableDetectionMs: 400, minimumMatchingObservations: 3,
        sameCodeRearmAbsenceMs: 500, removalObservations: 3},
});
await scanner.open();
// La revisión se limita al historial temporal, sin autorizar operaciones externas.
scanner.review('verified'); // o not_found / rejected
scanner.close();
scanner.destroy(); // al desmontar la vista
```

El transporte `GET /inventory/operations/products/identify` o `GET /api/products/identify` recibe `scan_code` como **cadena exacta** y `scan_format` (`exact`, `ean_13`, `upc_a`, `upc_e`). Reutiliza SKU, QR, códigos de presentación y referencias importadas. Solo los campos de barras participan en equivalencias UPC/EAN. Nunca normaliza un SKU ni abre enlaces. Responde `recognized`, `unknown`, `ambiguous` o `blocked`. La proyección contiene nombre, presentación, SKU, estado activo y motivo de revisión; no contiene precios ni campos para agregar al carrito. Respuestas privadas `no-store`.

## ROI y validación

La guía cuadrada se mide contra el rectángulo real del video con `object-fit:cover`. El recorte se transforma a píxeles nativos conservando su resolución y se vuelve a medir cada fotograma, sin estirar ni reducir arbitrariamente la imagen. Se contempla espejo mediante `RegionOfInterest`; la interfaz actual no refleja el video. Un cambio de geometría durante la decodificación invalida el resultado y reinicia la estabilidad.

Se procesa un fotograma por vez; no se decodifica durante consulta o revisión. La siguiente observación se programa 120 ms después de completar la anterior, evitando promesas superpuestas. El canvas se reutiliza. El motor existente ZXing-C++/`zxing-wasm` 3.1.9 se mantiene con binario local. No se agregaron dependencias. Si el API nativo no cubre los formatos requeridos o falla, se usa ese fallback. Ambos adaptadores devuelven esquinas, payload y formato. Se solicitan hasta dos símbolos: dos resultados, incluso del mismo texto, son ambiguos. Se exige el contorno íntegro dentro del recorte, más margen; para QR se reserva una zona silenciosa conservadora de cuatro módulos estimada con 21 módulos mínimos.

Se exigen **400 ms y tres observaciones consecutivas** del mismo identificador. Los parámetros pueden aumentarse al construir el módulo; no pueden bajarse de los mínimos de seguridad. Un error, código parcial, cambio o ambigüedad reinicia el candidato. El código aceptado queda enclavado, independientemente del tiempo transcurrido. Para rearmarlo hacen falta al menos tres observaciones de ausencia durante 500 ms; una excepción de decodificación nunca cuenta como ausencia. No hay cola de lecturas rápidas ni reintentos automáticos de consultas fallidas. Las consultas se pueden repetir manualmente sin efectos persistentes.

**Límite óptico:** una secuencia prolongada de imágenes sin códigos legibles puede parecer una retirada. El software no puede probar presencia física durante oclusión, reflejo o desenfoque prolongado. Validar el rearme con el catálogo real; un fallo breve aislado no rearma.

## Revisión de operador e inventario

Toda identificación muestra nombre, presentación y SKU y queda pendiente de revisión física. Los productos con `requires_document_review` muestran un motivo específico; los demás también requieren revisión conservadora: un grupo del catálogo no acredita ausencia de regulación. El operador elige **Verificado físicamente**, **No localizado** o **Rechazar identificación**. Ninguna elección ajusta stock ni autoriza una venta. La revisión pendiente se conserva tras una interrupción/reinicio de cámara dentro de la sesión.

La cámara permanece abierta; tras revisar, continúa buscando. Se conservan las últimas 100 identificaciones con hora, identificador de operación y resultado de revisión en memoria. Cerrar y abrir inicia otra sesión y no repite resultados anteriores. No existe auditoría persistente de esas revisiones: los conteos o ajustes formales continúan en su módulo autorizado.

## Cámara y compatibilidad

Se solicita cámara trasera con resolución ideal 1920×1080. El navegador decide la cámara física: sus nombres no permiten identificar de forma fiable la lente principal en todos los dispositivos; el operador puede cambiarla. Autofoco continuo, zoom y linterna se aplican solo si el dispositivo declara soporte; un fallo opcional no impide identificar. La selección de cámara requiere permiso y HTTPS/localhost. En iOS algunas capacidades y vibración no están disponibles. El sonido puede requerir interacción y permiso de reproducción. La consulta al servidor requiere conexión y sesión válida, aun cuando la decodificación sea local. El lector no promete funcionamiento sin conexión en una PWA sin caché del binario/aplicación.

Cerrar, navegar, desmontar el DOM o cambiar de cámara detiene las pistas. Ocultar la página o interrumpir la pista pausa la sesión y exige reactivar la cámara. Las generaciones y los AbortController invalidan permisos, consultas y resultados de fotogramas antiguos. El `finally` de una consulta vieja no libera el bloqueo de una nueva.

## Arquitectura

```mermaid
flowchart LR
    Operator[Operador] --> UI[ScannerUI]
    UI --> Camera[CameraManager]
    Camera --> Video[Video local]
    Video --> ROI[RegionOfInterest]
    ROI --> Decoder[QRCodeDecoder]
    Decoder --> Native[BarcodeDetector]
    Decoder --> WASM[ZXing local]
    Decoder --> Session[ScanSession]
    Session --> Validator[ScanValidator]
    Session --> Machine[ScannerStateMachine]
    Session --> Resolver[ProductResolver]
    Resolver --> Endpoint[Consulta autorizada de solo lectura]
    Endpoint --> Lookup[ProductIdentifierLookup]
    Session --> History[Historial temporal y revisión física]
```

## Máquina de estados

```mermaid
stateDiagram-v2
    [*] --> IDLE
    IDLE --> INITIALIZING_CAMERA: abrir
    INITIALIZING_CAMERA --> SEARCHING: cámara lista
    INITIALIZING_CAMERA --> ERROR: permiso o cámara
    SEARCHING --> VALIDATING_STABILITY: candidato dentro del ROI
    VALIDATING_STABILITY --> SEARCHING: ausencia o cambio
    VALIDATING_STABILITY --> AMBIGUOUS_CODE: varios o parcial
    AMBIGUOUS_CODE --> SEARCHING: imagen despejada
    VALIDATING_STABILITY --> CANDIDATE_DETECTED: 400 ms y 3 observaciones
    CANDIDATE_DETECTED --> RESOLVING_PRODUCT
    RESOLVING_PRODUCT --> AWAITING_REVIEW: identificador exacto
    RESOLVING_PRODUCT --> ERROR: desconocido o red
    ERROR --> SEARCHING: siguiente observación válida
    AWAITING_REVIEW --> SUCCESS: verificado, no localizado o rechazado
    SUCCESS --> SEARCHING
    SEARCHING --> WAITING_FOR_CODE_REMOVAL: código aceptado todavía visible
    WAITING_FOR_CODE_REMOVAL --> SEARCHING: ausencia confirmada
    SEARCHING --> PAUSED: interrupción u ocultar
    PAUSED --> INITIALIZING_CAMERA: reactivar
    INITIALIZING_CAMERA --> AWAITING_REVIEW: revisión pendiente
    SEARCHING --> CLOSED: cerrar
    AWAITING_REVIEW --> CLOSED: cerrar
    RESOLVING_PRODUCT --> CLOSED: abortar e invalidar respuesta
    CLOSED --> INITIALIZING_CAMERA: nueva sesión
```

Las transiciones de pausa, cierre y reinicio son posibles desde todos los estados activos; se omiten algunas aristas en el diagrama para facilitar su lectura. El motor rechaza transiciones de procesamiento inválidas.

## Verificación reproducible

- `node --test tests/Browser/pos-camera-scanner.test.mjs`: geometría cover, rotación/espejo, estabilidad, duplicados, rearme, fallos, consultas seriales, revisiones e interrupciones, privacidad del adaptador.
- `php85 artisan test --compact --filter='ProductIdentificationTest|PosCameraScannerTest'`: consulta real autorizada, proyección sin precios, cadenas exactas, equivalencias, desconocidos/ambiguos, productos inactivos, cero cambios de inventario/ventas y página web real. SQLite en memoria.
- `npm run build`.
- `node tests/Browser/pos-camera-e2e.mjs`: Chrome sin interfaz, servidor loopback propio, interfaz Blade real con Alpine y transporte/cámara sintéticos. Decodifica una composición QR real con el WASM compilado, comprueba ROI y tamaños desktop/tablet/teléfono, permisos, revisión, ciclo de vida y ausencia de cambios al carrito. Las capturas/resultados se escriben en `/private/tmp/psr-identification-browser` o la ruta indicada como argumento. No usa la base local ni producción.

No se han medido tiempos ópticos en dispositivos físicos. El umbral de 400 ms no equivale a un tiempo total garantizado: se suma decodificación y consulta. Las pruebas sintéticas no acreditan alcance de lectura de códigos impresos de 20–30 mm.

## Validación física pendiente

- [ ] iPhone Safari, iPad Safari, Android Chrome, escritorio y PWA instalada: conceder/denegar/revocar permiso, salir y regresar a la aplicación.
- [ ] Vertical/horizontal, teclado abierto, texto grande, zoom de navegador al 200 %, VoiceOver/TalkBack y teclado físico.
- [ ] Catálogo impreso con QR de 20, 25 y 30 mm, códigos vecinos y dos códigos dentro de la guía.
- [ ] Buena iluminación, contraluz, sombras, reflejos, movimiento y desenfoque; comprobar zona silenciosa completa.
- [ ] Mantener el mismo QR 10 segundos: una identificación; retirar >500 ms y volver: una adicional; probar pérdidas breves y prolongadas.
- [ ] Identificar diez productos distintos; anotar exactitud, duplicados, falsas identificaciones y tiempo total.
- [ ] Revisar manualmente productos regulados, inactivos, desconocidos y presentaciones con SKU de ceros iniciales.
- [ ] Probar cámara principal/frontal, zoom, linterna y autofoco con y sin soporte declarado.
- [ ] Red lenta, pérdida de respuesta, cambio de cámara durante consulta, cierre/reapertura y navegación: ningún resultado obsoleto ni efecto comercial.
- [ ] Medir mediana/p95 de identificación, exactitud, falsos positivos, duplicados y consumo sostenido de CPU/batería. Registrar dispositivo, navegador, distancia, tamaño y luz.

## Resultados de esta entrega

- Pruebas del motor JavaScript: **19 aprobadas**.
- Laravel: **16 pruebas y 119 aserciones aprobadas** (identificación y regresión del resolvedor existente).
- Chrome con cámara/transporte sintéticos: rechazo de códigos competidores, identificación estable, rearme intencional, revisión, conservación del carrito, permiso denegado con entrada manual, cierre con consulta pendiente y liberación de cámara.
- Cinco tamaños emulados sin desbordamiento horizontal: 1440×1000, 768×1024, 1024×768, 390×844 y 844×390. No son pruebas físicas de iOS o Android.
- ZXing-C++ real: un QR central identificado con esquinas válidas y un vecino fuera del ROI ignorado. Las imágenes usadas son sintéticas.
- `npm run build` aprobado; conserva el aviso de bundle principal mayor de 500 kB. Esta primera entrega no añadió paquetes ni migraciones; la integración POS posterior añade una clasificación explícita, descrita en su documento.
- Pint y `git diff --check` aprobados para los archivos aplicables.

[Resultados de navegador](evidence/results.json), [escritorio](evidence/desktop.png), [tableta vertical](evidence/ipad-portrait.png), [teléfono](evidence/phone.png).

Archivos de integración modificados: `resources/js/{app,pos-scanner,pos-camera-scanner,pos-barcode-decoder}.js`, `resources/css/cashier-pos.css`, vistas `panel/cashier/{index,partials/scanner}`, `panel/inventory/{identify,workspace-navigation}`, `routes/{web,inventory_api}.php`, `AuthorizationBoundary.php`, `PosBarcodeResolver.php`. Se retiró el antiguo `pos-scan-presence.js`, reemplazado por `ScanValidator`. Las nuevas clases, endpoint y pruebas se describen arriba. El documento anterior del escáner queda marcado como histórico.
