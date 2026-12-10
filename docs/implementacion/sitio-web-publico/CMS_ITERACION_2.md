# CMS — segunda iteración (2026-12-08)

Alcance: administrador editorial Laravel/Blade/Alpine; no es un formulario Livewire. Se conserva `settings.manage`, el almacenamiento privado, las reglas de medios, los controles de publicación y la auditoría existentes. No se modifican módulos operativos ni se publica contenido oficial nuevo desde este trabajo.

## Diagnóstico reproducido

1. `WebsiteContentService::validatePublication` devolvía el mismo mensaje para campos diferentes: “Este dato es obligatorio para publicar esta sección”. Por ejemplo, aprobar una portada con solo el mensaje principal deja pendiente el texto de apoyo. El nombre del campo no aparecía en el mensaje; la vista agrupaba errores sin enlaces ni errores junto al control.
2. La estructura de nombres `payload[hero_title]`/`payload.hero_title` sí coincidía. No se detectaron propiedades Livewire desincronizadas: esta pantalla no utiliza Livewire para capturar/persistir el formulario. El problema demostrado era la falta de contexto y de indicadores de obligatoriedad, no la pérdida de esa propiedad.
3. `status` mezclaba intención y persistencia: guardar el mismo registro como borrador retiraba su publicación. No existía una copia pública independiente del trabajo en curso.
4. La casilla y la referencia de autorización se recuperaban del registro anterior; podían reutilizarse al cambiar contenido. Se registraba el modificador en auditoría, pero no un aprobador de la revisión identificado por el servidor.
5. La evidencia de fuente era obligatoria incluso en cambios rutinarios sin materiales ni consentimientos adicionales. El editor no diferenciaba esa evidencia externa de la identidad/fecha que ya conoce el servidor.
6. Las diez pestañas competían por el ancho; un selector de estado y un botón ambiguo “Guardar cambios” no distinguían borrador, revisión, aprobación y publicación.

No se eliminan datos obligatorios. Las reglas de formato se comparten entre HTTP y servicio; `requiredFields()` alimenta tanto las etiquetas como la validación de aprobación. Se rechazan claves de otras secciones. Cada mensaje incluye sección, campo y causa, con `aria-invalid`, descripción asociada y resumen con enlaces. Los errores de otra sección/registro no se reutilizan.

## Modelo y fuentes de verdad

- `website_contents`: copia de trabajo, revisión actual, modificador y aprobación vigente.
- `website_revisions`: instantáneas editoriales inmutables, actor, número y acción. Conserva texto, medios y evidencia internos; solo se consulta con autorización administrativa.
- `published_version_id`: única selección de la versión pública. El sitio y el endpoint de medios leen esa instantánea, nunca el borrador.
- `approved_by`, `approved_at` y `approval_fingerprint`: el servidor liga la aprobación al contenido exacto (incluidos medio y evidencia). Los valores de identidad/fecha enviados por el cliente no determinan la autorización.
- `inventory_audits`: auditoría existente de antes/después; no se reemplaza ni se borra.

No se duplican precios, inventario, eventos operativos ni catálogos. La instantánea publicada es una revisión del mismo contenido editorial, no otro CMS.

La migración aditiva `2026_12_23_000001_version_website_publication.php` conserva la copia actual y reconstruye revisiones históricas que tienen una referencia y un número válidos en la auditoría existente. La versión actual usa los valores originales de la base. Auditorías no reconstruibles se conservan en su origen; no se inventa su contenido ni un aprobador histórico. Las publicaciones heredadas válidas continúan visibles, incluidas sus fechas, y las nuevas revisiones exigen el nuevo flujo. La reversión rechaza borrar revisiones existentes.

## Reglas de revisión y publicación

| Contenido | Datos necesarios al aprobar | Evidencia y confirmación adicionales |
| --- | --- | --- |
| Información general | Título de Nosotros, historia/presentación | Revisión editorial explícita; no se inventan años/certificaciones. |
| Portada | Mensaje y texto de apoyo; alt si incorpora medio | Fuente/derechos y confirmación si tiene fotografía/video. |
| Galería | Título, medio y alt | Fuente, consentimiento/derechos y confirmación de esta revisión. |
| Eventos públicos | Título y reseña; alt si hay medio | Fuente y autorización pública; no importación de agenda privada. |
| Testimonios | Título, texto y nombre autorizado | Consentimiento y fuente propios de la revisión. |
| Preguntas frecuentes | Pregunta y respuesta | Aprobación editorial, sin reescribir identidad/fecha. |
| Contacto | Al menos un dato verificado; formatos de teléfono/correo | Aprobación editorial. Retirarlo explícitamente no resucita el teléfono predeterminado. |
| Redes sociales | Título y URL HTTPS | Aprobación editorial de la cuenta oficial. |
| Documentos legales | Título, texto e identificador | Fuente y aprobación documental de esta revisión. |
| SEO | Título y descripción; alt si tiene imagen | Fuente/derechos y confirmación si agrega imagen. |

