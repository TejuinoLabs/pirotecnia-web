# CAT-40–43 · Presentación única y precios adaptativos

Fecha: 2026-12-07. **EN_VALIDACION**: implementación y escenarios automáticos verificados; aceptación operativa, lector de pantalla y dispositivos físicos pendientes. M02 permanece PARCIAL. No se ejecutó regularización masiva ni migración.

## Funcionalidad

En Presentaciones se puede elegir **Presentación única** o **Múltiples presentaciones**. Estas son vistas del mismo modelo, sin una modalidad comercial ni tabla nueva. Un producto existente con una referencia muestra la vista simple; con varias conserva la administración dinámica. Cambiar de vista no escribe datos. Intentar reducir varias referencias a una muestra una explicación y conserva todas, incluso inactivas.

Si no existen presentaciones, **Preparar Unidad (c/u)** crea solamente una fila de trabajo. Hereda la unidad base registrada y la referencia principal, o la referencia CSV existente cuando falta el SKU. Si no hay unidad base se pide registrarla primero; si no hay referencia debe capturarse una antes de guardar. No se cambia automáticamente el nombre de una presentación existente a «Unidad (c/u)».

La vista individual muestra referencia, unidad física y estado de equivalencia. Nombre comercial editable, códigos, costo y controles de inventario/venta/documentación se conservan en **Configuración avanzada**. Los campos obligatorios y los permisos existentes siguen validándose en servidor. Las referencias sin vínculo físico válido se identifican para revisión, sin crear otra referencia en su lugar.

Una equivalencia existente se conserva. Para verificar **1 presentación = 1 unidad base** se exige confirmación explícita y el servidor comprueba misma identidad física principal, misma unidad registrada y multiplicador existente 1. Una referencia secundaria, una unidad distinta o un multiplicador diferente no se convierten a 1. Una unidad de referencia ya verificada no puede cambiarse por este guardado sin una revisión física separada. El valor técnico legado 1 con `equivalence_verified=false` no se presenta como equivalencia conocida ni habilita conversión física.

**Guardar sección** reutiliza el guardado por sección, versiones y solicitud idempotente. La primera presentación individual se asocia a la identidad física original; no crea un segundo producto, saldo o movimiento. Se conserva el nombre físico original y el SKU/REF histórico se valida antes de asociar. Las presentaciones adicionales continúan usando el servicio existente.

### Presentación predeterminada

Se identifica una única presentación principal de administración: la vinculada a `inventory_product_id = product_id`; si falta, la primera por ID. Se deriva de los registros existentes, sin una segunda columna de prioridad ni cambios en la selección comercial del POS. Una presentación principal inactiva no se reactiva por elegir esta vista. Añadir referencias secundarias no cambia los IDs ni el historial de la principal.

### Precios

- Una presentación: tabla sencilla de dos columnas, tipo de cliente y precio, también en teléfono. Varias: matriz existente; teléfono conserva su selector de presentación.
- Ambas interfaces son el mismo `editable-price-grid`, con las mismas celdas, teclado, indicadores, validación, detección de cambios y botón de guardado de sección.
- Se utilizan exclusivamente tipos de cliente registrados. Sin presentaciones se muestra una explicación y **Configurar presentación**. Una presentación nueva sin guardar pide guardar Presentaciones antes de configurar precios. Sin tipos existentes se pide revisión administrativa; no se crean ejemplos.
- Vacío significa pendiente, cero significa cero por revisar y un precio positivo significa configurado. Se conserva la regla actual de guardar únicamente precios positivos. No se convierte un precio vacío a cero ni se toma el precio de otro tipo.
- «Precio base» es `product_presentations.price`, heredado/sin tipo, distinto de los precios canónicos de `price_list_items` por tipo. Se conserva visible como referencia en Configuración avanzada, sin otro campo editable en esta ficha que compita con la tabla. No se borra ni se copia automáticamente. La herramienta de vinculación revisada CAT-39 sigue disponible.

## Auditoría previa y estrategia reversible

Comando de solo lectura:

```sh
php artisan catalog:audit-presentations > reporte-presentaciones.json
```

El reporte lista IDs, nombres, SKU/REF original, unidad base, presentaciones afectadas, nombres duplicados dentro del producto, equivalencias desconocidas y vínculos físicos faltantes. Un nombre repetido es una señal de revisión, no prueba de identidad duplicada. Incluye conteos de referencias históricas de precios, ventas y compras. No modifica datos ni aplica propuestas.

