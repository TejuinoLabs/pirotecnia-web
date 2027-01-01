# Editor de experiencias y contenido comercial

## Uso

Abrir **Eventos → Organizador comercial → Administrar experiencias públicas → Editar**. El acceso anterior al contenido comercial de un paquete abre el mismo editor.

Las cuatro pestañas permiten editar directamente General, Información comercial, Multimedia y Publicación. Cambiar de pestaña conserva el formulario; `?editor_tab=media` permite abrir una sección concreta. Las flechas, Inicio y Fin navegan por las pestañas con teclado.

- **Guardar cambios** conserva un borrador privado. La ficha publicada sigue mostrando su contenido vigente.
- **Vista previa privada** representa el formulario actual, incluso antes de guardar. En escritorio aparece al lado del editor; en tablet y móvil se abre en un diálogo. No guarda datos.
- **Publicar cambios** requiere permisos de publicación y confirmación explícita de derechos. El editor no marca automáticamente esa autorización.
- **Retirar publicación** oculta la ficha y conserva el borrador, paquete, archivos y contratos.

Las características y los servicios incluidos se administran como elementos editables y ordenables. El adaptador conserva el almacenamiento existente en listas. Los tipos de evento se obtienen de los registros y conservan sus relaciones.

El precio de referencia es interno; la modalidad determina su presentación pública: fijo, desde, cotización u oculto. Ocultar el importe no borra el valor de referencia. También se ocultan los incrementos monetarios de opciones en las proyecciones públicas congeladas de paquetes; sus datos almacenados se conservan.

## Multimedia

La cuadrícula reúne fotografías, videos de archivo y enlaces importados o demostrativos existentes. No se crea otra biblioteca ni otro almacenamiento de archivos.

- **Subir fotografías o videos** abre el cargador de la biblioteca central. Después de cargar, elegir el archivo desde la biblioteca para asociarlo al formulario.
- **Elegir de la biblioteca** reutiliza un recurso autorizado. Las asociaciones ya seleccionadas se identifican y se evita agregarlas dos veces desde el editor.
- **Agregar enlace de video** utiliza el normalizador HTTPS existente. YouTube y Vimeo permiten reproducción; Google Photos/Facebook se abren en el proveedor cuando corresponda. Los hosts de archivos siguen la configuración existente. No se admite HTML ni iframes arbitrarios.
- **Editar** abre un panel lateral con los campos aplicables. Aplicar modifica el formulario; guardar conserva el borrador; publicar actualiza la ficha.
- La portada es una fotografía; el video principal se representa con el orden existente de videos públicos. Se conserva el respaldo editorial y la exclusión de imágenes institucionales definida por la ficha pública.
- El orden admite arrastrar en escritorio y botones para subir/bajar con teclado o pantalla táctil.
- **Retirar de la experiencia** quita la asociación al publicar. No elimina el archivo de la biblioteca ni las asociaciones de otras experiencias. Antes de guardar puede restaurarse desde la cuadrícula.

No se descargan videos completos para construir las tarjetas. Los reproductores se crean al solicitar visualizar y se retiran al cerrar. Los recursos sin miniatura muestran su tipo y proveedor.

Se mantienen los límites de la biblioteca: formatos autorizados y carga de hasta 20 MB por archivo. Los límites de selección del editor y de publicación se validan en servidor; no se agregaron dependencias para procesamiento multimedia.

## Arquitectura y compatibilidad

Se aplica la separación existente entre `website_commercial_profiles` publicado, `experience_draft` privado, asociaciones `website_commercial_media`, biblioteca `website_media_assets` y versiones de paquetes. **No hay migraciones** ni cambios en contratos de la aplicación móvil.

```mermaid
flowchart LR
    F[Formulario por pestañas] -->|Guardar cambios| D[Borrador JSON privado]
    F -->|POST vista previa sin escritura| S[Adaptador del estado]
    S --> C[Proyección y tarjeta pública reales]
    F -->|Publicar con permisos y derechos| M[ExperienceManager]
    D -->|Recuperar edición| F
    M --> P[Ficha y asociaciones publicadas]
    M --> V[Versionado existente del paquete]
    H[Contratos y versiones históricas] -. permanecen conservados .-> V
```

