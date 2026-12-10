# Pruebas y criterios de aceptación — sitio público

> Actualización del administrador, 2026-12-08: [CMS, segunda iteración](CMS_ITERACION_2.md). El sitio ahora lee una revisión publicada independiente del borrador; aprobación y publicación son acciones distintas. Los resultados fechados el 2026-12-07 corresponden a la primera iteración.

Fecha: 2026-12-07. Estado: EN_VALIDACION. Pruebas PHP/build y comprobaciones Chrome con estados vacío, multimedia y CMS aprobadas; aceptación editorial y canales físicos pendientes. Los resultados se registran a partir de evidencia real.

## Entorno y límites

Pruebas Laravel en SQLite aislado, usuarios y contenido sintéticos; no se escriben eventos, datos editoriales o ventas en la base de trabajo/producción. Build con dependencias ya instaladas. La comparación anterior consulta el sitio remoto existente; la posterior renderiza la implementación local con fixtures. Una captura de Chrome a tamaño iPhone/iPad/Android es emulación y no una prueba de Safari, iOS, Android físico o lector de pantalla.

## Matriz funcional

| ID | Escenario | Resultado esperado | Resultado actual |
| --- | --- | --- | --- |
| PUB-QA-01 | Inicio sin CMS instalado o sin publicaciones | Página institucional segura, sin datos ficticios ni error por calendario ausente | Aprobado sin publicaciones mediante PublicWebsitePageTest; fallback sin tabla comprobado en código, no prueba independiente de instalación sin esquema. |
| PUB-QA-02 | Borrador o registro en review | No aparece en HTML, SEO, galería, sitemap o descarga pública | Aprobado: drafts/review/archived fuera de proyección y medios404; borradores fuera de HTML/sitemap. |
| PUB-QA-03 | Publicación sin evidencia/confirmación/alt aplicable | Validación 422, no publicación parcial | Aprobado: confirmación/evidencia/alt requeridos; rollback no guarda registro ni archivo nuevo. |
| PUB-QA-04 | Medio válido y publicación aprobada | Vista y archivo públicos limitados a contenido editorial | Aprobado multipartHTTPJPEG→WebP2400 y variantes640/1280 públicas con publicación explícita. |
| PUB-QA-05 | Archivar/despublicar | Se retira contenido y descarga; conserva registro/auditoría | Aprobado: archived/review retiran proyección y medios/variantes devuelven404; archivo privado conservado. |
| PUB-QA-06 | Usuario anónimo o sin settings.manage intenta gestionar | Denegación del servidor y ausencia de escritura | Aprobado: endpoints y servicio deniegan usuario sin permiso; preview anónimo redirige a login. |
| PUB-QA-07 | Edición con revisión obsoleta | Conflicto recuperable; no sobrescribe cambios ajenos | Aprobado: revisión antigua o cambio de sección produce validación sin sobrescritura. |
| PUB-QA-08 | Archivo ejecutable/SVG/PDF o MIME no permitido | Rechazo; no exposición arbitraria de archivos | Aprobado caso SVG y whitelist del servicio; formatos fuera de lista no se almacenan como medios públicos. |
| PUB-QA-09 | URL javascript/privada, HTML en texto | Rechazo o escape; sin ejecución ni enlaces internos privados | Aprobado javascript: rechazado por HTTP/servicio; HTML de SEO/legal escapado; evidencia/ruta privada no proyectadas. |
| PUB-QA-10 | Contacto y campos no confirmados | Solo 3121034666/valores aprobados; dirección/correo/horarios ocultos | Aprobado: contacto confirmado y ausencia de CDMX/teléfono provisional en HTML; no campos no configurados. |
| PUB-QA-11 | Legales pendientes/publicados | Estado temporal noindex o documento revisado, rutas compatibles | Aprobado: 503/noindex en pendientes, 200 documento aprobado, slug arbitrario404; texto de plantilla ausente. |
| PUB-QA-12 | /catalogo | 301 a /#eventos; sin PDF 2025 ni mapa de muestra | Aprobado: 301 /#eventos. |
| PUB-QA-13 | Canonical/OG/JSON-LD/sitemap/robots | URLs institucionales; sin info empresarial inventada ni tokens | Aprobado: canonical fijo con Host ajeno, OG, JSON-LDOrganization sin dirección/rating, XML válido/robotsprivados. |
| PUB-QA-14 | Datos privados existentes | No aparecen precios, existencias, clientes, empleados o eventos por consulta automática | Aprobado: evento con cliente/recinto confidenciales no aparece; proyección editorial con allowlist. |
| PUB-QA-15 | Contratos y PDFs de cliente anteriores | Conservan autenticación/token y no se agregan a sitemap | Aprobado regresiones PublicContractTest/MobileEventPdfTest dentro de suite 47/585; rutas no añadidas al sitemap. |
| PUB-QA-16 | Historial editorial | Actor/acción/revisión antes/después visibles según permiso; evidencia no pública | Aprobado: auditoría por actor/acción y render de historial; evidencia y revisiones ausentes en proyección pública. |
| PUB-QA-17 | Video de portada y galería | Controles manuales, reproducción válida sin autoplay; sin alterar el estado del contenido | Aprobado test PHP de portada con video; WebM de prueba reproduce/pausa en Chrome sin error/autoplay. No certifica todos los códecs/dispositivos. |

