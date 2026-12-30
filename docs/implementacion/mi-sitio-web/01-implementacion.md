# Mi sitio web: implementación

## Alcance y decisiones

Se conservan Laravel 12, Blade, Alpine y el backend editorial existente. No se añadieron dependencias. Se aplicaron los estándares TejuinoLabs de arquitectura Laravel, seguridad/datos, accesibilidad, refactor incremental y verificación. El permiso histórico `settings.manage` sigue autorizando el CMS; no se simula una separación entre aprobación y publicación que el servidor no tenga.

| Fase | Resultado | Implementación principal |
| --- | --- | --- |
| 1. Arquitectura de información | Resumen con cifras reales, auditoría, pendientes y accesos; navegación agrupada persistente, breadcrumbs y URLs directas | `WebsiteManager`, `manager/layout`, `manager/overview` |
| 2. Edición especializada | Portada e información general con landing real; valores editables; colecciones de servicios/testimonios/colaboradores; FAQ en línea | `WebsiteAdminController`, `manager/editor-fields`, `website-manager.js`, `website-preview.js` |
| 3. Multimedia | Biblioteca privada, metadatos y derechos, búsqueda, filtros, reutilización, cargas múltiples, progreso y reintentos individuales | `WebsiteMediaLibrary`, `WebsiteMediaController`, `WebsiteMediaAsset`, `manager/media-picker` |
| 4. Información empresarial | Semana de siete días, cerrado, copiar entre días, segundo turno y vigencias; compatibilidad con grupos anteriores; sugerencias corporativas explícitas | `manager/hours-editor`, `WebsiteContentService`, `PublicWebsiteService` |
| 5. Publicación y recuperación | Acción principal contextual, revisión explicada, publicación separada, opciones avanzadas, historial y guardado idempotente | CMS existente y `website_manager_submissions` |
| 6. Integraciones | Acceso a productos, paquetes, portafolio, solicitudes, disponibilidad, portal y SEO existentes; selector compartido en editores comerciales | Organizador existente, `CommercialContent::saveMedia`, `manager/products` |
| 7. Verificación | Contratos HTTP/DB y privacidad, render real aislado, matriz Chrome y capturas | Pruebas y evidencia descritas en `02-verificacion.md` |

La landing pública conserva su composición. Solo se amplió su proyección para los medios opcionales autorizados, videos normalizados y días cerrados/semanales. Los enlaces de video pasan por el normalizador existente; no se aceptan iframes/HTML proporcionados por el usuario. Los proveedores externos solo se cargan al solicitar la reproducción.

## Contratos y permisos

- Las rutas existentes y el POST convencional conservan su redirección. La respuesta JSON del editor nuevo se activa únicamente con `Accept: application/json` y `request_id` UUID.
- El nuevo resumen es `/settings/website`; las URLs con `section`, `edit` o `new` siguen siendo directas. Las colecciones se paginan a 12 elementos.
- `/settings/website/visual-preview` exige autorización y responde `private, no-store`, sin indexación. Reutiliza la landing; los mensajes de edición verifican origen y ventana, usan texto y una proyección explícita y no guardan datos.
- La biblioteca exige `settings.manage` o `website.media.manage`. Esta última capacidad no concede publicación ni acceso al CMS. La lista comercial de productos exige `website.products.manage`, al igual que su editor existente.
- Las capacidades de publicación del Organizador permanecen separadas y no cambian. Los roles personalizados no reciben permisos nuevos automáticamente.
- Fuentes, derechos y accesibilidad se muestran de forma contextual; seleccionar un recurso no marca consentimiento. Los datos institucionales de referencia solo se incorporan por acción explícita y se conservan como borrador.
- Reordenar requiere la colección completa, sin filtros, y valida todas las revisiones bajo transacción. Crea borradores auditados y conserva la publicación vigente. La vista completa admite 50 elementos; para colecciones mayores queda disponible el orden numérico de cada editor. Se evita alterar el orden de una página como si fuera la colección completa.

## Flujo editorial

```mermaid
stateDiagram-v2
    [*] --> Borrador
    Borrador --> Revision: Enviar a revisión
    Borrador --> Aprobado: Revisar y aprobar
    Revision --> Aprobado: Aprobar esta revisión
    Aprobado --> Publicado: Publicar
    Aprobado --> Programado: Programar publicación
    Publicado --> Borrador: Editar / conserva versión pública
    Publicado --> Borrador: Retirar / conserva historial
    Programado --> Publicado: Programador existente
```

La huella de aprobación, las validaciones originales, el control de revisión, las transacciones y las auditorías siguen siendo la autoridad. Una edición invalida la aprobación del borrador; no sustituye automáticamente la versión pública. El historial permite las restauraciones existentes. Se utiliza retiro de la publicación para conservar su trazabilidad; no se añadió borrado de contenido histórico.

No se implementó autoguardado: el guardado es explícito. Una respuesta ambigua congela el envío capturado y ofrece recuperar **el mismo guardado**. Un UUID, actor y huella de carga impiden crear revisiones duplicadas; cambiar el contenido de una solicitud ya registrada produce conflicto. Los archivos y campos permanecen en la pestaña ante errores recuperables. No se promete persistencia tras cerrar el navegador: no se almacenan formularios o archivos sensibles en `localStorage`.

## Esquema y archivos

La migración `2027_01_17_000001_create_website_manager_media.php` agrega únicamente:

- `website_media_assets`: metadatos editoriales, origen único, referencia privada, proveedor, accesibilidad, evidencia de derechos, autor, revisión y archivado.
- `website_manager_submissions`: UUID, huella, actor y contenido resultante para recuperar envíos.

Los archivos siguen privados y usan la optimización existente. Incorporar archivos ya registrados crea metadatos, sin copiar archivos ni confirmar derechos. Reutilizar una imagen comercial crea la asociación necesaria con el mismo archivo. Un reemplazo es un recurso nuevo: no sobrescribe la imagen de revisiones antiguas. Se revisan referencias actuales, históricas y comerciales antes de archivar; no se elimina físicamente ningún recurso desde la biblioteca.

La semana se guarda en el payload editorial versionado. Hasta su publicación, los horarios anteriores permanecen vigentes. Una semana publicada sustituye los grupos anteriores de la misma prioridad; las fechas especiales prevalecen sobre el mes de temporada y este sobre el horario habitual. Los datos anteriores no se convierten automáticamente. En igualdad de prioridad se utiliza la última semana publicada.

## Activación local y límites

Se probó `up/down` en un esquema desechable de MySQL, sin copiar filas operativas. Después se ejecutó únicamente esta migración en el MySQL de loopback autorizado. Se comprobaron los conteos de eventos, ventas, productos, contenido y solicitudes sin cambios, además de la igualdad de las solicitudes cifradas antes/después. Ambas tablas nuevas quedaron vacías. No se publicaron contenidos, concedieron permisos, modificaron claves ni desplegaron cambios.

El rollback se rechaza cuando ya existen recursos o guardados: en ese caso corresponde una migración hacia adelante que conserve la información. No ejecutar un rollback destructivo para retirar la interfaz.

El inventario y las ventas previos son independientes. Las solicitudes cuyo cifrado no se autentica conservan un aviso explícito y bloquean sus operaciones dependientes; este refactor no recupera esos datos. Véase `docs/security/mac-invalid-causa-y-recuperacion.md`.
