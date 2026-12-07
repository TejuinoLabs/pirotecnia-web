# M03 — Inventario

Estado: **PARCIAL**, 2026-12-06. Núcleo operativo implementado en web/Flutter y en validación; sin despliegue ni escrituras de negocio en MySQL por este incremento.

Se reutilizan catálogo, movimientos inmutables, conteos, traslados con recepción, reservas automáticas, políticas de mínimo por ubicación y captura revisada. Este incremento distingue inventario sin registro, registro parcial y cero verificado; muestra pendientes de ventas/entregas; clasifica alertas sin declarar agotado un registro ausente; incorpora filtros documentales y exportación de Kardex en web/app.

| Tarea | Estado comprobado |
| --- | --- |
| INV-01 | EN_VALIDACION: catálogo existente, baja lógica e historial; consulta por área/ubicación y presentación. |
| INV-02 | EN_VALIDACION: movimientos autorizados, auditados y recuperables; traslados con recepción real y conteo con comparación de saldo. |
| INV-03 | PARCIAL: estados físico/reservado/disponible/desconocido/parcial y pendientes implementados; equivalencias abiertas siguen DP-26. |
| INV-04 | EN_VALIDACION: venta/entrega con faltante administrativo y conciliación por existencia actual, sin segundo descuento. |
| INV-05 | EN_VALIDACION: mínimos, agotamiento verificado, ausencia de registro, conciliación pendiente y eventos; notificaciones internas por transición. |
| INV-06 | EN_VALIDACION: reservas existentes al crear/cambiar/cancelar; salida física independiente. Política adicional de reasignación DP-24 pendiente. |
| INV-07 | EN_VALIDACION: historial y CSV con filtros de ubicación/producto/movimiento/origen/venta/traslado/operación comercial. |
| INV-08 | PARCIAL: manual y contratos de captura revisada existentes; validación de voz/foto/proveedores/dispositivos corresponde a M10. |

- [Contrato, cambios, diagramas y límites](tareas/INV-03-estados-y-trazabilidad.md)
- [Evidencia de validación](../evidencia/M03-validacion.json)
- [Plan maestro](../../PLAN_MAESTRO_PIROTECNIA_SAN_RAFAEL.md)

Validación: 438 pruebas Laravel/4441 aserciones, 127 Flutter de inventario/POS/comercial y 29 Node aprobadas. Análisis del alcance Flutter y build aprobados; Chrome móvil simulado 22 aserciones, incluidos texto al 200% y recuperación de conteo. SQLite no certifica bloqueos/concurrencia MySQL. Pendientes: prueba operativa con conteo físico real, empaques abiertos, autorizaciones especiales y canales nativos aplicables.
