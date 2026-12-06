# Roles y permisos — alcance mínimo POS

Estado: PARCIAL. Se conservan las identidades reales y la administración existente. Las capacidades nuevas se publican por PermissionCatalog y se resuelven mediante AuthorizationService/InventoryAccess; no se ejecutaron seeders ni concesiones masivas en la base real.

| Acción | Capacidad |
| --- | --- |
| Registrar/recuperar borrador/cobrar propio | sales.record_own, prices.view y ubicación autorizada |
| Negociar precio solo para la venta | sales.price.override o products.manage; referencia esperada y auditoría |
| Alta básica desde POS | sales.catalog.capture o products.manage; identidad explícita; sin editar producto existente/flags restringidos |
| Guardar precio faltante permanente | products.manage; combinación nueva solamente en la matriz POS |
| Cancelar venta pagada | Mecanismo existente de solicitud/revisión independiente |

El perfil cashier incorpora las dos capacidades ordinarias específicas. Roles configurados conservan su configuración; los defaults solo se usan donde el mecanismo existente ya los usaba. La administración de usuarios, costos, catálogo completo y permisos no se obtiene por sales.catalog.capture. Una denegación explícita sigue prevaleciendo.

Criterios, cambios, pruebas, flujo, clases y casos de uso del incremento están en [POS-05/POS-16](../M01-pos/tareas/POS-05-precios-por-tipo.md). Estado completo del módulo y brechas en la auditoría histórica [AUD-03](../AUD-03-funcionalidades.md), que debe leerse junto con este avance posterior. Crédito, descuentos y cuentas de temporada aún requieren integrar sus acciones específicas sin conceder privilegios por pertenencia comercial.

Diagramas del incremento: [flujo](flujo.md), [clases](clases.md), [casos de uso](casos-de-uso.md).