`ExperienceEditorRequest` centraliza las validaciones. El servicio vuelve a utilizarlas para proteger invocaciones que no pasan por el controlador. `ExperienceEditorState` adapta los campos y recursos al formulario y a la vista previa. `ExperienceEditorMedia` valida pertenencia, disponibilidad, derechos y claves de selección antes de resolver asociaciones dentro de la transacción de guardado.

Las claves auxiliares `media_order`, `cover_key`, `primary_video` y `pending_media` viven únicamente en el borrador existente. Las claves de interfaz no sustituyen identidades de base de datos. Al publicar, se resuelven contra recursos de la ficha o selecciones explícitas de biblioteca.

Los enlaces antiguos sin título mantienen su espacio original; los videos importados con título permanecen como asociaciones independientes. Guardar contenido sin enviar el campo del video antiguo conserva su enlace. Eliminarlo exige una modificación explícita. No hay migración ni sincronización masiva.

La vista previa usa `PackageShowcase`, `CommercialPrice` y la tarjeta/reproductor públicos. El POST de vista previa valida los recursos propuestos, exige autenticación y permiso de edición, y responde con caché privada desactivada e indicación de no indexar. No escribe el formulario en la base de datos ni publica recursos.

Se mantienen permisos separados para editar experiencias, cambiar precios, gestionar multimedia y publicar. Un editor sin gestión multimedia conserva las selecciones pendientes existentes al guardar texto, pero no puede publicar modificaciones multimedia sin autorización. Los identificadores de otra ficha, recursos archivados, formatos incorrectos o recursos sin derechos se rechazan.

El guardado conserva la revisión optimista y bloqueos transaccionales existentes. Un segundo envío con revisión anterior devuelve conflicto y conserva el formulario en pantalla. Un fallo de red no genera un reintento automático; ante tiempo agotado se indica consultar el estado guardado antes de repetir.

Publicar conserva la creación existente de versiones ante cambios comerciales o de su instantánea multimedia. Volver a publicar el mismo contenido no crea otra versión. El editor conserva los valores de orden existentes cuando no se solicita reordenar, evitando cambios de versión por una normalización incidental. Los contratos y versiones anteriores no se reescriben.

## Origen de `validation.accepted_if`

La autorización condicional existente utilizaba `accepted_if`, pero el catálogo español no tenía esa traducción y las validaciones de contenido no definían un mensaje específico. Laravel devolvía la clave sin traducir.

Se agregó la traducción general y un mensaje de dominio en el formulario nuevo y en las entradas anteriores de contenido comercial/portafolio. El requisito sigue siendo obligatorio al publicar y no al guardar un borrador. Los errores aparecen en el campo, en el resumen y en la pestaña correspondiente; el formulario conserva la pestaña activa y sus valores.

## Archivos de implementación

| Área | Archivos |
| --- | --- |
| Validación | `app/Http/Requests/Website/ExperienceEditorRequest.php`, `lang/es/validation.php` |
| Orquestación y compatibilidad | `app/Http/Controllers/Website/ExperienceAdminController.php`, `OrganizerAdminController.php`, `routes/experiences.php` |
| Dominio del editor | `app/Services/Website/Organizer/ExperienceManager.php`, `ExperienceEditorState.php`, `ExperienceEditorMedia.php` |
| Proyección y traducción anterior | `app/Services/Website/Organizer/PackageShowcase.php`, `CommercialContent.php`, `app/Services/Packages/PackagePublicContent.php` |
| Interfaz | `resources/views/panel/organizer/experiences/edit.blade.php`, `editor/dialogs.blade.php`, `preview-frame.blade.php`, `resources/views/panel/organizer/layout.blade.php` |
| Interacción y estilos | `resources/js/experience-editor.js`, `resources/css/experience-editor.css`, exclusión del manejador anterior en `resources/js/experience-admin.js`, `vite.config.js` |
| Regresión | `tests/Feature/Website/ExperienceEditorWorkspaceTest.php`, `ExperienceManagementTest.php`, `tests/Browser/create-experience-editor-fixture.php`, `experience-editor-e2e.mjs` |

## Verificación

Se aplicaron los estándares TejuinoLabs de arquitectura, seguridad, validación, transacciones/concurrencia, pruebas, accesibilidad y Laravel, utilizando el procedimiento de `laravel-expert`.

Comando de regresión:

