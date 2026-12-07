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

Los diagramas de la matriz editable compartida, selector móvil y guardado canónico se amplían en [CAT-22–25](tareas/CAT-22-matriz-editable.md#diagramas).

La navegación por responsabilidades, revisión conservada y transferencias se amplían en [CAT-26–31](tareas/CAT-26-administracion-catalogo.md#diagramas).

La distribución compacta, indicadores canónicos y herramientas contextuales se amplían en [CAT-32–37](tareas/CAT-32-espacio-tabla.md#diagramas).

La asignación masiva de grupo de venta y la sustitución de categoría en la interfaz se documentan en [CAT-38](tareas/CAT-38-grupo-venta-masivo.md#diagramas).
