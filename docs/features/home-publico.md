# Home público: composición editorial y navegación híbrida

## Resultado

El Home adapta la propuesta `Propuesta_Home_Pirotecnia_San_Rafael.html` al stack y contenido existente. No importa sus imágenes incrustadas, su marca provisional, datos ficticios, modales de demostración ni disponibilidad simulada.

El orden principal es portada, accesos rápidos, servicios/experiencias, galería autorizada si existe, Nosotros, responsabilidad, planeación/disponibilidad, beneficios vigentes si existen, preguntas frecuentes, contacto y footer. Los testimonios registrados quedan dentro de Nosotros; las reseñas públicas de celebraciones son desplegables dentro de Planeación. Se conservan historia, misión, visión, valores, cobertura, fundación registrada, testimonios, indicaciones para llegar, colaboradores, reconocimientos publicados, horarios, establecimientos, departamentos, redes y enlaces legales. La historia completa utiliza un desplegable nativo para reducir longitud sin retirar texto del HTML.

El H1 conserva el eslogan oficial «Detonando Emociones». El mensaje de portada del CMS se mantiene como texto editorial complementario y su vista previa continúa siendo editable sin reemplazar el eslogan. La portada usa su fotografía publicada; como alternativa reutiliza una foto pública de la galería. Sin fotografía utiliza un fondo institucional. Los videos de portada quedan silenciados y bajo controles manuales, sin autoplay ni descarga anticipada.

Los accesos completos son Organizar una celebración, Explorar el catálogo y Consultar una fecha. El catálogo respeta su interruptor público existente; no se habilita automáticamente. «Mi evento» permanece en el encabezado y footer, sin una cuarta tarjeta redundante.

Los servicios registrados se muestran en tarjetas. Si no existen servicios publicados, se reutilizan categorías activas y fichas publicadas de Experiencias, con nombres, descripciones y fotografías autorizadas. Se omiten imágenes de fallback marcadas como ilustrativas para el Home. No se crea otro administrador ni se infieren precios o servicios nuevos.

## Navegación y componentes

`public-header.blade.php` mantiene un único árbol de navegación. «Tu evento» pasa a llamarse «Mi evento» y el CTA principal se separa del menú desplegable para permanecer visible en móvil. En el catálogo pequeño se conserva el control de carrito como prioridad existente. El indicador de selección es únicamente un borde dorado; se elimina el subrayado adicional.

El servidor determina el estado de rutas independientes, incluidos detalles de Galería/Experiencias/Catálogo. En el Home, `public-navigation.js` combina IntersectionObserver y lecturas de posición programadas con requestAnimationFrame. Solo Inicio/Nosotros/Servicios/Contacto se asocian con secciones. Al visualizar accesos, galería, seguridad, planeación, beneficios u otras áreas sin correspondencia, elimina el estado activo en lugar de marcar Inicio o una página independiente.

Los enlaces internos conservan anclas y funcionan sin JavaScript. Con mejora progresiva hay desplazamiento suave, compensación de altura mediante ResizeObserver, foco en encabezados, control temporal del indicador durante el desplazamiento programático, interrupción por interacción manual, historial/anclas directas y movimiento reducido. El menú móvil conserva Escape, cierre al seleccionar enlaces y controles accesibles.

La vista previa de Galería usa la misma tarjeta Blade y el mismo `dialog`/JavaScript que `/galeria`. `HomePresentation` combina hasta tres publicaciones autorizadas del portafolio y contenido ya publicado de la galería del CMS. Los identificadores se mantienen separados: número de portafolio frente a `contenido-<id>` del CMS. No se mueve, publica ni convierte ningún registro. En vistas previas privadas los enlaces de medios conservan su endpoint administrativo y no se activan como publicaciones públicas del visor.

`GET /galeria/contenido/{content}` adapta únicamente una entrada que figure en la proyección pública actual del CMS. El visor vuelve a comprobar esa proyección al abrir, igual que hace con el portafolio. No devuelve modelos, rutas de disco, evidencia de derechos ni datos de clientes. Las fotografías y videos conservan los endpoints autorizados existentes. Los contenidos CMS sin asociación de evento no inventan un tipo de celebración o un paquete: su acción dirige al Organizador normal. Las publicaciones del portafolio conservan su referencia `similar`.

## Administración y consulta de fechas

Nosotros admite ahora una fotografía institucional desde **Mi sitio web → Contenido web → Información general**, con el selector/carga de biblioteca existente. Se reutilizan versiones, revisión, confirmación de derechos y publicación del CMS; editar el borrador no cambia la imagen pública. El servidor admite únicamente imágenes para esta sección y rechaza videos de archivo o biblioteca. El Home muestra el logotipo oficial mientras no exista fotografía institucional publicada.

La consulta de disponibilidad pide el mes al endpoint público existente y muestra exclusivamente el estado de la fecha seleccionada. Tiene carga, cancelación de consultas obsoletas, prevención de duplicados en curso, mensajes de error y reintento conservando el dato. No crea solicitudes, reservas ni bloqueos y no revela conteos, recintos o agenda privada. Conserva los estados y reglas actuales, incluidos cancelados/rechazados que liberan su fecha. Tras una consulta se puede abrir el Organizador con la fecha elegida.

Sin JavaScript, el formulario GET abre `/disponibilidad?date=AAAA-MM-DD`. El calendario acepta este parámetro opcional para mostrar el mes correspondiente; las URLs anteriores con `month` siguen funcionando y tienen prioridad si llegan ambos parámetros.

