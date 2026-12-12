# M02 / CAT-47 — selección múltiple y publicación desde Productos

Fecha: 2026-12-11. El propietario confirmó que necesita dos acciones independientes: activar/desactivar productos en el sistema y publicar/retirar del catálogo público.

## Experiencia de usuario

La barra aparece únicamente cuando hay productos seleccionados. Presenta la cantidad, avisa si incluye otras páginas y conserva la limpieza de selección como acción secundaria. La selección sigue siendo explícita, con límite de 200 registros; no se extiende automáticamente a todos los resultados de un filtro.

| Grupo | Acciones | Efecto |
| --- | --- | --- |
| Clasificar | Asignar familias, quitar familias, asignar grupo de venta | Conserva las relaciones no indicadas; utiliza los servicios existentes |
| Estado del producto | Activar productos, desactivar productos | Modifica disponibilidad operativa mediante las validaciones existentes; no publica automáticamente |
| Catálogo público | Publicar en catálogo, retirar del catálogo | Cambia únicamente la publicación pública; no activa/desactiva el producto ni altera precios/existencias |
| Descargar | Etiquetas de barras, exportar selección | Utiliza los formatos y endpoints existentes con selección explícita y CSRF |

Cada acción de modificación abre una única confirmación con cantidad y vista previa de nombres. Se muestran como máximo cinco nombres y la cantidad restante. El botón final indica la acción y el número afectado. Las familias/grupo se eligen en ese mismo formulario.

La publicación exige referencia de revisión y confirmación explícita del administrador. Los productos deben estar activos y ser elegibles; si uno falla, no se publica parcialmente la selección. Publicar habilita la entrada pública, pero conserva vigencias, tipos ocultos y configuración global. Fotografías y descripciones sin aprobación no se publican automáticamente. Los artículos regulados continúan siendo informativos; esta acción no los convierte en ofertas de adquisición.

Retirar una publicación conserva el producto operativo y su historial. Activar un producto previamente retirado no vuelve a publicarlo. La columna Estado diferencia el estado operativo y la visibilidad pública. Los cambios de publicación también invalidan una selección desactualizada.

Los menús utilizan disclosures nativos con botones, evitando roles de menú que exigirían un patrón de teclado distinto. Funcionan con Tab/Enter/Escape, cierran al abrir otro o pulsar fuera, y devuelven el foco al grupo después de cancelar una confirmación. En pantallas pequeñas se organizan en dos columnas. Se conserva la densidad accesible, los controles táctiles y el texto ampliado. La publicación se oculta si no existe el permiso efectivo correspondiente; el servidor vuelve a autorizar cada operación.

## Integración técnica

- `resources/js/product-catalog-table.js`: barra contextual agrupada, resumen de la selección, disclosures, confirmaciones, mensajes, foco y estado público.
- `resources/css/app.css`: estilos del sistema existente, distribución adaptativa y anclaje de popovers dentro del viewport.
- `ProductAdminCatalog`: amplía el contrato masivo con `publish` y `unpublish`. Conserva UUID, versiones, selección explícita, transacción e idempotencia. La versión incorpora los metadatos públicos para detectar una revisión concurrente. La proyección obtiene publicaciones en lote; no agrega consultas por fila.
- `PublicCatalogService::setPublicationState`: actualiza la misma tabla `public_catalog_entries`, conserva medios/descripciones/vigencias/autorizaciones previas y registra auditoría. Nuevas publicaciones empiezan sin aprobación de imagen y con adquisición regulada deshabilitada. No existe una nueva fuente de verdad.
- No hay migraciones ni modificaciones automáticas a la base operativa. No se publicaron masivamente los productos reales durante el desarrollo.

### Permisos y contrato

`POST /api/products/admin-table/bulk` (y el transporte administrativo web existente) acepta `request_id`, `action`, `product_ids`, `versions`. Para `publish`/`unpublish` se requieren además `authorization_reference` y `publication_confirmed`.

Las acciones del listado conservan `products.manage`. Publicar/retirar exige adicionalmente `settings.manage`, como la publicación individual. Una falta de permiso produce 403; selección modificada, 409; revisión incompleta o producto no elegible, 422. Una respuesta incierta conserva UUID, IDs, versiones y contenido para reintentar la misma operación. Una respuesta confirmada limpia la selección y actualiza tabla/indicadores sin repetir la escritura.

