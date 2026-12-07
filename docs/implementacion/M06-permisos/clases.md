# Permisos mínimos POS — clases

[Acciones y evidencia](../M01-pos/tareas/POS-05-precios-por-tipo.md).

```mermaid
classDiagram
    CashierController --> PosPriceService
    CashierService --> PosPriceService
    PosDraftPresenter --> PosPriceService
    PosPriceService --> ProductPresentationCatalog
    PosPriceService --> ProductCatalogGrouping
    PosPriceService --> Fixed
    PosCatalogCaptureService --> PosPriceService
    InventoryAccess --> AuthorizationService
    AuthorizationService --> PermissionCatalog
```

Diagrama transversal nuevo: [navegación administrativa](navegacion/clases.md).