## Matriz visual

| Tamaño de referencia | Antes | Después | Comprobaciones |
| --- | --- | --- | --- |
| Escritorio 1280×800 | [Antes](evidencia/antes/escritorio.png) | [Después](evidencia/despues/escritorio.png), [completa](evidencia/despues/escritorio-completo.png) | scrollWidth 1280, sin desbordamiento. |
| iPad vertical 768×1024 | [Antes](evidencia/antes/ipad-vertical.png) | [Después](evidencia/despues/ipad-vertical.png), [completa](evidencia/despues/ipad-vertical-completo.png) | Antes scrollWidth791; después768, corregido desbordamiento de23px. |
| iPad horizontal 1024×768 | [Antes](evidencia/antes/ipad-horizontal.png) | [Después](evidencia/despues/ipad-horizontal.png), [completa](evidencia/despues/ipad-horizontal-completo.png) | scrollWidth1024, sin desbordamiento. |
| iPhone 390×844 | [Antes](evidencia/antes/iphone.png) | [Después](evidencia/despues/iphone.png), [completa](evidencia/despues/iphone-completo.png) | scrollWidth390, sin desbordamiento. |
| Android 412×915 | [Antes](evidencia/antes/android.png) | [Después](evidencia/despues/android.png), [completa](evidencia/despues/android-completo.png) | scrollWidth412, sin desbordamiento. |
| Reduced motion/teclado inicial | No comprobado | Media emulate reduce y Tab al enlace de salto aprobados en runner | Recorrido ampliado de menú/FAQ y galería aprobado; reflow a 320 px aprobado; lector de pantalla/zoom real pendientes. |

Antes de marcar verificado: abrir todas las capturas, comprobar contenido real y registrar consola/medidas. No declarar accesibilidad integral a partir de una captura. Realizar Tab/Shift+Tab, Enter, Escape, activación de menú/FAQ/filtros y regreso de foco; probar enlaces institucionales/legales reales.

## Criterios de aceptación

- [x] Siete destinos institucionales accesibles y compatibles dentro del alcance de teclado/navegador comprobado, sin checkout ni reservas públicas automáticas.
- [x] Hero claro, compacto y administrable, con fallback honesto cuando no hay medios autorizados.
- [x] Datos provisionales y afirmaciones sin respaldo retirados de la presentación pública.
- [x] CMS con permisos, estados, evidencia, historial y separación de los datos operativos.
- [x] Galería únicamente con registros publicados y medios adecuados; vacío sin muestras ajenas.
- [x] Disponibilidad ficticia retirada; no se divulga calendario privado.
- [x] SEO y enlaces coherentes; documentos pendientes no aparentan aprobación.
- [x] Build y pruebas pertinentes aprobados, resultados negativos y revisión optimista cubiertos; concurrencia MySQL no certificada.
- [x] Capturas comparativas y multimedia a cinco tamaños emulados, editor a dos tamaños, controles de teclado y reflow a 320 px comprobados.
- [ ] Aceptación humana, dispositivos físicos/Safari/lector de pantalla, zoom real y rendimiento de campo pendientes; reflow a 320 px no los sustituye.
- [x] Pendientes de propietario/despliegue/dispositivos informados; no falsificar terminado.

**Alcance automatizado local: COMPLETADO. Estado global: EN_VALIDACION**, hasta aceptación editorial/humana y publicación oficial. No se despliega ni se carga contenido oficial por este resultado.

## Resultados y evidencia

### Navegador, primera pasada