Promociones se consulta con el servicio actual para las ubicaciones banner y section, se unifica por ID y se renderiza una sola sección compacta. Se conservan la personalización, la verificación y las restricciones sobre artículos/servicios no regulados. Se oculta cuando el servicio no devuelve beneficios publicables. No cambia el cálculo de descuentos ni la elegibilidad.

## Archivos principales

- `HomePresentation.php`: composición de fuentes públicas existentes y adaptación del CMS a la tarjeta/visor compartidos.
- `WebsitePageController.php`: entrega la composición del Home y conserva SEO/cabeceras existentes.
- `PublicWebsiteController.php` y `routes/web.php`: lectura pública verificada del contenido CMS de Galería.
- `WebsitePlatformController.php`: compatibilidad GET de fecha con el calendario existente.
- `PublicWebsiteService.php`, `WebsiteContentService.php`, editor general y editor de medios: fotografía institucional dentro del flujo actual, sin tablas nuevas.
- `landing-page.blade.php` y parciales `public-site/home`: estructura, contenido autorizado, formularios y navegación del footer.
- `public-header.blade.php`, `public-navigation.js`, `public-site.css`: navegación híbrida compartida y encabezado compacto.
- `home.css`, `home.js`: presentación específica y consulta de fecha; entradas propias en Vite.
- Parcial compartido `organizer/gallery/card`, `portfolio-gallery.js`, `portfolio-gallery.css`: reutilización en ambas superficies, identificadores de CMS y estilos oscuros delimitados a su contenedor. Se preservan las mejoras de Galería.
- `website-preview.js`: edición del mensaje de portada sin sobrescribir el eslogan.

Se aplicaron los estándares TejuinoLabs de refactor incremental, seguridad, accesibilidad, consultas y pruebas de Laravel, con la habilidad `laravel-expert`. No hay dependencias nuevas, migraciones, cambios de reglas financieras ni contratos móviles.

## Verificación

```sh
php -d memory_limit=512M vendor/bin/phpunit tests/Feature/Website/HomeExperienceTest.php tests/Feature/Website/PublicWebsitePageTest.php tests/Feature/Website/WebsiteCmsTest.php tests/Feature/Website/WebsiteManagerTest.php tests/Feature/Website/CommercialOrganizerTest.php tests/Feature/Website/PortfolioGalleryTest.php tests/Feature/Website/WebsitePlatformTest.php
npx vite build
```

**97 pruebas y 1072 aserciones correctas.** Incluyen cinco pruebas nuevas del Home: estructura/identidad, foto institucional y rechazo de videos, galería del CMS y retiro de publicación, beneficios únicos y consulta sin JavaScript sin reservas. Las pruebas de navegación existentes se actualizaron para verificar el CTA exterior y `aria-current="location"` del Home; se mantiene la comprobación de árbol único y destinos entre páginas.

Pint, sintaxis de JavaScript/PHP y `git diff --check`. La primera ejecución agrupada con 128 MB agotó memoria al optimizar imágenes en una prueba existente del CMS. Se repitió el proceso de PHPUnit con 512 MB, sin modificar la configuración de la aplicación, hasta completar la suite.

El recorrido `tests/Browser/home-e2e.mjs` usa Chrome y `create-home-fixture.php` sobre una nueva SQLite temporal, con datos y recursos sintéticos. Verifica clic y scroll manual, anclas/offset, rutas independientes y sus detalles, menú móvil, visor CMS/Escape/foco, beneficios únicos, ausencia de videos solicitados al inicio, disponibilidad y error/reintento, texto duplicado y movimiento reducido. Comprueba que inventario permanezca igual y que no haya excepciones JavaScript.

La [evidencia visual](../implementacion/home-publico/evidencia) incluye escritorio de 1440 px, tablet de 768 px y teléfonos de 390 y 320 px. Las capturas de secciones conservan su posición de desplazamiento. La referencia QA no corresponde a eventos, instalaciones ni ofertas reales y no se incorpora al contenido de negocio.

### Hallazgos independientes en la suite ampliada

Al ejecutar también `DynamicPromotionsTest` hubo dos fallos. Ambos se reprodujeron por separado en una copia de **HEAD anterior a estos cambios**, extraída a `/private/tmp`, con autoload/configuración de aplicación aislados y SQLite de pruebas:

1. `test_products_unknown_regulated_or_requiring_documents_are_excluded`: una aserción espera descuento cero y obtiene 100 centavos.
2. `test_promotion_workspace_renders_only_the_requested_task`: espera el campo `configuration[product_ids][]` en la pantalla del editor.

La comprobación de baseline terminó con dos fallos y doce aserciones. No se cambió ni se omitió ninguno para declarar éxito de la suite ampliada. Estos casos quedan pendientes de investigación en Promociones; este trabajo conserva sus servicios, reglas y editor. No se concluye de estas pruebas aisladas un impacto específico en producción.

## Auditoría visual y límites

Se revisaron jerarquía editorial, botones de tamaño natural, tarjetas, menús, fotografía institucional, indicadores, foco visible, anclas y disposición móvil. No se observaron desbordamientos horizontales en los tamaños probados. La selección del menú es única; en una vista previa de galería dentro del Home no se activa la ruta Galería. Las condiciones legales y de seguridad continúan en el HTML.

No se certifican métricas reales de LCP/CLS/INP ni conformidad WCAG completa: quedan para medición en un entorno representativo y revisión manual con lectores de pantalla. La auditoría automatizada usa contenido sintético y no sustituye la aprobación empresarial de fotografías/textos. Las imágenes reales deben seleccionarse/publicarse mediante los controles de derechos existentes; no se publicaron recursos del prototipo.

Se mantiene la advertencia previa de Vite sobre el tamaño del bundle general del panel. No se despliega ni se modifica la base de negocio.
