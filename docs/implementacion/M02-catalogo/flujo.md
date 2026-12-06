# M02-catalogo — flujo

Núcleo de contado implementado. [Contrato, pruebas y límites](../M01-pos/tareas/POS-03-carrito-persistente.md); [precios](../M01-pos/tareas/POS-05-precios-por-tipo.md).

```mermaid
flowchart TD
    A[Recuperar borrador del operador] --> B[Preparar carrito]
    B --> C[Guardar revision y request_id]
    C --> D{Revision vigente}
    D -- No --> E[Conservar cambios locales y recuperar explicitamente]
    D -- Si --> F[Esperar guardado antes de cobrar]
    F --> G[Congelar solicitud cifrada payment_pending]
    G --> H[CashierService con UUID del borrador]
    H --> I[Venta y borrador confirmed en transaccion]
    G -- Respuesta perdida --> J[GET current y repetir mismo cuerpo]
    J --> H
    H -- Rechazo comprobado --> B
```
