# CAT-38 · Grupo de venta masivo y clasificación por familias

2026-12-07 · **EN_VALIDACION**. Decisión del propietario: familias sustituyen a categoría en la interfaz del catálogo; el grupo de venta debe poder asignarse a todos los productos seleccionados.

## Uso

En Productos, seleccionar registros, elegir **Asignar grupo de venta**, revisar la cantidad afectada y seleccionar **Juguetería pirotécnica**, **Eventos** o **Sin clasificar**. Confirmar con **Aplicar a la selección**. Se aplica solo a la selección explícita, incluido el conjunto conservado entre páginas, con el límite vigente de 200 productos por operación.

La tabla muestra Grupo de venta donde antes aparecía Categoría. El filtro, ordenamiento y chips admiten el grupo. Familias continúa como relación múltiple independiente; cambiar grupo no asigna ni retira familias. Categoría desaparece de columnas, filtros, acciones masivas y ficha de clasificación de productos. Las preferencias antiguas de columna `category` se interpretan como `sales_group`, sin invalidar las demás preferencias.

## Persistencia y seguridad

Se amplía `ProductAdminCatalog.bulk` con `action=sales_group` y el campo obligatorio `sales_group`, validado contra los valores ya admitidos: `toy`, `event`, `unclassified`. Se reutiliza `ProductCatalogService.save` para cada producto, con su auditoría, transacción exterior, bloqueos ordenados, autorización `products.manage`, versiones e idempotencia existentes. La versión incluye explícitamente `sales_group`, detectando cambios concurrentes incluso si una actualización conserva el mismo timestamp.

El listado añade el valor existente `products.sales_group`, filtro y orden. No se crean grupos, tablas ni fuentes de clasificación nuevas. Se conservan nombres, SKU, precios, inventario, familias, categorías históricas y ventas. No hay migraciones ni escrituras de datos del negocio durante esta implementación. Las pruebas de escritura usan SQLite aislado.

Los campos y contratos históricos de categoría se conservan para compatibilidad con importadores y otros módulos. No se convierten categorías a familias automáticamente. Al editar una clasificación, el campo legado conserva su valor proyectado aunque ya no se presente como control editable.

## Diagramas

```mermaid
flowchart TD
    A[Seleccionar productos explícitamente] --> B[Asignar grupo de venta]
    B --> C[Revisar cantidad y elegir grupo existente]
    C --> D[Confirmar con UUID y versiones]
    D --> E{Permisos datos y versiones válidos}
    E -->|No| F[Conservar captura y mostrar error]
    E -->|Sí| G[Guardar grupo con servicio y auditoría existentes]
    G --> H[Actualizar tabla sin cambiar familias ni valores históricos]
```

```mermaid
classDiagram
    ProductCatalogTable --> ProductAdminCatalog
    ProductAdminCatalog --> ProductCatalogService
    ProductAdminCatalog --> IdempotencyService
    ProductCatalogService --> AuditService
    ProductCatalogService --> Product : sales_group existente
```

```mermaid
flowchart LR
    A[Administrador autorizado] --> B[Seleccionar productos entre páginas]
    A --> C[Consultar y filtrar grupo]
    A --> D[Confirmar grupo para selección]
    A --> E[Reintentar la misma operación sin duplicarla]
    U[Usuario sin gestión] --> F[Servidor rechaza modificación]
```

## Aceptación y pruebas

- Todos los seleccionados reciben el grupo elegido; los demás productos no se modifican.
- Se conservan familias, categoría histórica y valores comerciales.
- Un UUID repetido conserva la respuesta idempotente; selección desactualizada responde 409 antes de escribir.
- Grupo ausente/inválido se rechaza y no se crean opciones por texto libre; sin permiso, la operación responde 403.
- La tabla refleja el grupo guardado y permite filtrar y ordenar; no aparecen controles de categoría.
- La edición de productos y la distribución compacta siguen funcionando.

[Resultados](../../evidencia/M02-grupo-venta-masivo.json). Chrome con API simulada valida conteo previo, envío del lote, fila refrescada, ausencia de categoría, preferencias, recuperación e interfaz en escritorio/teléfono. PHP verifica persistencia real en base aislada, conservación, filtro, permisos, validación, concurrencia e idempotencia. Aceptación humana pendiente, sin despliegue.
