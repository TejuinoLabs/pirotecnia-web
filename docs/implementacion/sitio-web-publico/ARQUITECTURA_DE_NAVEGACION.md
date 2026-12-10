# Arquitectura del sitio y administración editorial

> Actualización del administrador, 2026-12-08: [CMS, segunda iteración](CMS_ITERACION_2.md). El sitio ahora lee una revisión publicada independiente del borrador; aprobación y publicación son acciones distintas. Los resultados fechados el 2026-12-07 corresponden a la primera iteración.

Fecha: 2026-12-07. Estado: EN_VALIDACION; estructura contrastada con los archivos implementados. Las pruebas finales se registran en PRUEBAS.

## Navegación institucional

Una página editorial con siete destinos estables, encabezado compacto y menú móvil accesible. Los enlaces no crean siete pantallas vacías. Las secciones de contenido opcional no se llenan con muestras; se omiten o muestran un estado honesto según su función.

```mermaid
flowchart TD
    H[Inicio /] --> N[Nosotros]
    H --> E[Eventos]
    H --> G[Galería]
    H --> S[Seguridad y responsabilidad]
    H --> F[Preguntas frecuentes]
    H --> C[Contacto institucional]
    H --> L[Documentos legales publicados]
    C --> T[Canal institucional confirmado]
    A[Panel existente] --> W[Configuración: sitio web]
    W --> D[Borradores editoriales]
    D --> R[Revisión y evidencia]
    R --> P[Publicación explícita]
    P --> H
    X[Eventos / clientes / inventario privados] -. no se publican automáticamente .-> D
```

## Correspondencia anterior / nueva

| Ruta o destino anterior | Tratamiento |
| --- | --- |
| `/` | Se conserva como portada canónica. |
| `#inicio`, `#nosotros`, `#eventos`, `#contacto` | Se conservan los destinos conceptuales. |
| `#paquetes`, `#jugueteria`, `#cta-final` | Compatibilidad de anclas o remisión a la sección institucional correspondiente; sin recuperar datos de plantilla. |
| `/catalogo` | Redirección permanente 301 hacia `/#eventos`; no iframe PDF 2025 ni mapa demo. |
| `/legal/privacy_policy`, `/legal/terms_of_service` | Rutas compatibles servidas desde documento editorial publicado; si falta revisión, estado pendiente/noindex. |
| `/documentos/eventos/{token}.pdf`, `/contratos/{token}`, compatibilidad `eventDetailsContract` | Rutas de acceso de cliente existentes, no navegación institucional ni sitemap. No se eliminan ni se relajan tokens/permisos. |
| `/login` y resto del panel | Se conservan; no se convierten en contenido público ni se exponen en sitemap. |
| `/settings/website` | Administración editorial nueva con autenticación y `settings.manage`; la visibilidad del enlace no sustituye autorización. |
| `/sitemap.xml`, `/robots.txt` | Respuestas institucionales del controlador público, sin rutas o datos operativos indexados. |
| `/legal/{slug}` | Documento editorial publicado por identificador; un documento arbitrario ausente devuelve 404. |
| `/settings/website/{content}/media` | Preview privado con autenticación/settings.manage, no-store y noindex; no publica borradores. |
| `/sitio/medios/{content}` | Entrega pública únicamente si el registro y medio están publicados, con comprobación en cada solicitud. |

Las rutas reales están integradas en `routes/web.php`; las respuestas comprobadas se registran en PRUEBAS. Los documentos de privacidad/términos pendientes responden 503 y noindex, en lugar de presentar un texto legal sin revisión. La arquitectura evita mapear el catálogo público a las rutas administrativas de productos.

## Separación de datos

`website_contents` es contenido editorial, no una copia de precios o de inventario. `config/public-website.php` fija dominio canónico y contacto institucional confirmado; el CMS puede publicar cambios posteriores revisados. No tiene FK a eventos, paquetes, clientes, empleados o saldos. Un administrador redacta expresamente lo que se autoriza divulgar; no hay exportación automática de campos operativos. Los archivos editoriales viven privados en `website-media/` hasta que una ruta controlada permite leer una versión publicada. Los adjuntos operativos siguen usando sus mecanismos privados originales.

El contenido se clasifica en ajustes (`general`, `hero`, `contact`, `seo`) y entradas (`gallery`, `events`, `testimonials`, `faqs`, `legal`, `social`). No se implementa un CMS genérico con HTML arbitrario, plugins o módulos independientes.

## Flujo editorial

