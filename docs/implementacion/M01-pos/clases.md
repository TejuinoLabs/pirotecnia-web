# M01-pos — clases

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

## Presentación web actual

La redistribución no modifica el flujo transaccional anterior. Ver los [diagramas de flujo, componentes y casos de uso de POS-23/24 y ACC-07](tareas/POS-23-distribucion-catalogo.md): catálogo protagonista, cuatro densidades, orientación y único carrito existente. Los diagramas de este archivo conservan su alcance de dominio previo.