Runner: `node tests/Browser/public-website.test.mjs <URL> <directorio> [--before]`. Compara producción `https://pirotecniasanrafael.com` con render local `http://127.0.0.1:8794/`. Evidencia reproducible: [antes/resultados.json](evidencia/antes/resultados.json) y [despues/resultados.json](evidencia/despues/resultados.json). En cinco viewports: un h1, canonical institucional, sin enlaces href=#, sin iframe ni app.js administrativo, sin teléfono provisional y sin desbordamiento horizontal. Teclado inicial (Tab al salto) y preferencia de movimiento reducido aprobados.

Esta primera pasada utiliza el estado sin publicaciones multimedia (`images: []`). No acredita todavía el comportamiento visual con galería/hero/video cargados; ese escenario se comprueba en la pasada multimedia documentada más abajo. Las pruebas de módulos ERP anteriores no cuentan automáticamente como pruebas ejecutadas para este sitio.


### PHP, build y formato

Comando final informado por el integrador:

```sh
php85 -d memory_limit=512M vendor/bin/phpunit tests/Feature/Website tests/Feature/Authorization/PanelNavigationTest.php tests/Feature/Events/PublicContractTest.php tests/Feature/Events/MobileEventPdfTest.php tests/Feature/Setup/SetupWizardTest.php
```

Resultado final: **47 pruebas / 585 aserciones aprobadas**. La última regresión verifica portada con video manual, controles y sin autoplay. Incluye las **13 pruebas / 78 aserciones** de `WebsiteCmsTest` (no sumarlas de nuevo) y las regresiones de navegación, contratos de cliente, PDF móvil y asistente. Las pruebas CMS cubren borrador mínimo, publicación/evidencia, proyección limitada, retirada de medios/variantes, limpieza en rollback, revisión optimista/sección inmutable, autorización HTTP/servicio/preview, historial, URL/telefono/SVG, unicidad, subida multipart real, WebP/srcset/dimensiones y orientación EXIF6. PHP utiliza SQLite y almacenamiento de pruebas; no acredita concurrencia MySQL ni ejecución en producción.

`npm run build`: aprobado. El Vite instalado ejecutado fue **5.4.21**; `package.json` solicita `^7.3.1`. No se actualizaron dependencias por este incremento. Esta diferencia de entorno se registra y no se disfraza como validación sobre Vite7. Assets públicos: CSS 21.61 KB (gzip 4.74 KB), JS 1.27 KB (gzip 0.62 KB). El aviso del bundle administrativo app de aproximadamente528KB es ajeno a la entrada pública y no se carga en la portada. No son métricas Core Web Vitals. Pint final aprobado sobre 13 archivos; `node --check` aprobado en dos archivos JavaScript y `git diff --check` aprobado.

### Aislamiento de la evidencia visual

Se detectó que `artisan serve` con recarga no preservaba las variables de entorno del fixture como se esperaba; el render podía quedar sin el contenido multimedia preparado. Se corrigió la estrategia de aislamiento. La comprobación final utilizó router dedicado, SQLite de prueba y assets Vite compilados, sin archivo hot ni dependencia del servidor de desarrollo. No considerar la ausencia de fixtures como una comprobación exitosa de galería. Los resultados iniciales sin imágenes conservan su valor únicamente para el estado vacío.

### Administración editorial — Chrome

`node tests/Browser/public-website-admin.test.mjs`: dos tamaños, 1280×800 y 390×844, con Blade real, SQLite `:memory:`, usuario administrador ficticio y WebP diagnóstico. El helper `tests/Browser/render-public-website-admin.php` renderiza la página existente y no escribe contenido en producción. [Resultados](evidencia/admin/resultados.json).

| Tamaño | Encabezado | Página completa | Medio en borrador |
| --- | --- | --- | --- |
| Escritorio | [Captura](evidencia/admin/escritorio.png) | [Completa](evidencia/admin/escritorio-completo.png) | [Preview](evidencia/admin/escritorio-medio-borrador.png) |
| Teléfono | [Captura](evidencia/admin/telefono.png) | [Completa](evidencia/admin/telefono-completo.png) | [Preview](evidencia/admin/telefono-medio-borrador.png) |

Comprobaciones aprobadas: sin overflow, campos dentro del viewport, formatos de archivo visibles, estado draft, preview privado cargado con descripción y cambios pendientes Alpine al editar. Se detectaron y corrigieron dos regresiones visuales del editor: conversión móvil de tabla a tarjetas con texto poco legible, desactivada para esta tabla; barra sticky de acciones que tapaba el primer campo, sustituida por flujo normal. La tabla dispone de región enfocada/etiquetada para desplazamiento. Las seis capturas finales fueron inspeccionadas por el responsable frontend. El helper PHP pasó Pint `--test`.

