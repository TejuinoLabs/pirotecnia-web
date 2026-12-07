# CAT-02/07 — Matriz administrativa y precios pendientes

## 1. Estado

EN_VALIDACION, 2026-12-06. Incremento M02 web/Flutter implementado; módulo global PARCIAL.

## 2. Objetivo

Consultar y completar precio por presentación física y tipo real, común a los puestos, sin duplicar productos ni alterar ventas anteriores.

## 3. Identidad

Se reutilizan `products`, presentaciones, `client_types` y `price_list_items`. Ausente/null significa pendiente; cero es explícito. No se crean tipos de ejemplo, precios por puesto ni equivalencias de precio inferidas.

## 4. Permisos

Administración con `products.manage` y consulta de precios autorizada. El vendedor conserva captura temporal y alta de combinación faltante bajo permisos existentes; no edita el precio permanente existente desde el POS.

## 5. Contrato

`/products/price-matrix` GET paginado, filtros faltantes, tipo, búsqueda y altas rápidas. PUT hasta 200 combinaciones con UUID y `expected_price`: compare-and-swap evita sobrescribir cambios concurrentes. POST `/preview` revisa CSV con encabezado `presentation_sku,client_type_id,price`; solo identidades activas existentes. Errores por fila y confirmación explícita; previsualizar no escribe. Una transacción conserva la integridad de cada lote y su auditoría.

## 6. Flujo

```mermaid
flowchart TD
    A[Administrador] --> B[Filtrar matriz real]
    B --> C[Editar precios o previsualizar CSV]
    C --> D[Validar IDs precision y duplicados]
    D --> E[Confirmar UUID y valores esperados]
    E --> F{Hubo cambio concurrente}
    F -->|Si| G[Revisar sin sobrescribir]
    F -->|No| H[Guardar lote atomico y auditar]
```

## 7. Clases

```mermaid
classDiagram
    PresentationPriceMatrixController --> PresentationPriceMatrix
    PresentationPriceMatrix --> PosPriceService
    PresentationPriceMatrix --> IdempotencyService
    PresentationPriceMatrix --> InventoryTransaction
    PresentationPriceMatrix --> AuditService
```

## 8. Casos de uso

```mermaid
flowchart LR
    A[Administrador] --> B[Localizar precios faltantes]
    A --> C[Completar altas rapidas del POS]
    A --> D[Editar lote autorizado]
    A --> E[Previsualizar y confirmar CSV]
    A --> F[Recuperar guardado con mismo UUID]
```

## 9. Pruebas

[Evidencia](../evidencia/M01-M02-validacion.json). Pruebas de matriz, autorización, comparación concurrente, lote revertido, CSV sin escritura, IDs reales y conservación de cliente legado; widget Flutter y fixture Chrome móvil con reintento idéntico. Análisis y build aprobados en el alcance documentado.

## 10. Pendientes

M02 conserva pendientes de auditoría integral de catálogo, remediación ambigua de duplicados, equivalencias abiertas y verificación administrativa física. Esta importación actualiza precios existentes; la importación general de productos mantiene su procedimiento independiente. No se modifican datos productivos ni se declara terminado todo M02.

## Matriz editable compartida (CAT-22–25)

La sección de precios y la matriz general presentan tipos reales por filas y presentaciones por columnas; en teléfono comparten la captura mediante selector de presentación. [Interacción, auditoría, arquitectura, diagramas, aceptación y pruebas](tareas/CAT-22-matriz-editable.md). Estado EN_VALIDACION, sin migraciones ni cambios de tipos o importes históricos.