```sh
php -d memory_limit=512M vendor/bin/phpunit \
  tests/Feature/Website/ExperienceEditorWorkspaceTest.php \
  tests/Feature/Website/ExperienceManagementTest.php \
  tests/Feature/Website/CommercialOrganizerTest.php \
  tests/Feature/Website/PackageShowcaseTest.php \
  tests/Feature/Packages/PackageVersionsTest.php
```

**Resultado:** 57 pruebas y 574 comprobaciones correctas. Compilación Vite, Pint, sintaxis JavaScript y `git diff --check` correctos. Chrome completó el escenario sin excepciones de JavaScript ni desbordamiento horizontal en los tamaños verificados.

Cubre traducción y autorización, borradores privados, importe oculto y opciones congeladas, previsualización sin escrituras, pertenencia/formatos/derechos de recursos, archivos de video existentes, portada y video principal, orden y visibilidad, retiro de asociaciones compartidas, permisos parciales, versiones sin cambios, conservación de contratos, revisión obsoleta y compatibilidad de rutas anteriores.

La prueba de Chrome usa exclusivamente SQLite y almacenamiento sintéticos creados en `/private/tmp`; no consulta registros del negocio. Comprueba pestañas/teclado, navegación con cambios pendientes, prevención de doble envío, carga y selección de fotografías, selección de video de archivo, enlaces externos, edición y orden multimedia, borrador/publicación explícita, errores en español, recuperación de red y cuadros adaptativos. La evidencia se encuentra en [resultado.json](../implementacion/editor-experiencias/evidencia/resultado.json).

Para reproducir el navegador: compilar con `npx vite build --outDir /private/tmp/psr-ex-editor-build --base /qa-event-ops/`; generar el fixture con `PSR_EVENT_BUILD_PATH=/private/tmp/psr-ex-editor-build php tests/Browser/create-experience-editor-fixture.php` redirigiendo su JSON a un archivo temporal; iniciar `tests/Browser/serve-event-operations.php` con `PSR_EVENT_FIXTURE_MANIFEST` apuntando al manifiesto generado, escuchando solamente `127.0.0.1:8797`; ejecutar `node tests/Browser/experience-editor-e2e.mjs <archivo-json-temporal>`. El escenario incluye video local si existe el archivo sintético `/private/tmp/psr-experiences-upload-qa.mp4` que utiliza el fixture de experiencias. Puede generarse sin audio mediante `ffmpeg -f lavfi -i color=c=blue:s=320x180:d=1 -an -c:v libx264 -pix_fmt yuv420p /private/tmp/psr-experiences-upload-qa.mp4`.

Capturas con datos sintéticos:

- [Escritorio — General](../implementacion/editor-experiencias/evidencia/1440-general.png), [Multimedia](../implementacion/editor-experiencias/evidencia/1440-multimedia.png), [Publicación](../implementacion/editor-experiencias/evidencia/1440-publicacion.png), [Error de derechos](../implementacion/editor-experiencias/evidencia/1440-error-derechos.png).
- [iPad vertical](../implementacion/editor-experiencias/evidencia/1024-general.png), [panel de recurso](../implementacion/editor-experiencias/evidencia/1024-recurso.png), [vista previa](../implementacion/editor-experiencias/evidencia/1024-vista-previa.png), [horizontal](../implementacion/editor-experiencias/evidencia/1366-general.png).
- [Teléfono](../implementacion/editor-experiencias/evidencia/390-general.png), [recurso](../implementacion/editor-experiencias/evidencia/390-recurso.png), [320 px](../implementacion/editor-experiencias/evidencia/320-general.png), [vista previa de 320 px](../implementacion/editor-experiencias/evidencia/320-vista-previa.png).

## Límites de la validación

Las dimensiones de iPad y teléfono fueron emuladas en Chrome; falta la comprobación en un iPad físico con Safari/VoiceOver. No se verificó reproducción contra todas las cuentas/proveedores externos: sus permisos y disponibilidad dependen del proveedor. Los enlaces que solo permiten abrir el origen mantienen ese comportamiento.

La compilación conserva el aviso de Vite por el tamaño del paquete general `app`; no se modificó ese módulo global. No se ejecutó toda la suite del repositorio: se ejecutaron las suites relacionadas indicadas arriba. No se realizaron cambios de infraestructura ni despliegues.
