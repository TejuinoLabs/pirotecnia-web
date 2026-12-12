# Vista previa con el diseño real — PUB-32

Implementado y verificado localmente el 2026-12-11.

## Problema y comportamiento

La vista previa anterior enumeraba los campos guardados en una plantilla documental, aunque cargaba CSS. No representaba la composición de la landing y podía confundirse con el resultado de publicar.

Ahora utiliza la misma plantilla, navegación, componentes, CSS y JavaScript de la landing. Solo se sustituye la sección seleccionada por su borrador o revisión histórica. Las otras secciones conservan sus publicaciones vigentes. Una franja privada identifica sección y revisión y permite volver al editor. Los documentos legales usan su plantilla pública correspondiente.

No se cambió el diseño público ni se publica al abrir una vista previa. Aprobar y publicar siguen siendo acciones explícitas independientes.

## Integración y seguridad

`WebsiteAdminController::preview` conserva la autorización `settings.manage` y la búsqueda de versiones dentro del contenido solicitado. `PublicWebsiteService::preview` reutiliza la misma proyección de campos públicos y sustituye únicamente el registro seleccionado; no serializa evidencia interna. Los archivos del borrador usan el endpoint administrativo autorizado, sin srcset público. La vista devuelve `private, no-store`, `noindex, nofollow` y `no-referrer`. Consultar una revisión no genera versiones, reservas ni métricas públicas.

Los borradores incompletos admiten campos vacíos sin inventar datos. Un horario sin días definidos no genera horarios públicos simulados. Se retira la plantilla documental anterior para evitar dos representaciones distintas.

```mermaid
flowchart LR
    A[Administrador] --> B[Vista previa autorizada]
    B --> C[Seleccionar borrador o versión del mismo registro]
    C --> D[Publicaciones vigentes más sección seleccionada]
    D --> E[Plantilla real de landing o documento legal]
    E --> F[Volver al editor]
```

```mermaid
classDiagram
    WebsiteAdminController --> AuthorizationService
    WebsiteAdminController --> PublicWebsiteService : preview
    PublicWebsiteService --> WebsiteContent
    WebsiteAdminController --> LandingPage : renderiza
    WebsiteAdminController --> LegalPage : documento legal
```

## Verificación

- 71 pruebas PHP / 692 aserciones en `tests/Feature/Website`.
- Pruebas nuevas: plantilla real, sustitución de un único borrador, otras revisiones privadas excluidas, publicación anterior intacta, evidencia excluida, consulta sin nuevas versiones, endpoint privado para imágenes y vista previa de las 18 secciones incompletas.
- Autorización y pertenencia de versiones cubiertas por las pruebas existentes.
- `node tests/Browser/website-preview.test.mjs`: ocho comparaciones visuales, página pública y vista previa, escritorio 1280×800, iPad vertical/horizontal y teléfono. Comprueba la misma estructura de secciones, columnas editoriales, navegación y ausencia de desbordamiento horizontal. Capturas inspeccionadas.
- `npm run build`, compilación de vistas y `git diff --check` correctos.

[Evidencias comparativas](evidencia/). Base SQLite de prueba; sin modificaciones de datos reales.
