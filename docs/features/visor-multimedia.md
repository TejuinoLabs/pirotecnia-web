# Visor multimedia compartido

## Resultado y causa del problema

Las fotografías y archivos de video se presentan completos, centrados y con `object-fit: contain`. El visor calcula su tamaño con el espacio disponible y las dimensiones naturales, sin ampliar automáticamente archivos pequeños. Un video vertical no requiere pantalla completa para conservar sus proporciones.

El problema no tenía una única causa: Experiencias imponía `aspect-ratio:16/9` a su contenedor; Galería utilizaba un área horizontal independiente; Productos creaba otro reproductor con sus propias medidas; el editor y la biblioteca repetían la construcción de elementos nativos/iframes. Algunos avisos de proveedor se renderizaban siempre, incluso con reproducción válida.

## Inventario y migración

| Contexto anterior | Implementación anterior | Integración actual |
| --- | --- | --- |
| Tarjetas/detalle/comparación de experiencias y Organizador | `package-showcase.js`, diálogo `experience-player` | Adaptador hacia la colección compartida o recurso individual |
| Galería y galería del Home | `portfolio-gallery.js`, diálogo y reproductor propios | Conserva filtros, consulta de publicación, paginación y acciones comerciales; delega el contenido al visor |
| Fotografías y videos de portafolio/detalle anterior | `event-organizer.js`, `org-lightbox`, reproductor en línea | Colección mixta proyectada por el servidor y visor compartido |
| Productos públicos y detalle insertado en Catálogo | `product-content-viewer.js`, `product-media-dialog` | Conserva `bindProductContentViews` para fragmentos AJAX y utiliza una colección sin duplicar la portada |
| Administración de productos | `product-content-editor.js`, diálogo Alpine con iframe/video propios | Conserva edición y selección; delega las acciones de visualizar |
| Editor de experiencias/paquetes | `experience-editor.js`, diálogo `xee-media-viewer` | Visor compartido para los recursos del formulario, incluidos pendientes autorizados |
| Biblioteca multimedia | `website-manager.js`, creación de video/iframe dentro del formulario | Abre el visor sobre el diálogo de biblioteca; vuelve al selector sin cambiar metadatos |
| Medios pendientes del CMS | `website-manager.js`, video nativo dentro de la edición | Disparador del visor; admite objetos `blob:` locales de carga en contexto explícito |
| Videos propios del Home, eventos y cómo llegar | Elementos `video` en Blade | Componente declarativo `media-resource`, carga bajo demanda |
| Videos externos de contenido público | `website-video`, creación de reproductor en `public-site.js` | Adaptador del proveedor existente hacia el visor |
| Vistas previas privadas | Reproductores incluidos por cada página | Mismo módulo y contrato con URLs privadas autorizadas |

Se retiraron los diálogos y constructores de reproducción duplicados. Se conservan los puntos de inclusión Blade anteriores como adaptadores o comentarios de compatibilidad.

Se evaluaron y conservaron fuera de este visor: cámara de lectura de códigos del POS, PDFs/notas/recibos y sus iframes, vistas previas de páginas completas y el lienzo de simulación del Diseñador de Espectáculos. Cumplen funciones de captura, documentos o simulación interactiva; reemplazarlos por un visor de archivos alteraría su operación.

## Arquitectura

```mermaid
flowchart LR
    A[Proyección pública o privada autorizada] --> B[Adaptador del módulo]
    B --> C[mediaItem / resolveVideo]
    C --> V[MediaViewer: diálogo y navegación]
    V --> S[mountResource: un recurso activo]
    S --> I[Imagen completa]
    S --> N[Video nativo con controles]
    S --> E[Iframe oficial o enlace externo]
    V --> X[Acciones del módulo: compartir / publicación / cotizar]
```

- `resources/js/media-viewer/contract.js`: normalización, reducción del contrato, protocolos y resolución segura de proveedores.
- `resources/js/media-viewer/player.js`: fotografía/video, estados de carga, metadatos, temporizadores, eventos y liberación de recursos.
- `resources/js/media-viewer.js`: una instancia por documento, diálogo nativo, foco, scroll, navegación, gestos, zoom, pantalla completa y acciones del módulo.
- `resources/css/media-viewer.css`: estilos limitados al visor y disparador declarativo. Usa fondo azul oscuro, superficies y controles legibles; conserva foco visible y movimiento reducido.
- `resources/views/components/media-resource.blade.php`: disparador Blade con contrato escapado y alternativa sin JavaScript.
- `resources/views/components/media-viewer-config.blade.php`: publica exclusivamente los hosts de video configurados, para aplicar la misma restricción en el navegador.

