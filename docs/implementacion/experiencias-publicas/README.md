# Escaparate y administración de experiencias

## Auditoría y arquitectura

Laravel 12, Livewire 4, Alpine y Tailwind/Vite existentes. Antes de implementar se revisaron `PackageShowcase`, `CommercialContent`, `CommercialPrice`, `OrganizerConfiguration`, `OrganizerPresentation`, `PackagePublicContent`, los controladores Organizer, el gestor del sitio, la biblioteca multimedia, rutas, migraciones, vistas y pruebas de paquetes, solicitudes y showcase.

La arquitectura ya separaba tres responsabilidades:

```mermaid
flowchart LR
  E[WebsiteCommercialProfile: experiencia comercial] --> P[Package: identidad operativa]
  P --> V[PackageVersion: composición y condiciones versionadas]
  V --> C[Contratos y solicitudes con instantáneas]
  C --> R[Requerimientos y preparación real del evento]
  E --> M[Biblioteca multimedia existente]
  E --> O[Organizador público existente]
```

Se reutilizan estas entidades, los tipos de evento y la configuración del sitio. No se crea otro organizador ni se asigna inventario desde el editor. Las publicaciones de paquetes versionados conservan el mecanismo existente de nueva versión comercial; no cambian los componentes ni los contratos anteriores. Los textos técnicos existentes no se recapturan ni sobrescriben automáticamente.

## Acceso y administración

**Organizador comercial → Administrar experiencias públicas**, `/panel/organizador/experiencias`.

El listado ofrece búsqueda, estado, categoría, presencia de fotos/video, orden y paginación. Se muestran miniatura, nombre público, paquete asociado, precio comercial, categorías, medios, fecha y acciones de edición, vista previa, ocultación y archivo. No se añaden acciones masivas de publicación porque cada experiencia requiere revisar derechos, precio y condiciones.

Se pueden crear fichas sobre paquetes sin perfil comercial, o una ficha base sin composición. Crear o asociar requiere administración de paquetes. El vínculo se define al crear y puede cambiarse en un borrador sin versiones, contratos ni solicitudes, con autorización y revisión optimista. Cuando ya tiene historial se conserva para proteger esas referencias; cambiar un vínculo publicado exige una migración de dominio explícita.

El editor se organiza por propósito: información, características, precio, multimedia, vínculo operativo y publicación. Características y servicios son listas ordenadas, un renglón por elemento. Incluye duración, personalización, observaciones, slug y SEO. La revisión optimista evita sobrescribir ediciones simultáneas.

**Guardar borrador** guarda un documento editorial privado en la ficha, sin cambiar el contenido publicado. La vista previa privada reutiliza la tarjeta y el detalle públicos, con selector de anchura de escritorio/teléfono. **Publicar experiencia** valida el formulario completo y los derechos. Guardar no publica automáticamente un borrador. Ocultar y archivar conservan datos e historial.

## Hero, categorías y catálogo

Desde **Hero, categorías y PDF** se editan título, texto, acciones, fotografía/video principal y respaldo institucional. Las imágenes se eligen desde la biblioteca existente y requieren derechos confirmados. Los videos se normalizan con `VideoUrl`; nunca se descargan de proveedores externos.

Las categorías reutilizan `EventType`. Sus nombres comerciales, slug, icono, orden, estado y respaldo se almacenan en configuración editorial sin renombrar eventos históricos. Desactivarlas conserva asociaciones; no se ofrece borrado destructivo. Las categorías nuevas se agregan al catálogo existente mediante el formulario ya autorizado. Los filtros públicos solo ofrecen categorías activas, con desplazamiento horizontal y acceso desplegable a todas.

El PDF subido se publica por separado en `/experiencias/catalogo.pdf`. Se puede sustituir, previsualizar en privado y deshabilitar. Sin un PDF publicado no hay descarga ofrecida en el escaparate. Los archivos sustituidos se conservan privados; no se elimina una versión histórica automáticamente. El endpoint anterior de PDF generado (`/paquetes/catalogo.pdf`) conserva compatibilidad y no es la descarga editorial del nuevo escaparate.

## Multimedia y respaldo

Se reutilizan selección desde biblioteca y carga validada de JPG, PNG y WebP. El editor agrega carga por arrastre con progreso, descripción y confirmación de derechos. Las fotografías se normalizan a WebP con las variantes de tamaño de la biblioteca existente; los videos conservan su archivo. Los nuevos recursos solo se asocian al publicar y los archivos anteriores se conservan. Las fotografías tienen texto alternativo, descripción, portada, orden numérico y controles accesibles para moverlas antes/después. Retirar medios requiere confirmación y elimina la asociación, conservando originales. Se puede editar el enlace principal y los enlaces adicionales, subir MP4/WebM de hasta 20 MB o seleccionar un video existente de la biblioteca. Los videos subidos se sirven desde una ruta pública controlada únicamente mientras estén vinculados a una experiencia publicada. Un recurso nuevo sustituye al anterior sin sobrescribir su archivo; retirar la asociación conserva el original. El orden define qué video es principal. Los videos adicionales admiten proveedores autorizados y pueden retirarse individualmente. La portada fotográfica sirve también de presentación visual del video.

