# M02-catalogo — casos-de-uso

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