No hay una nueva entidad multimedia ni dependencias de paquetes. No hay migraciones, cambios masivos de datos ni modificaciones de contratos históricos. Los cambios de backend se limitan a exponer dimensiones ya almacenadas en la proyección administrativa de la biblioteca.

## Contrato de lectura

Los adaptadores reciben las proyecciones actuales y seleccionan exclusivamente los campos del visor:

```js
{
  id: 'identidad-opaca',
  title: 'Espectáculo', alt: 'Descripción accesible', description: 'Detalle público',
  image: '/ruta-autorizada/de/la/fotografia', // o video
  video: {
    provider: 'file', // youtube | vimeo | external
    url: '/ruta-original-autorizada',
    embed: '/ruta-de-reproduccion-autorizada',
    thumbnail: '/miniatura-opcional'
  },
  width: 360, height: 640, aspect_ratio: 0.5625, duration: 3,
  available: true
}
```

Las dimensiones y duración son opcionales. La URL de reproducción y el original se validan por separado. No se copian costos, evidencias de derechos, credenciales ni otros campos ajenos a la visualización. El orden de la colección lo conserva el adaptador; el visor no consulta productos, precios ni inventarios.

Las imágenes leen `naturalWidth/naturalHeight`; los archivos nativos leen `videoWidth/videoHeight/duration` después de `loadedmetadata`. Estos metadatos permanecen en la colección de la sesión; no se persisten ni se guardan URLs privadas en almacenamiento del navegador. No se descarga un archivo completo para analizarlo en backend.

Para iframes sin dimensiones confiables se usa una medida provisional y un selector de formato —automático, vertical, horizontal, cuadrado o 4:3— que solo afecta la visualización actual. No se inventan dimensiones originales ni se escriben valores falsos en la biblioteca.

Las cargas locales del CMS pueden enviar `local_preview:true` para objetos `blob:` del mismo origen creados por el cargador. Se rechazan objetos de otro origen, `data:`, JavaScript y HTML. El visor no publica ni conserva estos objetos.

## Integración

```js
import {openMediaViewer} from './media-viewer.js';
openMediaViewer(recursosYaAutorizados, {
  index: 0,
  trigger: botonQueAbre,
  label: 'Contenido del módulo',
  actions: [{label: 'Consultar experiencia', url: rutaComercial}]
});
```

El módulo mantiene sus permisos, consulta y acciones comerciales. Galería vuelve a comprobar la publicación al abrir; una ficha retirada o fallo de consulta muestra un estado recuperable. Las acciones de publicación anterior/siguiente se mantienen separadas de anterior/siguiente **recurso** dentro de una publicación. El visor no modifica metadatos ni elimina archivos.

La alternativa declarativa para recursos individuales es:

```blade
<x-media-resource :resource="$recursoYaAutorizado" label="Ver video" />
```

## Proveedores y seguridad

Se conserva `VideoUrl` como normalizador del servidor, sin ampliar sus dominios ni introducir fetch de URLs externas desde backend.

| Proveedor | Comportamiento |
| --- | --- |
| Archivos MP4/WebM | Rutas del mismo origen o hosts HTTPS configurados; controles HTML5, `playsinline`, carga al solicitar reproducción |
| YouTube | Únicamente el iframe normalizado en `www.youtube-nocookie.com/embed/...`; controles del proveedor |
| Vimeo | Únicamente el iframe normalizado en `player.vimeo.com/video/...`; controles del proveedor |
| Google Photos/Facebook | Mensaje contextual y enlace a su plataforma; nunca se convierten en un iframe arbitrario |
| Origen no permitido/HTML/protocolo inseguro | Estado no disponible, sin crear un reproductor |

