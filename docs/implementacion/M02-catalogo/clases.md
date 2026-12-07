# M02-catalogo — clases

Núcleo de contado implementado. [Contrato, pruebas y límites](../M01-pos/tareas/POS-03-carrito-persistente.md); [precios](../M01-pos/tareas/POS-05-precios-por-tipo.md).

```mermaid
classDiagram
    CashierController --> PosDraftService
    PosDraftService --> PosDraftPresenter
    PosDraftService --> InventoryTransaction
    PosDraftService --> CashierService
    PosDraftPresenter --> PosPriceService
    PosDraftPresenter --> InventoryAvailabilityService
    CashierService --> SaleService
    PosScreen --> PosModel
    PosModel --> PosDraftSync
```

Los diagramas de la matriz editable compartida, selector móvil y guardado canónico se amplían en [CAT-22–25](tareas/CAT-22-matriz-editable.md#diagramas).

La navegación por responsabilidades, revisión conservada y transferencias se amplían en [CAT-26–31](tareas/CAT-26-administracion-catalogo.md#diagramas).

La distribución compacta, indicadores canónicos y herramientas contextuales se amplían en [CAT-32–37](tareas/CAT-32-espacio-tabla.md#diagramas).

La asignación masiva de grupo de venta y la sustitución de categoría en la interfaz se documentan en [CAT-38](tareas/CAT-38-grupo-venta-masivo.md#diagramas).
