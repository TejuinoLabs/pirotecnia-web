# Brechas de reglas de negocio (sin cambios de dominio)

| ID | Observación y fuente | Clasificación | Acción |
|---|---|---|---|
| GAP-01 | `PermissionCatalog::profiles()['cashier']` conserva sales.price.override y sales.catalog.capture; CanonicalRoles cashier contiene un conjunto diferente. | Existente con permisos potencialmente distintos por historia de seed | No unificar durante UI/UX; revisar roles efectivos y trazabilidad de migración en entorno aislado. |
| GAP-02 | `CanonicalRoles` branch_manager incluye pos.accounts.checkout, pero el requisito dice que vender requiere autorización de cajero. | Inconsistencia potencial; capacidad efectiva depende de otras fronteras de venta | No cambiar permisos; cubrir checkout con fixture de encargado sin cajero antes de decidir. |
| GAP-03 | Organizador externo no recibe events.* global; acceso requiere vínculos. | Existente con alcance; dashboard especializado no verificable en esta inspección | No conceder acceso global para mostrar tarjetas. |
| GAP-04 | Puestos admiten saldo a favor y personas tienen reglas distintas de sobrepago. | Regla solicitada; cálculo no reimplementado | Escenarios $5,000 − $1,000 frente a abonos $10,000/$3,000 requieren pruebas del módulo; no usar cifras inventadas en dashboard. |
| GAP-05 | Roles técnicos pueden ver módulos por capacidades de evento/almacén; menú no implica autorización de cada registro. | Existente | Mantener pruebas de scoping y revocación. |

No se modificaron seeders, precios, existencias, contratos ni autorizaciones como parte de estas correcciones de navegación. La existencia de una definición de rol no prueba su asignación en producción, que no se consultó.