Esta comprobación de navegador usa un fixture renderizado y no acredita por sí sola la persistencia del submit: esa persistencia, autorización y subida HTTP se cubren en las pruebas PHP. No se realizaron cargas de contenido oficial en producción.

### Publicación multimedia — comprobación extendida

El runner se repitió con `tests/Browser/serve-public-website.php` y la base SQLite temporal preparada mediante `tests/Browser/seed-public-website-preview.php`. Estos helpers fijan expresamente conexión/base/almacenamiento de prueba, generan registros mediante `WebsiteContentService`, y utilizan assets compilados en lugar de `public/hot`. La fixture publica gráficos diagnósticos sintéticos, FAQ/documento legal/reseña ficticios y mantiene un borrador confidencial fuera de la vista. Nada de ello es contenido oficial ni se guarda en la base de trabajo.

[Resultados multimedia](evidencia/multimedia/resultados.json): los cinco viewports conservan un h1, canonical institucional, ancho de documento igual al viewport y tres imágenes cargadas con alt. Filtros de categoría, restablecimiento y selección conservada al cambiar orientación aprobados. Teclado comprobado: Tab al enlace de salto, Enter abre menú, Escape cierra/restaura foco y Enter abre FAQ. Reduced motion emulado aprobado. Un WebM sintético de un segundo, sin audio, cargó y se reprodujo/pausó con `readyState:4`, sin error ni autoplay; no prueba todos los códecs, videos reales o canales móviles.

| Tamaño | Primer viewport | Página completa |
| --- | --- | --- |
| Escritorio | [Multimedia](evidencia/multimedia/escritorio.png) | [Completa](evidencia/multimedia/escritorio-completo.png) |
| iPhone de referencia | [Multimedia](evidencia/multimedia/iphone.png) | [Completa](evidencia/multimedia/iphone-completo.png) |
| Android de referencia | [Multimedia](evidencia/multimedia/android.png) | [Completa](evidencia/multimedia/android-completo.png) |
| iPad vertical | [Multimedia](evidencia/multimedia/ipad-vertical.png) | [Completa](evidencia/multimedia/ipad-vertical-completo.png) |
| iPad horizontal | [Multimedia](evidencia/multimedia/ipad-horizontal.png) | [Completa](evidencia/multimedia/ipad-horizontal-completo.png) |

Se inspeccionaron los cinco primeros viewports multimedia: titular, acciones y navegación legibles, sin superposición ni overflow. El medio de prueba incluye texto gráfico que puede recortarse por el encuadre cover decorativo de portada; no es una fotografía oficial ni representa la selección editorial final. El encuadre de medios reales debe revisarse al cargarlos. Los bytes observados corresponden a recursos locales del sitio y variantes WebP solicitadas, sin bundle administrativo; no equivalen a medición Core Web Vitals.


En la última pasada multimedia se corrigió una regresión real: las imágenes de galería se estiraban demasiado en alto por la regla de la rejilla. Ahora usan `height:auto` y `object-fit:contain`; el runner verifica que la altura de miniatura no supere su ancho. El encuadre decorativo cover de la portada es independiente y puede recortar el gráfico diagnóstico, por diseño. El JSON final incorpora diez resultados: cinco viewports y comprobaciones de filtros/rotación, WebM, recursos compilados locales, reflow a 320 px y teclado/reduced motion. No se denomina zoom real a la comprobación de reflow.


### Habilitación local del editor

Después de las pruebas aisladas se verificó explícitamente `APP_ENV=local`, MySQL en `127.0.0.1` y ausencia de la tabla editorial. Se ejecutó únicamente `php85 artisan migrate --path=database/migrations/2026_12_22_000001_create_website_contents.php --force`: aprobada en MySQL local. La comprobación posterior encontró la tabla con **cero registros** y el contacto público aprobado. No se ejecutaron otras migraciones, no se importaron fixtures ni se modificaron registros históricos; producción permanece sin despliegue/migración. El CMS local ya puede abrirse desde Configuración → General → Sitio web público con `settings.manage`.


## Segunda iteración del CMS — 2026-12-08

**Implementación y verificación automatizada local: COMPLETADAS (PUB-08–11).** La aceptación editorial y productiva permanece en PUB-07. Esta sección sustituye los resultados del administrador anteriores para el nuevo flujo; los resultados de la primera iteración se conservan como evidencia histórica.

