# Galería audiovisual pública

## Comportamiento

`/galeria` presenta el portafolio realizado, separado del escaparate comercial de `/paquetes`. Conserva el logotipo, la navegación y los tokens de marca de la landing; su tarjeta y visor se comparten con la vista previa del Home, con estilos delimitados a estas superficies públicas.

La portada utiliza la fotografía pública del evento destacado/más reciente que tenga una imagen autorizada. En móvil se solicita la miniatura; en escritorio se utiliza la imagen completa. Sin fotografías se mantiene un fondo de marca, sin inventar espectáculos. «Explorar galería» desplaza al contenido respetando movimiento reducido.

Las categorías principales proceden de tipos de evento con publicaciones públicas. Año y categoría secundaria proceden del contenido disponible; destacados se ofrece únicamente cuando hay alguno. Los formatos son Todo, Fotos y Videos: una publicación mixta pertenece a ambos filtros. Las opciones se combinan, se reflejan en la URL y se conservan al paginar, volver con el navegador o cerrar el visor. Los años se calculan con el adaptador SQL correspondiente a SQLite/MySQL.

El listado mantiene HTML indexable y enlaces/formulario GET utilizables sin JavaScript. Con JavaScript solicita el mismo endpoint con `Accept: application/json`, sustituye únicamente los resultados y anuncia su cantidad. Cancela consultas anteriores, evita duplicados en curso, muestra skeletons y permite reintentar sin perder la selección. Una galería vacía ofrece Experiencias; una búsqueda vacía ofrece limpiar filtros.

La cuadrícula tiene tres columnas en escritorio, cuatro en pantallas amplias, dos en tablet/móvil y una por debajo de 360 px. Reserva proporciones, utiliza lazy loading y miniaturas con alternativas responsive. Las tarjetas enlazan a la URL pública original. No se descarga ningún video al cargar el listado.

## Visor e integración

El visor usa `dialog` nativo: foco contenido, cierre por Escape/botón y devolución del foco a la tarjeta. Se navega entre publicaciones con botones, flechas o gestos horizontales; al llegar a un extremo puede solicitar la página filtrada contigua. Cada publicación permite cambiar entre sus fotografías y videos.

Al abrir cada publicación se vuelve a consultar su URL pública para comprobar que sigue publicada. Los reproductores se crean tras pulsar Reproducir; los archivos locales utilizan controles nativos. Se retiran y detienen al cerrar/cambiar de publicación/salir de la página. YouTube/Vimeo utilizan los proveedores normalizados existentes; enlaces de proveedores no embebibles abren su página. Los fallos ofrecen un mensaje y la publicación permite reintentar. Compartir usa Web Share cuando existe; copiar utiliza Clipboard con alternativa al enlace visible.

«Quiero un espectáculo similar» lleva al Organizador existente con `similar=<id>`. Este conserva `organizer[portfolio_id]` y el tipo de celebración disponible. Solo preselecciona un paquete cuando la unión de las asociaciones singulares y múltiples del evento contiene una única referencia con ficha publicada, y el visitante no eligió otro modo. Ante ambigüedad o ficha oculta mantiene la personalización; no infiere paquetes por títulos. No copia datos del cliente del evento, no genera solicitudes ni cotizaciones automáticamente y conserva el cálculo comercial existente.

## Fronteras y archivos

- `PortfolioGallery`: consultas y proyección pública; reutiliza `CommercialContent` y sus relaciones. Carga medios/assets/tipos anticipadamente y pagina de doce en doce. Las consultas de navegación/portada se omiten en actualizaciones JSON.
- `OrganizerController`: validación de filtros, respuestas HTML/JSON, lectura del visor e integración con el Organizador.
- `gallery.blade.php` y parciales `gallery/results` y `gallery/viewer`: estructura semántica, formularios/enlaces y estados.
- `portfolio-gallery.css` y `portfolio-gallery.js`: presentación y mejora progresiva con estado único. Registrados en Vite, sin dependencias nuevas ni cambios globales de navegación.
- `portfolio.blade.php`: conserva la página individual y agrega imagen Open Graph y `ImageObject`/`VideoObject` dentro de sus datos estructurados, escapados para contexto de script.
- `CommercialContent`: corrige exclusivamente la URL de videos de biblioteca adjuntos al portafolio; las rutas de Experiencias y las vistas previas privadas conservan su frontera.