Referencias oficiales consultadas: [YouTube IFrame API](https://developers.google.com/youtube/iframe_api_reference) y [Vimeo Player API](https://github.com/vimeo/player.js/blob/master/README.md). No se agregó SDK ni se implementaron protocolos internos de mensajes, scraping o extracción de streams.

Los iframes usan sandbox y únicamente permisos de presentación/pantalla completa necesarios. No se cambia ni flexibiliza la política CSP global. El visor no hace solicitudes de metadatos a servidores externos ni introduce una superficie SSRF. Las rutas actuales siguen verificando publicación, visibilidad, archivo existente, derechos y permisos; conocer un identificador no concede acceso.

El evento de diagnóstico local `psr:media-error` contiene únicamente código de error, proveedor e identidad acotada. No incluye URL ni tokens, no manda telemetría pública a un endpoint nuevo ni registra cada evento normal de reproducción. Los fallos de autorización/servidor conservan el manejo existente de Laravel.

## Estados y ciclo de vida

Estados explícitos: inicial, cargando, disponible, carga lenta, error, proveedor externo y no disponible. Los mensajes se anuncian mediante región de estado; las advertencias de proveedor no forman parte de todos los videos. Tras 18 segundos sin completar una carga se ofrece reintentar/abrir el original.

Se monta únicamente el recurso activo. Cambiar o cerrar pausa el video, retira su fuente, desmonta iframes, cancela temporizadores y listeners, y libera imágenes pendientes. El cierre restaura foco y scroll. La limpieza es inmediata y no permite que el evento tardío de un cierre anterior desmonte un recurso recién abierto.

La pantalla completa es voluntaria y se solicita sobre una superficie interior compatible; los controles permanecen disponibles. Se conservan las opciones nativas del reproductor cuando el navegador administra su propia pantalla completa. Escape cierra el visor o permite salir de la pantalla completa del navegador según su estado.

Las flechas navegan por la colección cuando no se están usando controles de video o formularios. Los gestos horizontales se aplican a fotografías, con botones equivalentes y sin interferir con el reproductor nativo. El zoom se limita al área multimedia y se deshabilita cuando no aporta ampliación sobre el tamaño natural ya visible.

## Verificación y evidencia

Resultado: **151 pruebas PHP con 1,573 comprobaciones**, **13 pruebas Node**, compilación Vite, Pint y revisión de diferencias correctas. El recorrido Chrome terminó sin excepciones JavaScript ni cambios de inventario. También se verificó texto al 200 % sin desbordamiento horizontal.

- PHPUnit: suites de Experiencias, editor, Galería, Home, Organizador, Productos, CMS, biblioteca, páginas públicas y versiones de paquetes.
- Node: contrato de seguridad, formatos, objetos locales, carga diferida, errores tardíos, liberación de fuente, metadatos y cancelación de listeners.
- Chrome/CDP: archivos sintéticos **sin audio**, SQLite y almacenamiento aislados en `/private/tmp`; no se consultan registros del negocio.

El navegador comprueba 360×640, 640×360, 480×480 y 640×480; fotografías verticales/horizontales/cuadradas; ausencia de recorte y ampliación nativa automática; reproducción, cambio y cierre; error/reintento; cierre durante una carga; foco/scroll; gestos; pantalla completa; enlace externo; formato manual; Galería/Home; detalle y administración de Productos; editor comercial y biblioteca con diálogos anidados. También compara inventario antes/después.

[Resultado automatizado](../implementacion/visor-multimedia/evidencia/resultado.json).

Capturas:

- [Vertical en escritorio](../implementacion/visor-multimedia/evidencia/1440-video-vertical.png).
- [Horizontal](../implementacion/visor-multimedia/evidencia/1440-video-horizontal-qa.png), [cuadrado](../implementacion/visor-multimedia/evidencia/1440-video-cuadrado-qa.png), [4:3](../implementacion/visor-multimedia/evidencia/1440-video-clasico-qa.png).
- [iPad vertical](../implementacion/visor-multimedia/evidencia/1024x1366-vertical.png), [iPad horizontal](../implementacion/visor-multimedia/evidencia/1366x1024-vertical.png).
- [Teléfono de 390 px](../implementacion/visor-multimedia/evidencia/390x844-vertical.png), [412 px](../implementacion/visor-multimedia/evidencia/412x915-vertical.png), [320 px](../implementacion/visor-multimedia/evidencia/320x760-vertical.png).
- [Biblioteca](../implementacion/visor-multimedia/evidencia/1440-biblioteca.png), [producto](../implementacion/visor-multimedia/evidencia/1440-producto.png), [cargando](../implementacion/visor-multimedia/evidencia/1440-cargando.png), [error recuperable](../implementacion/visor-multimedia/evidencia/1440-error-reproduccion.png).

Reproducción de pruebas:

```sh
node --test tests/Frontend/media-viewer-*.test.mjs
npm run build
```

El fixture `tests/Browser/create-media-viewer-fixture.php` requiere cuatro muestras MP4 sintéticas en `/private/tmp/psr-media-samples/{vertical,horizontal,cuadrado,clasico}.mp4`, generadas con `ffmpeg` y `-an`, a tamaños 360×640, 640×360, 480×480 y 640×480 respectivamente. Ejemplo: `ffmpeg -f lavfi -i testsrc2=size=360x640:rate=12:duration=3 -an -c:v libx264 -pix_fmt yuv420p /private/tmp/psr-media-samples/vertical.mp4`.

Compilar el fixture con base `/qa-event-ops/` en `/private/tmp/psr-media-build`, generar su JSON con `PSR_EVENT_BUILD_PATH` apuntando a ese directorio, iniciar `tests/Browser/serve-event-operations.php` solo en `127.0.0.1:8797` con `PSR_EVENT_FIXTURE_MANIFEST` apuntando al manifiesto generado y ejecutar `node tests/Browser/media-viewer-e2e.mjs <json-del-fixture>`.

## Estándares y límites

Se aplicaron los estándares TejuinoLabs de arquitectura, seguridad, privacidad, accesibilidad, pruebas y Laravel, con el procedimiento `laravel-expert`.

Los tamaños de iPad, iPhone y Android se emularon en Chrome. No equivale a validación en Safari/iOS/Android físicos ni con VoiceOver: esa verificación queda pendiente. Los iframes externos se simularon durante la prueba para evitar depender de terceros; no se afirma reproducción real de todas las cuentas y proveedores.

El evento `load` de un iframe indica que cargó su documento, no garantiza que la plataforma permita reproducir un video privado o eliminado. Se respetan sus mensajes y controles, se conserva Abrir original y se atienden errores que el navegador puede detectar. No se intenta leer documentos entre orígenes ni evadir restricciones para diagnosticarlo.

La compilación conserva la advertencia existente por tamaño del paquete general `app`. No se ejecutó toda la suite ajena al alcance ni se realizaron despliegues.

## Archivos modificados

```text
"docs/implementacion/visor-multimedia/evidencia/1440-fotograf\303\255a-sint\303\251tica-cuadrada.png"
"docs/implementacion/visor-multimedia/evidencia/1440-fotograf\303\255a-sint\303\251tica-horizontal.png"
"docs/implementacion/visor-multimedia/evidencia/1440-fotograf\303\255a-sint\303\251tica-vertical.png"
app/Services/Website/WebsiteMediaLibrary.php
resources/css/media-viewer.css
resources/js/event-organizer.js
resources/js/experience-editor.js
resources/js/media-viewer.js
resources/js/media-viewer/contract.js
resources/js/media-viewer/player.js
resources/js/package-showcase.js
resources/js/portfolio-gallery.js
resources/js/product-content-editor.js
resources/js/product-content-viewer.js
resources/js/public-site.js
resources/js/website-manager.js
resources/views/components/media-resource.blade.php
resources/views/components/media-viewer-config.blade.php
resources/views/components/product-media-dialog.blade.php
resources/views/components/website-video.blade.php
resources/views/landing-page.blade.php
resources/views/panel/organizer/experiences/editor/dialogs.blade.php
resources/views/panel/organizer/experiences/preview-frame.blade.php
resources/views/panel/products/authoring.blade.php
resources/views/panel/website/manager/editor-media.blade.php
resources/views/public-site/home/contact.blade.php
resources/views/public-site/home/public-events.blade.php
resources/views/public-site/organizer/experiences/player.blade.php
resources/views/public-site/organizer/gallery/viewer.blade.php
resources/views/public-site/organizer/media.blade.php
resources/views/public-site/platform-layout.blade.php
resources/views/templates/adminlte.blade.php
tests/Browser/create-media-viewer-fixture.php
tests/Browser/experiences-e2e.mjs
tests/Browser/home-e2e.mjs
tests/Browser/media-viewer-e2e.mjs
tests/Browser/portfolio-gallery-e2e.mjs
tests/Feature/Website/PortfolioGalleryTest.php
tests/Feature/Website/PublicWebsitePageTest.php
tests/Frontend/media-viewer-contract.test.mjs
tests/Frontend/media-viewer-player.test.mjs
```

La documentación de esta entrega es `docs/features/visor-multimedia.md`; las capturas y el resultado reproducible están en `docs/implementacion/visor-multimedia/evidencia/`.