El mismo comando PHP documentado arriba aprobó **57 pruebas / 696 aserciones**, sin sumar ejecuciones parciales. [Salida PHPUnit](evidencia/cms-v2/phpunit.txt). Se verificaron borrador incompleto, mensajes por sección/campo y enlaces, corrección de portada hasta publicación real por HTTP, conservación de la versión pública y sus medios durante edición, invalidación de aprobación, identidad/fechas de servidor, permisos, evidencia específica, vista previa privada, recuperación sin reutilizar aprobación, retiro explícito, conflictos y migración histórica. SQLite y discos de prueba aislados; no certifica concurrencia MySQL.

**Navegador:** `tests/Browser/render-public-website-admin.php` renderiza Blade real con usuario sintético y SQLite en memoria; `tests/Browser/public-website-admin.test.mjs` comprueba Chrome mediante CDP. Se aprobaron tres estados (borrador con medio, errores de portada, revisión aprobada) por cada tamaño: **15 escenarios / cinco tamaños**. [Resultados medidos](evidencia/cms-v2/despues/resultados.json).

| Tamaño | Borrador | Errores por campo | Revisión aprobada |
| --- | --- | --- | --- |
| Escritorio 1280×800 | [Captura](evidencia/cms-v2/despues/escritorio-gallery.png) | [Captura](evidencia/cms-v2/despues/escritorio-errors.png) | [Captura](evidencia/cms-v2/despues/escritorio-approved.png) |
| Teléfono 390×844 | [Captura](evidencia/cms-v2/despues/telefono-gallery.png) | [Captura](evidencia/cms-v2/despues/telefono-errors.png) | [Captura](evidencia/cms-v2/despues/telefono-approved.png) |
| Android 412×915 | [Captura](evidencia/cms-v2/despues/android-gallery.png) | [Captura](evidencia/cms-v2/despues/android-errors.png) | [Captura](evidencia/cms-v2/despues/android-approved.png) |
| iPad vertical 768×1024 | [Captura](evidencia/cms-v2/despues/ipad-vertical-gallery.png) | [Captura](evidencia/cms-v2/despues/ipad-vertical-errors.png) | [Captura](evidencia/cms-v2/despues/ipad-vertical-approved.png) |
| iPad horizontal 1024×768 | [Captura](evidencia/cms-v2/despues/ipad-horizontal-gallery.png) | [Captura](evidencia/cms-v2/despues/ipad-horizontal-errors.png) | [Captura](evidencia/cms-v2/despues/ipad-horizontal-approved.png) |

Comparación anterior: [escritorio](evidencia/cms-v2/antes/escritorio.png), [teléfono](evidencia/cms-v2/antes/telefono.png). Se conservan capturas completas y de diálogos junto a las principales; las 15 principales se inspeccionaron visualmente. No hubo desbordamiento horizontal. Se verificaron enlaces de errores, navegación adaptativa, foco sobre la barra persistente, Enter/Escape del diálogo, guardado antes de cambiar sección, conservación al rotar, acción explícita al enviar y consentimiento nuevo al modificar una revisión aprobada. Se corrigió la barra que cubría el último enlace del menú; ahora se ajusta al ancho del contenido y reserva espacio al pie.

El navegador intercepta el envío únicamente en el fixture diagnóstico para inspeccionar campos y acción; la persistencia y los controles de servidor se prueban por HTTP en PHPUnit. No se presenta como recorrido browser-servidor productivo de extremo a extremo. Los tamaños iPad/Android/teléfono son emulados, sin certificación Safari, hardware ni lector de pantalla.

`npm run build` aprobado con Vite instalado5.4.21, sin actualización de dependencias: CSS del CMS8.90KB (gzip2.12); CSS público21.61KB (gzip4.74), JS público1.27KB (gzip0.62). Sigue el aviso existente de bundle administrativo531.92KB; no lo carga el sitio público. Pint aprobado sobre14 archivos; `node --check` de editor/runner y `git diff --check` aprobados.

Esquema MySQL local verificado **ya aplicado**: un registro editorial y dos revisiones históricas reconstruidas, sin publicaciones activas. Se obtuvo respaldo privado antes de comprobarlo. No se cargaron fixtures ni se aprobaron/publicaron contenidos oficiales en esa base; sin despliegue ni migración productiva. [Consolidado](evidencia/cms-v2/verificacion-final.json).

Criterios verificados: validación específica, separación borrador/publicación, aprobación del servidor, conservación de auditoría, recuperación autorizada, navegación sin pérdida, adaptación y permisos. Pendientes de aceptación independiente: contenido oficial, producción, concurrencia MySQL, Safari/dispositivos físicos, lector de pantalla y zoom real. Un archivo nuevo puede requerir reselección tras un POST rechazado por el navegador; un guardado válido conserva el medio en servidor.
