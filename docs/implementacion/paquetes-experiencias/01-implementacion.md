# Paquetes y experiencias: implementación

## Resultado

`/paquetes` funciona como escaparate comercial sobre las fichas existentes. Se conserva la separación respecto de `Package`, el organizador, el catálogo público y la operación de eventos. No se crearon paquetes, precios ni fotografías en la base operativa; los registros utilizados para pruebas son sintéticos y aislados.

- Encabezado comercial compacto con imagen autorizada, reproducción opcional y acceso al organizador.
- Categorías del catálogo `event_types`, filtro inmediato con URL compartible, carga, error y reintento que conservan resultados y selección. El servidor sigue entregando HTML completo para visitas directas.
- Tarjetas con portada, nombre, resumen, tipos recomendados, características, precio autorizado, indicador de video y enlace a detalle. La cuadrícula utiliza una, dos, tres o cuatro columnas según el ancho.
- Comparador de dos o tres fichas. Selección, retirada individual, limpieza, persistencia en URL y comprobación de publicación al consultar. La barra reserva espacio para mantener accesible el pie de página. La comparación presenta tarjetas de atributos en móvil.
- Detalle con portada, fotos ampliables, video bajo demanda, descripción, condiciones públicas, características, categorías y relacionados publicados del mismo tipo de evento.
- Ausencia global de fichas: propuesta personalizada sin filtros ni instrucciones de comparación. Ausencia filtrada: alternativa para ese evento y regreso a Todos. Un fallo de conexión conserva el contenido previo y permite reintentar.
- Una ficha retirada responde 404 con una alternativa comercial genérica, sin revelar el nombre o contenido del borrador. Sus medios también requieren publicación vigente.
- Menú compartido con Experiencias entre los enlaces principales y disponibilidad, Mi evento y Mi cuenta bajo Tu evento. Se conservan los destinos, la ruta anterior del organizador y los controles de carrito.

## Archivos y responsabilidades

| Área | Archivos principales |
| --- | --- |
| Entrada, filtros y detalle | `app/Http/Controllers/Website/OrganizerController.php` |
| Consulta y proyección pública | `app/Services/Website/Organizer/PackageShowcase.php` |
| Precio comercial | `app/Services/Website/Organizer/CommercialPrice.php`, `CommercialContent.php`, `CommercialEstimate.php` |
| Panel y configuración | `OrganizerAdminController.php`, `OrganizerConfiguration.php`, `resources/views/panel/organizer/profile.blade.php`, `configuration.blade.php` |
| Listado y detalle | `resources/views/public-site/organizer/packages.blade.php`, `package.blade.php`, `experiences/` |
| Interacciones y estilos | `resources/js/package-showcase.js`, `resources/css/package-showcase.css` |
| Integraciones | `package-card.blade.php`, `form.blade.php`, `resources/js/event-organizer.js`, `vite.config.js` |
| Navegación e identidad compartida | `components/public-header.blade.php`, `components/public-icon.blade.php`, `public-navigation.js`, `public-site.css` |
| Metadatos | `public-site/platform-layout.blade.php`, `public-site/partials/seo.blade.php` |
| Pruebas | `PackageShowcaseTest.php`, ajuste de expectativas en `WebsitePlatformTest.php`, renderer y prueba Chrome de `tests/Browser/` |

Los parciales `experiences/card`, `results`, `comparison`, `custom-cta`, `player` y `retired` comparten responsabilidades reales. Se mantienen Blade, Alpine y JavaScript nativo existentes; no se añadieron paquetes ni frameworks.

## Administración

Las fichas se editan desde **Organizador comercial → Paquetes → Contenido comercial y multimedia**. El formulario conserva nombre comercial, descripciones, imágenes, portada, video, tipos de evento, características, destacado, orden y estado. Añade condiciones comerciales públicas y modalidad de precio.

La imagen del encabezado se elige en **Organizador comercial → Configuración → Portada de paquetes y experiencias**. La selección reutiliza portada y video de una ficha publicada. Por defecto se considera la primera según destacado/orden. Si no hay una ficha elegible, puede utilizarse la imagen publicada de la portada del CMS; sin material autorizado se presenta la identidad gráfica, sin fotografía ficticia.

