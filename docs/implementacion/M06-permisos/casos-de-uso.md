# Permisos mínimos POS — casos-de-uso

[Acciones y evidencia](../M01-pos/tareas/POS-05-precios-por-tipo.md).

```mermaid
flowchart LR
    V[Vendedor autorizado] --> A([Elegir tipo y presentacion])
    V --> B([Capturar precio faltante solo para venta])
    V --> C([Negociar precio existente sin editar catalogo])
    V --> D([Crear producto identificado o presentacion])
    Admin[Administrador de productos] --> E([Completar combinacion faltante permanente])
```

Diagrama transversal nuevo: [navegación administrativa](navegacion/casos-de-uso.md).