La evidencia no sustituye la aprobación. La aprobación no publica. Un usuario con el permiso efectivo existente puede aprobar su propia edición: no se inventa una separación de roles que no existe en el sistema. Una modificación del contenido, medio o evidencia invalida la aprobación. Recuperar una versión también la invalida, aunque antes hubiera estado aprobada. La confirmación de derechos nunca se marca automáticamente desde una revisión pasada. Si la misma revisión ya está aprobada y no hay cambios, se ofrece publicar sin solicitar otra confirmación; editar vuelve a mostrar la confirmación y requiere una nueva aprobación. Vista previa sin cambios no modifica el número de revisión ni las fechas.

## Acciones explícitas

| Acción | Resultado | Efecto público |
| --- | --- | --- |
| Guardar borrador | Captura incompleta y medios privados; nueva revisión | Conserva la publicación anterior. |
| Vista previa | Sin cambios consulta la revisión; con captura pendiente guarda el borrador y abre una página privada | No publica; `noindex` y `private, no-store`. |
| Enviar a revisión | Guarda una revisión pendiente de aprobación | No cambia lo publicado. |
| Aprobar revisión | Valida requisitos y registra aprobador/fecha/fingerprint | No publica. |
| Publicar cambios | Exige aprobación vigente y revisión no obsoleta | Cambia el puntero público de forma transaccional. |
| Despublicar | Retira el puntero público por intención explícita | Conserva el borrador, archivos e historial. |
| Recuperar como borrador | Copia una versión propia a una revisión nueva | Conserva la publicación; requiere aprobación nueva. |

Las operaciones usan transacción, bloqueo de la fila y comprobación optimista del número de revisión. Existe una restricción única por contenido/número. Se conservan las restricciones de singleton e identificador legal público. SQLite no demuestra concurrencia MySQL; los controles y sus límites se registran en PRUEBAS.

## Interfaz y navegación

Dos grupos internos: Contenido (General, Portada, Galería, Eventos, Testimonios, FAQ) y Configuración (Contacto, Redes, Legales, SEO). En escritorio se usa una columna lateral; en iPad/teléfono se despliega un menú vertical compacto. Los indicadores de error/cambios pertenecen a la sección activa.

La barra persistente se alinea con el área del formulario, respeta el menú global y dispone de espacio reservado. El foco desplaza controles por encima de la barra. Los campos secundarios y el historial usan divulgación progresiva. Publicar permanece deshabilitado visualmente sin aprobación vigente, y el servidor vuelve a comprobar todo.

Al cambiar de sección con cambios pendientes, un diálogo ofrece guardar borrador y continuar, seguir editando o descartar explícitamente. Guardar conserva también los archivos seleccionados mediante el POST existente; no se guardan evidencias ni formularios en almacenamiento del navegador. La acción de envío se copia a un campo oculto antes de deshabilitar botones para el estado de carga. Ante errores de formato, la navegación se interrumpe y el formulario conserva los textos mediante `old()`. Por restricciones del navegador, un archivo de un POST fallido puede necesitar seleccionarse nuevamente.

## Diagramas

### Navegación

```mermaid
flowchart LR
  Config[Configuración General] --> CMS[Sitio web público]
  CMS --> Contenido
  CMS --> Parametros[Configuración editorial]
  Contenido --> General
  Contenido --> Portada
  Contenido --> Galeria[Galería]
  Contenido --> Eventos[Eventos públicos]
  Contenido --> Testimonios
  Contenido --> FAQ[Preguntas frecuentes]
  Parametros --> Contacto[Contacto y horarios]
  Parametros --> Redes[Redes sociales]
  Parametros --> Legales[Documentos legales]
  Parametros --> SEO
  CMS --> Historial
  CMS --> Previa[Vista previa privada]
```

### Flujo