Guardar una ficha exige el permiso comercial correspondiente. Publicar o modificar una ficha publicada conserva el permiso independiente `website.publish`, las validaciones de medios, el consentimiento explícito, las transacciones, las revisiones y la auditoría existentes. La nueva selección de portada no vuelve público un medio privado: solo admite fichas ya publicadas.

## Modalidades de precio

La migración `2027_01_18_000001_add_experience_publication_fields.php` agrega a la ficha existente dos columnas nullable: `price_mode` y `commercial_terms`. No actualiza filas ni altera tablas operativas.

| Modalidad | Presentación y proyección |
| --- | --- |
| `fixed` | Importe público fijo positivo |
| `from` | Desde el importe público positivo |
| `quote` | Cotización personalizada; importe público null |
| `hidden` | Consulta con el equipo; importe público null |

Las fichas anteriores con `price_mode=null` conservan la interpretación de `show_price`: Desde o cotización. Un importe nulo/cero no se muestra como `$0.00`. Elegir precio fijo o Desde exige un importe mayor que cero. El servicio deriva `show_price` para mantener compatibilidad con lectores anteriores. Los clientes existentes que solo envían `show_price` siguen siendo válidos.

La proyección, el comparador y el estimador utilizan únicamente el precio comercial autorizado, expresado en centavos y formateado con `Fixed`. Las recomendaciones respetan también la modalidad. No se consultan costos, márgenes ni composición interna para generar importes públicos. El identificador que recibe el organizador sigue siendo `package_id`, no el identificador de la ficha.

La migración se ensayó en un esquema MySQL desechable. Su `down` rechaza eliminar columnas cuando contienen datos. El entorno local ya registra la migración y las columnas; no se repitió sobre registros existentes. La comprobación de render contra MySQL local devolvió 200 y mantuvo los conteos operativos. No se ejecutó despliegue ni migración de producción.

## Contratos y rendimiento

`GET /paquetes` conserva HTML. Con `Accept: application/json` entrega fragmentos Blade escapados, las fichas públicas de la página, comparación, total y cantidad de selecciones retiradas. Valida tipo de evento, página e identificadores distintos; el máximo es tres comparaciones. Los filtros usan cancelación y secuencia de consultas. Mientras una consulta está pendiente se protege la selección para evitar sobrescribir una elección con una respuesta anterior.

Los precios y campos devueltos son una proyección explícita. Los medios y tipos de evento se precargan; se pagina a 12 fichas. La prueba de consultas compara una ficha con una página de 12 y verifica el acceso a la segunda página. Se reutiliza el generador existente de miniaturas. La galería solo solicita la imagen completa al abrirla; los reproductores se crean al pulsar y se destruyen al cerrar.

Listado, detalle y consultas JSON no conservan respuestas obsoletas en caché. Las rutas de medios comerciales revalidan publicación antes de servir y utilizan `public, no-cache`, de forma que el navegador debe consultar de nuevo al reutilizar una imagen. No se agregó una caché editorial que requiera invalidación adicional.

## SEO y accesibilidad

Se mantienen sitemap y URLs descriptivas de fichas publicadas, redirección de slug anterior, canonical y descripciones dinámicas. El detalle utiliza su portada para Open Graph. Cuando no se conocen sus dimensiones reales, se omiten esas etiquetas. Se conserva el esquema Service con información pública, sin inventar ofertas, reseñas o disponibilidad. Las vistas privadas y los retiros no se indexan.

Se utilizan enlaces para navegación, botones para acciones, etiquetas para comparación, estado anunciado, foco visible, disclosures y diálogos nativos. Escape cierra el video y devuelve el foco; al cerrar se elimina el reproductor. Hay alternativa al proveedor, tratamiento de imagen fallida, controles táctiles y respeto a movimiento reducido. La evidencia y los límites de las comprobaciones se describen en `02-verificacion.md`.
