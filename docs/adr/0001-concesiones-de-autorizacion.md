# ADR 0001 — Extender autorización con concesiones completas

Fecha: 2026-12-18. Estado: implementada localmente en Fase 1; sin activación de cuentas de negocio.

## Contexto

El catálogo, roles múltiples, permisos directos, denegaciones y contrato móvil ya existen. El pivot y los scopes por persona no permiten atribuir un ámbito, límite y vigencia al permiso que lo originó. Cruzarlos produciría escalación entre sucursales. La muestra local tiene una única vía Admin; una migración implícita puede perderla.

## Decisión

Mantener autenticación, identidades, IDs, contraseñas y catálogos. Añadir concesiones de rol y permiso con el mismo ciclo auditable, referencias al catálogo actual y metadatos de ámbito/vigencia/límites. Extender `AuthorizationService` con un único punto de decisión que, para cuentas migradas explícitamente, exige cobertura completa de una concesión. `AssignmentResolver` resuelve esas filas; no autentica ni crea otro universo de permisos.

Separar versión 1 compatible de versión 2 estricta con un campo por cuenta, inicialmente 1. Nunca evaluar `nuevo || legado`. Las entradas sin contexto solo reciben concesiones globales ilimitadas en versión 2. El rol principal se conserva como dato legado y presentación; no restaura permisos revocados. Mantener denegaciones globales con prioridad; no inventar denegaciones parciales por ámbito.

Usar dos tablas con FKs precisas para rol/permiso, no una relación polimórfica sin integridad. Serializar escritores administrativos en orden de roles y destinatario; UUID único por destinatario y clase, comprobación cruzada dentro del lock, misma intención inmutable. Conservar revocaciones en vez de eliminar filas.

Conservar recuperación permanente y contratos móviles actuales. Semillas idempotentes identifican doce roles lógicos sin reasignar personas ni reescribir configuraciones. Aplicar techos conservadores a las concesiones nuevas cuando un perfil legado sea más amplio.

## Alternativas descartadas

- Otra librería RBAC: no falta autenticación ni catálogo; duplicaría la resolución y la migración.
- Combinar listas planas de roles/scopes/límites: no identifica una concesión completa y puede autorizar en una sucursal incorrecta.
- Activar todas las cuentas o copiar scopes automáticamente: el origen e identidad aún requieren revisión.
- Recuperar borrando tablas o restaurando el resolvedor antiguo tras activación: perdería auditoría o reactivaría privilegios revocados.

## Consecuencias

La transición requiere revisar concesiones y migrar consumidores por fase. Concesiones acotadas no habilitan automáticamente los endpoints antiguos ni una navegación contextual móvil. No hay despliegue ni migración de cuentas en esta entrega. La recuperación posterior a activación exige código que entienda versión 2, sin borrar esquema ni historia. Evidencia, pruebas y riesgos en [fase-1.md](../accesos/fase-1.md).
