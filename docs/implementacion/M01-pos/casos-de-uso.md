# M01-pos — casos-de-uso

Núcleo de contado implementado. [Contrato, pruebas y límites](../M01-pos/tareas/POS-03-carrito-persistente.md); [precios](../M01-pos/tareas/POS-05-precios-por-tipo.md).

```mermaid
flowchart LR
    A[Operador autorizado]
    subgraph POS[POS contado]
        B([Continuar venta al recargar])
        C([Resolver conflicto entre pestañas])
        D([Recuperar cobro ambiguo])
        E([Descartar preparacion sin cobrar])
    end
    A --> B
    A --> C
    A --> D
    A --> E
```

## Presentación web actual

La redistribución no modifica el flujo transaccional anterior. Ver los [diagramas de flujo, componentes y casos de uso de POS-23/24 y ACC-07](tareas/POS-23-distribucion-catalogo.md): catálogo protagonista, cuatro densidades, orientación y único carrito existente. Los diagramas de este archivo conservan su alcance de dominio previo.