```mermaid
flowchart TD
  Editar --> Accion{Acción explícita}
  Accion -->|Guardar o continuar| Borrador[Guardar copia de trabajo]
  Accion -->|Aprobar| Datos{Campos, fuente y derechos válidos}
  Datos -->|No| Errores[Resumen e indicadores por campo]
  Errores --> Editar
  Datos -->|Sí| Aprobado[Registrar actor, fecha y fingerprint]
  Aprobado --> Publicar{Publicar cambios}
  Publicar --> Vigente{Permiso y revisión aprobada vigente}
  Vigente -->|No| Errores
  Vigente -->|Sí| Instantanea[Seleccionar instantánea pública]
  Borrador --> Conserva[Conservar publicación anterior]
  Accion -->|Recuperar| Recuperar[Nuevo borrador sin aprobación]
  Recuperar --> Conserva
  Accion -->|Despublicar autorizado| Retirar[Retirar selección pública]
```

### Estados

```mermaid
stateDiagram-v2
  [*] --> Borrador
  Borrador --> EnRevision: enviar
  Borrador --> Aprobado: aprobar requisitos
  EnRevision --> Aprobado: aprobar requisitos
  Aprobado --> Publicado: publicar explícitamente
  Publicado --> Borrador: editar sin retirar versión pública
  Aprobado --> Borrador: cambiar contenido o recuperar
  EnRevision --> Borrador: guardar borrador
  Publicado --> Retirado: despublicar
  Retirado --> Borrador: editar o recuperar
  note right of Borrador
    La publicación anterior es independiente.
    Solo cambia al publicar o retirar.
  end note
```

### Clases

```mermaid
classDiagram
  WebsiteAdminController --> WebsiteContentRequest
  WebsiteAdminController --> WebsiteContentService
  WebsiteContentService --> AuthorizationService
  WebsiteContentService --> AuditService
  WebsiteContentService --> WebsiteContent
  WebsiteContent "1" --> "0..*" WebsiteRevision : versions
  WebsiteContent "1" --> "0..1" WebsiteRevision : publishedVersion
  WebsiteRevision --> User : actor
  WebsiteContent --> User : approved_by
  WebsitePageController --> PublicWebsiteService
  PublicWebsiteController --> PublicWebsiteService
  PublicWebsiteService --> WebsiteRevision : proyección explícita
  WebsiteContentService : requiredFields(section)
  WebsiteContentService : save(actor, data, file)
  WebsiteContentService : isApproved(content)
  PublicWebsiteService : publishedRecord(content)
  WebsiteRevision : snapshot
  WebsiteRevision : immutable
```

### Casos de uso

```mermaid
flowchart LR
  Editor[Usuario con settings.manage] --> Guardar([Guardar borrador])
  Editor --> Prever([Vista previa privada])
  Editor --> Revisar([Enviar a revisión])
  Editor --> Aprobar([Aprobar revisión])
  Editor --> Publicar([Publicar cambios aprobados])
  Editor --> Retirar([Despublicar])
  Editor --> Consultar([Consultar historial])
  Editor --> Recuperar([Recuperar como borrador])
  SinPermiso[Usuario sin permiso] --> Denegar([Acceso denegado por servidor])
  Visitante --> Leer([Leer solo instantánea publicada])
```

## Validación y estado

PHP: suite de sitio y regresiones seleccionadas aprobada, **57 pruebas / 696 aserciones**. Incluye migración desde contenido/auditoría heredados, requisitos por sección, errores enlazados, protección ante identidad falsa, conservación de publicación/medios mientras se edita, aprobación invalidada, retiro, recuperación, historial propio, conflictos y permisos. No se suman subconjuntos de nuevo.

Build aprobado; no se actualizan dependencias. Persisten los límites de Vite instalado frente a package.json ya documentados. Las pruebas de navegador y sus capturas se consolidan en [PRUEBAS](PRUEBAS.md). Se distinguen pruebas HTTP reales de persistencia de las comprobaciones visuales cuyo submit se intercepta en el fixture.

Estado: implementación funcional y validación automatizada completadas; aceptación editorial/productiva independiente. No equivale a aprobación editorial, despliegue productivo ni pruebas en dispositivos físicos.


Cierre de implementación local: **COMPLETADO** para PUB-08–11 dentro del alcance automatizado descrito. Chrome aprobó **15 escenarios en cinco tamaños emulados**; se inspeccionaron las capturas principales de borrador, errores y aprobación en los cinco tamaños. [Resultados consolidados](evidencia/cms-v2/verificacion-final.json), [matriz y capturas](PRUEBAS.md#segunda-iteración-del-cms--2026-12-08). La aceptación editorial, Safari/dispositivos físicos, lector de pantalla y despliegue productivo permanecen pendientes en PUB-07.
