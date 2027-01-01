# ADR: productos reales sobre las reservas y custodia existentes

Fecha: 2026-12-31. Estado: implementado localmente, pendiente de revisión/despliegue autorizado.

## Decisión

Extender los requerimientos y asignaciones existentes con snapshots históricos, presentación, cobertura administrativa, origen de división, clase/motivo manual y decisión de control de existencias. Derivar los estados desde reservas, pickings verificados, entregas, recibos y custodia confirmados. Mantener las operaciones comerciales separadas.

```mermaid
flowchart LR
  A[Paquete contratado] --> B[Snapshot del requerimiento]
  B --> C[Asignaciones reales manuales]
  C --> D[Reserva central cuando aplica]
  D --> E[Picking físico parcial o completo]
  E --> F[Entrega y acuse independiente]
  F --> G[Salida central única]
  G --> H[Custodia existente]
  H --> I[Ingreso validado o consumo declarado]
  I --> J[Conciliación logística]
```

## Motivos

La captura física anterior admite una referencia por requerimiento, mientras las reservas y la custodia ya permiten múltiples asignaciones. Duplicar el ledger produciría dos fuentes de existencias. Sobrescribir una asignación preparada perdería evidencia. Usar cantidad física como cobertura mezclaría unidades distintas. Inferir sustituciones o consumo modificaría decisiones reservadas al personal competente.

## Consecuencias

- Las divisiones conservan fuente y remanente exacto. Los reintentos usan UUID, versión y transacción del módulo existente.
- Un artículo no controlado tiene trazabilidad administrativa sin saldos ficticios.
- Los equipos identificados conservan selección de unidades y confirmación nativas.
- La automatización de asignaciones se desactiva al adoptar cambios manuales; las modificaciones comerciales posteriores requieren revisar la preparación.
- No hay backfill histórico ni recálculo de costos. Sin evidencia del costo original, costo/rentabilidad real permanecen sin determinar.
- Contratos API aditivos; mismo repositorio móvil, persistencia, permisos y sistema visual.