## Flujo

```mermaid
flowchart TD
    Seleccion[Seleccionar productos explícitamente] --> Barra[Cantidad y acciones agrupadas]
    Barra --> Clasificar[Familias o grupo de venta]
    Barra --> Estado[Activar o desactivar]
    Barra --> Publico[Publicar o retirar del catálogo]
    Barra --> Descarga[Etiquetas o exportación]
    Clasificar --> Confirmar[Vista previa y confirmación]
    Estado --> Confirmar
    Publico --> Revision[Referencia y autorización explícita]
    Revision --> Confirmar
    Confirmar --> Servidor[Autorizar y verificar versiones]
    Servidor --> Transaccion[Aplicar la selección atómicamente]
    Transaccion --> Refrescar[Limpiar selección y actualizar listado]
    Servidor --> Conflicto[Rechazar sin cambios parciales]
    Transaccion --> Incierto[Si se pierde la respuesta, conservar el mismo UUID]
    Incierto --> Servidor
```

## Clases y casos de uso

```mermaid
classDiagram
    ProductCatalogTable --> ProductAdminCatalog : API administrativa existente
    ProductAdminCatalog --> IdempotencyService
    ProductAdminCatalog --> ProductSearchCatalog : familias
    ProductAdminCatalog --> ProductCatalogService : estado y grupo
    ProductAdminCatalog --> ProductAuthoringService : validación de activación
    ProductAdminCatalog --> PublicCatalogService : publicación
    PublicCatalogService --> AuditService
    PublicCatalogService --> Product
```

```mermaid
flowchart LR
    Gestor((Gestor de productos)) --> Clasificar[Clasificar selección]
    Gestor --> Operativo[Activar o desactivar]
    Gestor --> Descargar[Etiquetas y exportación]
    Administrador((Administrador autorizado)) --> Publicar[Publicar información revisada]
    Administrador --> Retirar[Retirar publicación sin desactivar]
    Publicar --> Revisar[Confirmar alcance y referencia]
```

## Criterios y pruebas

- Se conservan todas las acciones anteriores; se presentan por responsabilidad.
- Estado operativo y publicación no se confunden ni se modifican mutuamente.
- Las familias no seleccionadas, los precios, existencias y referencias históricas se conservan.
- Las publicaciones nuevas no aprueban fotografías ni habilitan solicitudes de regulados.
- Los permisos y la validación del servidor siguen siendo obligatorios.
- Una operación masiva es atómica e idempotente; una selección obsoleta se rechaza antes de escribir.
- Los menús permanecen dentro del viewport, usan teclado y restauran el foco.
- La tabla no provoca desbordamiento de página con texto al 200%; el desplazamiento propio de la tabla se conserva cuando es necesario.

Validación: 118 pruebas PHP / 1,091 aserciones (Products + PublicCatalogRequestTest), 3 pruebas Node y 40 comprobaciones por tamaño en Chrome, más teclado nativo y foco. Cuatro tamaños: 1280×800, 768×1024, 1024×768 y 390×844. Los escenarios de navegador usan la interfaz real y una API sintética; la persistencia/autorización reales se verifican con PHPUnit sobre SQLite aislado. No se afirma prueba en dispositivos físicos ni certificación de accesibilidad.

Capturas y resultados: `evidencia/`. Compilación Vite y comprobación de sintaxis correctas. Sin nuevas dependencias ni migraciones.

### Corrección de permisos en la página real

El listado real omitía `settings.manage` al serializar los permisos hacia `inventory-config`; por eso el grupo Catálogo público quedaba oculto incluso para administradores autorizados. Se añadió ese permiso a la lista existente, conservando el filtrado por permisos efectivos. No se fuerza su concesión por nombre de rol. Una prueba HTTP del HTML real comprueba que se envía al administrador y que desaparece tras una denegación explícita. El escenario anterior del navegador utilizaba permisos sintéticos y no detectaba esta omisión. Validación de la corrección: 19 pruebas / 181 aserciones del catálogo administrativo, sin fallos.