Muestra local: 219 productos principales; 120 sin presentaciones, 14 con una y 85 con varias; 203 presentaciones con equivalencia sin verificar y precio base heredado registrado; cero grupos de nombres duplicados y cero vínculos físicos faltantes. Los 203 precios heredados no se consideran precios por tipo configurados. El reporte completo se preparó en `/private/tmp/psr-presentation-audit.json` con acceso restringido al usuario; la evidencia del repositorio solo conserva conteos. Los datos son una fotografía de esta base local, no una certificación de producción.

**No se aplicó una regularización masiva.** Procedimiento preparado:

1. Generar y revisar el reporte por producto. Separar identificación ausente, unidades desconocidas, conflictos y duplicados; no suponer que todos los productos sin presentaciones son unidades individuales.
2. Antes de un lote real, obtener respaldo verificable y snapshot de productos, presentaciones, variantes CSV, mappings y referencias históricas; registrar IDs, valores anteriores y hash. El reporte es diagnóstico, no reemplaza ese respaldo.
3. Para un caso individual revisado, preparar la fila desde la ficha y revisar referencia/unidad/seguridad antes de **Guardar sección**. Confirmar equivalencia solo si existe evidencia física suficiente. Los casos ambiguos permanecen pendientes.
4. Guardar mediante servicios/transacciones/versiones existentes. Comparar después los mismos IDs, relaciones de ventas/compras, precios por tipo y cantidades. No borrar, fusionar ni reasignar referencias históricas. Una conversión a múltiples añade referencias explícitas, conservando la original.
5. Reversión por defecto **aditiva**: desactivar una presentación creada incorrectamente mediante el flujo autorizado, conservando su vínculo e historial; no devolverla a inexistente ni borrar ventas. Restaurar metadatos anteriores exige una intervención autorizada con el snapshot y comprobación de que no hay cambios posteriores. Si ya se usó, corregir con trazabilidad conservando IDs; no ejecutar un rollback destructivo.
6. El programa de reparación CSV y su reversión auditada siguen limitados a sus propios registros/lotes. No se usan como reversión genérica de esta interfaz. Una reparación masiva con aplicación y rollback específicos queda pendiente de revisión y autorización; este incremento entrega diagnóstico y flujo individual, sin ejecutarla.

## Arquitectura y persistencia

No cambian modelos, esquema ni tablas. `ProductAuthoringService` proyecta la referencia inicial existente y conserva el guardado por sección. `ProductPresentationCatalog::save` admite dos atributos de transporte: `use_base_reference` para asociar la primera fila a la identidad original y `base_unit_confirmed` para confirmar equivalencia bajo condiciones verificadas; no se guardan como columnas nuevas. La equivalencia permanece en `equivalence_verified`/`multiplier_to_base`, sin otra fuente.

La fila se inicializa usando `ProductCatalogGrouping` existente y después se actualiza la presentación de la misma identidad. Una nueva solicitud basada en una versión obsoleta se rechaza; repetir la misma solicitud idempotente no duplica registros. La unidad base, el SKU/REF y la pertenencia de la presentación se verifican dentro de la transacción y bajo el bloqueo del principal. El nombre físico del principal se preserva al editar su presentación.

`presentationMode` es estado de visualización Alpine; se conserva como metadato privado del borrador (`_presentationMode`), sin participar en precios o inventario. Las filas y sus IDs son los mismos al cambiar de vista o de sección. `is_default` y `base_unit` son proyecciones derivadas, ignoradas como escritura por el servicio. No se agrega un modelo independiente de presentación única.

El informe usa consultas de conjunto y agrupación en memoria, sin una consulta por producto. Está destinado al diagnóstico administrativo local completo. Los guards HTTP `products.manage`, consulta de precios y controles documentales continúan activos; la visibilidad de botones no sustituye autorización. La concurrencia real de MySQL no se certifica mediante SQLite.

## Diagramas

```mermaid
flowchart TD
    Producto[Ficha de producto] --> Cuenta{Presentaciones registradas}
    Cuenta -->|0| Preparar[Preparar Unidad c/u en copia de trabajo]
    Cuenta -->|1| Simple[Vista de presentación única]
    Cuenta -->|Varias| Multiple[Vista de múltiples presentaciones]
    Preparar --> Revisar[Revisar referencia y unidad base]
    Revisar --> Guardar[Guardar sección con permiso y versión]
    Guardar --> Simple
    Simple --> Agregar[Añadir otra referencia explícitamente]
    Agregar --> Multiple
    Multiple --> Conservar[No reducir ni eliminar referencias al cambiar de vista]
```

