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