Cadena de respaldo: fotografía específica → imagen de categoría activa → imagen institucional configurada → estado neutro. Los respaldos se identifican como ilustrativos. Las portadas compartidas importadas de un PDF e identificadas como identidad gráfica no se usan como fotografía de la experiencia. No se inventan fotografías, duraciones, servicios ni precios. Publicar sin foto propia muestra una advertencia editorial no bloqueante.

## Público y conversiones

El hero acotado conserva los colores institucionales mediante tokens existentes. El hero y los respaldos usan variantes WebP de 640/1280 cuando existen, con `srcset` y tamaños reservados. Las tarjetas mantienen proporciones, alturas, jerarquía y acción clara; muestran categorías, resumen, duración y características solo si existen. Las modalidades fijo, desde, cotización y oculto reutilizan `CommercialPrice`; no se publica un cero ficticio.

El detalle comparte componentes con la vista previa e incluye galería ampliable, reproductor bajo demanda, condiciones, opciones, servicios y experiencias relacionadas. **Quiero esta experiencia** conserva la referencia del paquete y abre el organizador existente. Se mantienen su persistencia, preselección y las instantáneas históricas de solicitudes y cotizaciones. Se conservan URL con ID/slug y redirección cuando cambia el slug, SEO generado/configurable, Open Graph, canonical, datos estructurados y sitemap limitado a publicadas.

## Permisos y seguridad

Se reutilizan `website.packages.manage` (contenido/borradores/listado), `packages.manage` (creación y asociación), `commercial.prices` (cambio de precios), `website.media.manage` (multimedia), `website.publish` (publicar/ocultar/archivar/configuración pública) y `website.organizer.configure` (categorías y configuración). Los controles están también en servidor; no se agregan permisos ni se conceden automáticamente. La ruta heredada de edición comercial verifica también precios y cambios multimedia. Las publicaciones de productos conservan sus reglas anteriores.

Los borradores y sus medios no se publican al previsualizar. Las vistas privadas devuelven `no-store` y `noindex`. Los archivos editoriales públicos solo se sirven si están referenciados, disponibles y con derechos confirmados. No se exponen rutas privadas de almacenamiento ni composición operativa.

## Migración y despliegue

La migración aditiva `2027_01_27_000001_add_experience_editorial_details.php` agrega una referencia UUID anulable con FK restrictiva desde los medios comerciales a la biblioteca existente y dos JSON anulables al perfil: `experience_details` y `experience_draft`. No hace backfill ni reemplaza nombres, precios, categorías, archivos o identificadores. Los perfiles sin estas columnas tienen valores editoriales vacíos después de migrar.

En el entorno autorizado: respaldar base y almacenamiento, desplegar código y ejecutar la migración antes de habilitar el editor, compilar `npm run build`, verificar permisos y revisar experiencias antes de publicar. No se carga contenido comercial masivamente ni se instala un módulo paralelo. El rollback de la migración eliminaría borradores y nuevos detalles: requiere respaldo y autorización; no es una operación de desactivación.

Se aplican los estándares TejuinoLabs core/Laravel de arquitectura, seguridad, consultas, accesibilidad y pruebas, y los flujos de nueva funcionalidad y refactor incremental. No se introducen dependencias.

La evidencia y los resultados de pruebas se documentan en `VALIDACION.md` al terminar la verificación.

## Informe y despliegue autorizado

[Archivos modificados y creados](ARCHIVOS.md) · [Resultados y capturas](VALIDACION.md) · [Decisión de arquitectura](../../adr/2026-12-31-experiencias-editoriales-y-borradores.md).

Preparar respaldo de base de datos y almacenamiento antes del despliegue. En el entorno expresamente autorizado, aplicar únicamente la migración de esta entrega y compilar los assets con las dependencias del lockfile:

```bash
php artisan migrate --path=database/migrations/2027_01_27_000001_add_experience_editorial_details.php --force
npm ci
npm run build
```

Después verificar permisos, acceso privado a borradores, `/paquetes`, `/panel/organizador/experiencias`, selección del organizador y multimedia autorizada. Configurar hero, respaldos y PDF antes de anunciarlos públicamente. No ejecutar seeders que reescriban catálogos o permisos. Estas instrucciones no autorizan un despliegue de producción; en esta entrega solo se habilitó el entorno Herd local.