```mermaid
flowchart TD
    A[Administrador abre Configuración / sitio web] --> B{settings.manage y cuenta activa?}
    B -- No --> X[Denegar en servidor]
    B -- Sí --> C[Seleccionar sección y registro]
    C --> D[Capturar texto / medio permitido]
    D --> E[Guardar draft o review]
    E --> F{Solicita published?}
    F -- No --> G[Conservar privado con auditoría]
    F -- Sí --> H[Validar campos, medio, alt y evidencia]
    H --> I{Confirmación y revisión vigentes?}
    I -- No --> J[Error; conservar captura sin publicar]
    I -- Sí --> K[Guardar published y auditar]
    K --> L[Proyección pública limitada]
    L --> M[Visitante consulta sin datos operativos]
    K --> N[Editar con expected_revision]
    N --> O{Revisión coincide?}
    O -- No --> Q[Validación 422; no sobrescribir]
    O -- Sí --> H
    K --> Z[Archivar / retirar publicación]
    Z --> G
```

## Clases involucradas

Clases comprobadas en `app/Http/Controllers/Website`, `app/Services/Website`, `app/Http/Requests/Website` y `app/Models/WebsiteContent.php`.

```mermaid
classDiagram
    class WebsitePageController {
        index()
        legal()
        sitemap()
        robots()
    }
    class WebsiteAdminController {
        index()
        store()
        media()
    }
    class WebsiteContentRequest {
        authorize()
        rules()
    }
    class WebsiteContentService {
        save()
        rulesFor()
    }
    class WebsiteContent {
        section
        status
        revision
        publication_evidence
        media_path
    }
    class PublicWebsiteService {
        published()
        mediaSrcset()
    }
    class PublicWebsiteController {
        media()
    }
    class AuthorizationService {
        authorize()
    }
    class AuditService {
        record()
    }
    WebsitePageController --> PublicWebsiteService : contenido y SEO
    WebsiteAdminController --> WebsiteContentRequest : valida entrada
    WebsiteAdminController --> WebsiteContentService : guarda
    WebsiteContentService --> AuthorizationService : settings.manage
    WebsiteContentService --> WebsiteContent : persistencia editorial
    WebsiteContentService --> AuditService : historial
    PublicWebsiteService --> WebsiteContent : solo publicados
    PublicWebsiteController --> WebsiteContent : medio publicado
```

## Casos de uso

```mermaid
flowchart LR
    V[Visitante]
    A[Administrador autorizado]
    U[Usuario sin permiso]
    subgraph Sitio institucional
        C([Consultar contenido publicado])
        M([Ver medios autorizados])
        P([Consultar preguntas y responsabilidad])
        T([Contactar por canal confirmado])
        L([Consultar documento legal revisado])
    end
    subgraph Administración editorial
        D([Preparar borrador])
        R([Revisar evidencia y publicar])
        E([Editar con revisión esperada])
        H([Consultar historial])
        X([Archivar publicación])
    end
    V --> C
    V --> M
    V --> P
    V --> T
    V --> L
    A --> D
    A --> R
    A --> E
    A --> H
    A --> X
    U -. denegado por servidor .-> D
```

## Compatibilidad y recuperación

La migración `2026_12_22_000001_create_website_contents.php` es aditiva y no importa los valores de la landing anterior. Incluye índices/unicidad de singleton e identificador legal publicado, y FK al actor; el rollback se detiene si ya existe contenido editorial, evitando borrarlo silenciosamente. No se ejecutan migraciones en producción en este encargo. El despliegue debe aplicar el esquema nuevo antes de usar el editor; las comprobaciones locales usan SQLite aislado. Despublicar o archivar conserva registro e historial. Un rollback productivo debe preservar contenido ya capturado, archivos y auditoría, con respaldo y revisión; no se propone borrar tablas como forma de recuperación.


## Arquitectura editorial vigente (2026-12-08)

La navegación institucional anterior no cambia. En el panel, las pestañas horizontales se sustituyen por navegación lateral Contenido/Configuración. `WebsiteAdminController` conserva index/store/media y agrega preview autenticado. El mismo POST procesa acciones explícitas validadas (draft/preview/review/approve/publish/unpublish/restore), siempre con autorización del servicio. `website_contents` es la copia de trabajo; `website_revisions` es su historial inmutable; `published_version_id` selecciona la única revisión pública. `PublicWebsiteService` proyecta ese snapshot mediante allowlist, y `PublicWebsiteController` sirve solo su medio vigente. La auditoría preexistente se conserva y sigue siendo consultable; las revisiones pueden previsualizarse o recuperarse únicamente dentro de su propio registro.

Los cinco diagramas actualizados (navegación, flujo, clases, estados y casos de uso) están en [CMS_ITERACION_2](CMS_ITERACION_2.md#diagramas); sustituyen el flujo simplificado de revisión/publicación de la primera iteración.