```mermaid
flowchart LR
    Precios[Sección Precios] --> N{Referencias disponibles}
    N -->|Ninguna| Accion[Explicación y Configurar presentación]
    N -->|Una| Tabla[Tabla por tipo de cliente]
    N -->|Varias| Matriz[Matriz existente]
    Tabla --> Celdas[editable-price-grid]
    Matriz --> Celdas
    Celdas --> Guardado[Guardado canónico por sección]
    Guardado --> Listas[price_list_items]
```

```mermaid
classDiagram
    ProductAuthoringUI --> ProductAuthoringService : API y versiones
    ProductAuthoringUI --> EditablePriceGrid : celdas compartidas
    ProductAuthoringService --> ProductPresentationCatalog
    ProductPresentationCatalog --> ProductCatalogGrouping
    ProductPresentationCatalog --> ProductCatalogService
    ProductPresentationCatalog --> ProductPresentation : guarda filas existentes
    ProductPresentation --> Product : identidad física
    ProductAuthoringService --> PresentationPriceMatrix
    PresentationPriceMatrix --> PosPriceService
    ProductPresentationCatalog --> AuditService
    class ProductPresentationCatalog {
        rows(actor, product)
        save(actor, product, input, presentation)
        auditReport()
    }
```

`ProductAuthoringUI` y `EditablePriceGrid` representan fábricas Alpine, no clases ni tablas adicionales de dominio.

```mermaid
flowchart LR
    Gestor[Usuario con products.manage] --> Preparar([Preparar presentación individual])
    Gestor --> Vistas([Cambiar vista conservando referencias])
    Gestor --> Revision([Revisar unidad base y controles])
    Gestor --> Persistir([Guardar con versión y auditoría])
    Autorizado[Gestor con consulta de precios] --> Precios([Capturar precios por tipo real])
    Administrador[Operador administrativo local] --> Informe([Generar y revisar reporte previo])
    Informe --> Estrategia([Planificar regularización y reversión sin aplicar lote])
```

## Aceptación y validación

| Escenario | Resultado |
| --- | --- |
| Sin presentaciones | Explicación con acción; preparar hereda unidad/referencia, no persiste hasta guardar. |
| Unidad desconocida | Preparación bloqueada con orientación; no se infiere equivalencia. |
| Referencia individual | Una fila, tabla de precios sencilla, identificación y seguridad conservadas. |
| Equivalencia 1 | Solo confirmación explícita sobre identidad/unidad base; se rechazan unidades distintas o referencias secundarias. |
| Múltiples | Matriz dinámica y selector móvil; cambiar de vista no elimina ni duplica referencias. |
| Histórico | IDs, nombre físico, SKU/REF, precio por tipo y enlace de compra conservados; ninguna existencia creada. |
| Precios | Pendiente/cero/configurado distintos; sin fallback de otro tipo ni creación de precios ficticios. |
| Predeterminada | Exactamente una proyección principal cuando hay filas, estable al añadir secundarias. |
| Borrador/navegación | Captura y modo conservados; validaciones/concurrencia/idempotencia existentes. |
| Permisos | Intento de guardar sin autorización rechazado en servidor. |
| Auditoría | Reporte de faltantes/duplicados sin escrituras; preflight reproducible. |

Verificación: suite completa PHP **500 pruebas / 5,172 aserciones**; autoría del alcance **19 / 154**; **64 pruebas Node**; Pint y build aprobados. Chrome aislado verifica los tres escenarios en 1280×800 y 390×844, texto al 200%, conservación de captura, precios y cambio de vista; se comprueban además regresiones de wizard, edición y fotografía. [Resultados y capturas](../../evidencia/M02-presentacion-unica/README.md).

La CLI predeterminada del equipo apuntaba a PHP 8.6, incompatible con las dependencias instaladas por deprecaciones; las verificaciones se ejecutaron con el binario PHP 8.5 disponible, sin cambiar PHP global ni dependencias. Pendientes aceptación humana del flujo, evidencia física de equivalencias, lector de pantalla y dispositivos físicos. No se marca completada ni se aplica el lote de los 120 registros.
