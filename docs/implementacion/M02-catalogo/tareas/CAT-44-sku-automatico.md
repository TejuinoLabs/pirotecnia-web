# CAT-44 — SKU automático

Fecha: 2026-12-11. Implementado, sin migraciones ni regularización de datos históricos.

## Comportamiento

En una nueva alta ya no es obligatorio capturar el SKU. Los campos indican que se genera al guardar; también aplica a nuevas presentaciones y al alta rápida del POS web y Flutter. Si se captura una referencia explícita se conservan su valor y sus validaciones de unicidad.

El servidor asigna `PSR-` seguido de un ULID. No se deduce de nombres, cantidades de registros ni equivalencias físicas. La primera presentación comparte la identidad del producto principal; las adicionales reciben referencias propias. Guardar un borrador no crea productos ni reserva referencias. El SKU definitivo aparece en la ficha después de crear el producto.

No se regeneran referencias durante una edición ni se rellenan masivamente productos antiguos. Preparar una presentación individual de un producto heredado conserva su referencia original, incluso cuando procede del CSV. Las autorizaciones, revisión documental, identificación física, precios y existencias conservan sus reglas.

## Implementación

`ProductCatalogService::generateSku()` es el generador compartido. Comprueba productos, presentaciones y referencias CSV; los índices únicos existentes protegen la persistencia. `save()` lo utiliza únicamente en nuevas altas sin referencia. `ProductAuthoringService::publish()` completa las referencias dentro de la operación idempotente antes de persistir y mapear precios. `ProductPresentationCatalog` completa nuevas referencias y reutiliza la referencia base cuando corresponde. Los dos servicios de captura POS reutilizan el generador; la captura de catálogo lo invoca dentro del callback idempotente, para devolver la misma identidad al reintentar.

Las vistas dejan de exigir SKU para nuevas presentaciones; editar una presentación existente conserva la validación obligatoria. Flutter permite enviar el campo vacío y muestra la asignación automática en su etiqueta. No se incorporan columnas, tablas ni fuentes de identidad paralelas.

```mermaid
flowchart TD
    A[Alta autorizada] --> B{Referencia capturada}
    B -->|Sí| C[Validar y conservar referencia]
    B -->|No| D[Generar PSR + ULID en servidor]
    C --> E[Guardar producto y presentaciones en transacción]
    D --> E
    E --> F[Guardar resultado idempotente]
    F --> G[Mostrar ficha con SKU definitivo]
```

## Aceptación y pruebas

- Crear sin SKU permite avanzar, guardar borrador y publicar.
- Presentaciones múltiples reciben referencias distintas; la principal coincide con el producto.
- Repetir una publicación o captura devuelve el mismo producto y referencias.
- Editar nombres conserva el SKU; referencias explícitas e identidades CSV heredadas permanecen intactas.
- No se generan movimientos de inventario por asignar SKU.
- Flutter permite altas con SKU explícito o vacío sin perder la presentación seleccionada ni la cantidad.

Validación ejecutada: suites PHP de Productos, captura POS y borradores; suites Node de autoría y captura; pruebas widget y análisis de los archivos Flutter afectados; compilación de vistas Blade, Pint y `git diff --check`. Los casos históricos sin SKU se representan explícitamente en sus fixtures para conservar la cobertura del modelo anterior.
