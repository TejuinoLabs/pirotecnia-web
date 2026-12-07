# Permisos mínimos POS — flujo

[Acciones y evidencia](../M01-pos/tareas/POS-05-precios-por-tipo.md).

```mermaid
flowchart TD
    A[Elegir tipo real] --> B[Buscar presentacion elegida]
    B --> C{Existe precio de esa combinacion}
    C -- Si --> D[Mostrar cotizacion]
    C -- No --> E[Captura explicita]
    E --> F{Guardar permanente autorizado}
    F -- Si --> G[Insertar combinacion unica ausente]
    F -- No --> H[Precio temporal de esta venta]
    D --> I[Servidor valida referencia y precio]
    G --> I
    H --> I
    I --> J[Instantanea historica en partida y recibo]
```

Diagrama transversal nuevo: [navegación administrativa](navegacion/flujo.md).