`GET /galeria/video/{media}` sirve únicamente archivos MP4/WebM de biblioteca cuando el vínculo es público, su portafolio sigue publicado, el asset mantiene derechos confirmados, no está archivado y existe el archivo. Conserva las respuestas parciales HTTP para reproducción. La autorización se comprueba también al acceder directamente al archivo. Las fotos reutilizan su ruta pública actual con comprobación de publicación/visibilidad. No se serializan modelos de eventos, rutas privadas ni evidencias de derechos.

No hay migraciones, publicaciones automáticas, modificaciones de credenciales, cambios de inventario ni cambios de contratos móviles. Solo se leen registros existentes. Se aplican los estándares TejuinoLabs de seguridad, accesibilidad, pruebas, consultas Eloquent y refactor incremental, junto con la habilidad `laravel-expert`.

## Verificación reproducible

```sh
php artisan test tests/Feature/Website/PortfolioGalleryTest.php tests/Feature/Website/CommercialOrganizerTest.php tests/Feature/Website/OrganizerFlowTest.php tests/Feature/Website/ExperienceManagementTest.php
PSR_RUN_MYSQL_TESTS=1 php artisan test tests/Integration/PortfolioGalleryMysqlTest.php
npx vite build
```

- PHPUnit/SQLite: **45 pruebas, 462 aserciones**, incluidas siete pruebas nuevas de galería. Fotos, videos, contenido mixto, filtros combinados, paginación, estados vacíos, validación, escape de contenido, URLs canónicas, exclusión de privados, retiro de publicación, video local/Range, derechos revocados e integración inequívoca/ambigua con el Organizador.
- MySQL estricto: **1 prueba, 7 aserciones**, en un esquema aleatorio desechable protegido por `DisposableMysqlDatabase`; comprueba filtros, `YEAR`, categorías y exclusión de borradores/ocultos. La conexión inicial dentro del sandbox fue bloqueada por permisos; la ejecución autorizada con acceso al MySQL local pasó.
- Pint, comprobaciones sintácticas de JavaScript y `git diff --check`.
- Vite: build correcto. Persiste la advertencia previa del proyecto sobre chunks grandes del panel; no corresponde al bundle de galería.

El recorrido de `tests/Browser/portfolio-gallery-e2e.mjs` utiliza Chrome y la base SQLite sintética creada por `create-portfolio-gallery-fixture.php`. No utiliza registros de negocio, proveedores reales ni audio: su video es una pantalla de color silenciosa. El helper base requiere compilar antes a un directorio de `/private/tmp`; el servidor de pruebas es `serve-event-operations.php`, enlazado a loopback. Los manifiestos con claves de prueba permanecen fuera del repositorio y no forman parte de la evidencia.

La evidencia y el resultado JSON se guardan en [galeria-audiovisual/evidencia](../implementacion/galeria-audiovisual/evidencia). El recorrido comprueba ausencia de videos solicitados al inicio, filtros sin navegación completa, contexto conservado, paginación/Back, skeletons, fallo de conexión/reintento, fotos, reproducción local explícita, cierre y foco, teclado, gestos, referencias del Organizador y ausencia de modificaciones de inventario. Captura 1440, 768, 390 y 320 px; duplica los tamaños de texto del contenido para comprobar desbordamiento horizontal. Los recursos QA son sintéticos y nunca se agregan al portafolio de negocio.

## Límites

No se inventan duraciones: el modelo actual de portafolio/biblioteca no almacena este dato, por lo que las tarjetas indican Video y no un tiempo ficticio. No se consulta un proveedor externo para obtenerlo. La reproducción de contenido de terceros depende de sus restricciones y de la conexión; se mantiene acceso a la publicación/proveedor.

El recorrido automatizado comprueba teclado, foco, objetivos táctiles, reducción de movimiento en código y vistas responsive, pero no sustituye una revisión manual con VoiceOver/TalkBack ni acredita por sí solo una auditoría WCAG completa. Compartir depende de las capacidades y permisos del navegador.

No se despliega ni se modifica la base de negocio. El contenido real, sus derechos y su publicación continúan gestionándose desde el panel existente.
