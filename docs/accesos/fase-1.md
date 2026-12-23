# Fase 1 — Autorización compatible

Implementación local del 18 de diciembre de 2026. Documento rector: [maestro](../CODEX_Accesos_y_Clientes_San_Rafael.md). Estado y resultados: [bitácora](avance.md). La fase entrega la base de autorización de Laravel; no activa cuentas reales ni anticipa el piloto, la navegación contextual o las integraciones de las fases 2–8.

## Decisión y componentes reutilizados

Se extienden `AuthorizationService`, `AuthorizationAdmin`, `PermissionCatalog`, `PreparationPermissions`, el catálogo `roles/role_permissions/permissions`, `InventoryAccess`, las rutas compartidas de autorización, Passport y `AuditService`. No se añade una librería, guard, contraseña o sistema RBAC independiente. La [decisión técnica](../adr/0001-concesiones-de-autorizacion.md) explica la separación entre compatibilidad y concesiones.

La migración aditiva `2027_01_11_000001_extend_scoped_authorization.php` incorpora:

- `users.authorization_version`, inicialmente **1** para todas las cuentas. Ninguna semilla la cambia.
- `roles.canonical_key`, nullable y única: identidad lógica sin reemplazar IDs ni configuraciones existentes.
- `authorization_role_assignments` y `authorization_permission_assignments`: extensiones del mismo catálogo para ámbito, recurso, inicio, vencimiento, límites enteros, otorgante, motivo, UUID de petición y revocación con autor y motivo. No se borran las concesiones revocadas.
- FKs restrictivas, unicidad por usuario/petición e índices de usuario, revocación y ámbito. El escritor bloquea roles en orden estable y después al destinatario; comprueba también la reutilización del UUID entre ambas tablas. Una misma petición con otra intención devuelve 409.

No se copian automáticamente los scopes planos anteriores: no permiten reconstruir qué rol originó una facultad. No se deduplican personas, empleados, relaciones comerciales o filas históricas.

## Resolución y compatibilidad

| Entrada | Cuenta versión 1 | Cuenta versión 2 |
|---|---|---|
| Comprobación anterior sin contexto | Resolvedor legado aislado: rol principal, pivot y permisos directos; denegaciones vigentes | Solo concesiones actuales globales y sin límites pendientes de evaluar |
| Policy `scoped-access` con contexto | Denegada; nunca intenta el permiso plano como alternativa | Exige que una concesión completa cubra permiso, ámbito, recurso, vigencia y todos sus límites |
| Rol principal y pivot antiguos | Compatibilidad para módulos aún pendientes | Conservados en datos/presentación; no conceden permisos en el resolvedor |
| Permiso directo anterior | Compatibilidad existente | No concede facultades; debe existir una concesión nueva |
| Denegación explícita | Prevalece sobre roles y permisos | Prevalece sobre todas las concesiones, incluso otro rol |

`AccessContext` lo construye el servidor desde el recurso real; `resource()` comprueba su existencia. Admite `global`, `warehouse`, `sale_location`, `event` y `commercial_account`. No convierte un ámbito en otro por compartir un ID. Los servicios de cada dominio siguen obligados a validar relación, estado, sucursal/caja/turno y campos sensibles al migrarse en sus fases. Un permiso global tampoco elimina esas reglas.

Los límites se expresan con enteros (por ejemplo, puntos base para porcentajes o unidades monetarias menores). El contexto debe proporcionar cada magnitud limitada por la concesión. Omitirla deniega la acción. Dos concesiones de 1000 y 500 puntos base no autorizan 1500. No se combinan permiso de una concesión y sucursal de otra. Inicio inclusivo y vencimiento exclusivo, normalizados en UTC. Una cuenta o rol inactivo no concede acceso. No se añade caché de permisos.

La compatibilidad `events.prepare` → acciones actuales de preparación conserva también su denegación maestra. El antiguo permiso móvil de excepción deja de tener efecto en cuentas migradas: `TechnicianEventService::canOverride()` consulta el resolvedor nuevo en ese modo.

El contrato móvil mantiene **las mismas claves**: `roles`, `permissions`, `modules`, `commercial_accounts`, `revision`. Las concesiones acotadas no se convierten en facultades globales en ese payload ni en los selectores de personal. La revisión de cuentas migradas incorpora las concesiones para detectar revocaciones aunque el conjunto de permisos globales siga vacío. Los contextos consumibles por Flutter pertenecen a fase 3; no se modificó Dart ni se promete navegación contextual en esta fase.

## Catálogo de doce roles

`ScopedAuthorizationSeeder` se ejecuta desde `AuthorizationSeeder`. Reutiliza equivalentes, crea únicamente los ausentes y etiqueta la clave lógica. Repetirlo no reemplaza configuraciones ni asignaciones. No crea usuarios Root ni concede roles a personas. Para concesiones nuevas se aplica un techo conservador de facultades por rol; no se amplía una configuración existente que tenga menos permisos.

| Clave lógica | Registro reutilizado o nuevo | Tratamiento en esta fase |
|---|---|---|
| root | `root` | Facultades del catálogo; administración técnica reservada |
| general_admin | nuevo `general_admin` | Excluye `platform.admin`, `system.setup`, `mobile.protocol.manage`; Admin legado no es equivalente |
| event_coordinator | `operations_manager` | Perfil actual de coordinación; desglose funcional pendiente de fase 4 |
| warehouse_manager | `warehouse_manager` | Perfil actual con techo que excluye `products.manage` |
| technician | `technician` | Perfil técnico actual y restricciones de asignación del dominio |
| operations_supervisor | nuevo homónimo | Lectura de checklists/eventos asignados y revisión de incidencias |
| cashier | `cashier` | Excluye por defecto excepciones de precio y captura rápida de catálogo |
| branch_manager | nuevo homónimo | Base conservadora: inventario, ventas y clientes en su ámbito; vender exige otra concesión |
| finance_manager | `finance_manager` | Perfil financiero actual; ampliaciones según fase 5 |
| customer | `website_customer` | Sin facultades internas; vínculo comercial separado |
| distributor | `commercial_partner` | Sin facultades internas; membresía comercial separada |
| event_organizer | nuevo homónimo | Sin acceso interno ni relaciones empresariales automáticas |

No se agregan nombres de permiso al catálogo en esta fase: Root/Admin legados que toman todo el catálogo no reciben capacidades nuevas por ese mecanismo. No se retira la amplitud histórica de Admin en los módulos pendientes. Las facultades reservadas no se pueden otorgar por el nuevo ciclo sin Root válido.

## API del ciclo de concesiones

Rutas con autenticación existente y throttle, compartidas por API y sesión web:

| Método | Sufijo bajo `/authorization` | Resultado |
|---|---|---|
| POST | `/users/{user}/assignments` | Prepara una concesión de rol o permiso; no migra la cuenta |
| POST | `/users/{user}/activate-scoped` | Activa explícitamente versión 2 tras validar facultades y recuperación |
| DELETE | `/users/{user}/assignments/{role\|permission}/{id}` | Revoca únicamente la concesión indicada, conservando historia |

Prefijos reales: `/api/authorization` y `/inventory/operations/authorization`. El actor requiere `users.update` y `permissions.assign`; un administrador delegado migrado debe acreditar además ámbito, límites y vigencia de lo delegado. El adaptador administrativo legado admite Root/Admin existentes para preparar la transición; no transforma un permiso plano de otro perfil en capacidad para delegar ámbitos. Otorgar Root exige Root incluso si su configuración estuviera vacía.

Ejemplo ficticio de body para preparar una concesión:

```json
{
  "kind": "permission",
  "permission": "sales.price.override",
  "scope_type": "sale_location",
  "scope_id": 123,
  "limits": {"discount_bps": 1000},
  "expires_at": "2027-02-01T00:00:00Z",
  "reason": "Autorización revisada para la sucursal",
  "request_id": "1ac11568-78ee-40ec-9758-b117a239650b"
}
```

El ID es ilustrativo, no una sucursal configurada. Para rol se usa `kind: role` y `role_id`, sin `permission`. Global exige recurso nulo; los otros ámbitos exigen uno real. Activar/revocar requieren motivo. No existe endpoint para volver a versión 1. El editor legado rechaza reemplazar roles, permisos o scopes de cuentas migradas; denegaciones y estado conservan sus controles actuales. Los detalles de UI, invitaciones y administración delegada integral se completan en fase 2.

Las escrituras auditadas conservan actor, petición HTTP cuando existe, acción, recurso, ámbito y metadatos. Activación/revocación guardan antes/después; alta de concesión registra el nuevo estado. No se auditan contraseñas ni tokens.

## Administración recuperable

Se protege la última cuenta activa Root/Admin con `platform.admin`, `users.update`, `roles.manage` y `permissions.assign`. En versión 2 debe existir una concesión global completa, sin límites y **sin vencimiento**, que cubra esas facultades. Una concesión temporal no reemplaza la última recuperación permanente. Una vez que hay concesiones Root, también se conserva una cuenta Root recuperable. Los fallos revierten la transacción, incluida la activación de modo.

La muestra de fase 0 tiene un Admin y ningún usuario Root. Esta fase no inventa su identidad, no lo reclasifica ni crea una credencial de recuperación. Para introducir Root en ese entorno sigue pendiente un bootstrap explícitamente autorizado y controlado; no se sortea desde la API.

## Verificación y operación local

La [matriz de fase 1](matriz-fase-1.md) vincula reglas con pruebas. La [evidencia](evidencia/fase-1-verificacion.json) contiene los resultados finales, sin datos personales. Las pruebas PHP usan SQLite en memoria y almacenamiento temporal. El ensayo MySQL crea un esquema sintético nuevo, aplica la migración real, reejecuta semillas y prueba dos roles y revocación parcial; elimina únicamente ese esquema al terminar.

Comandos reproducibles (PHP 8.5 de Herd y dependencias ya instaladas):

```sh
env APP_ENV=testing APP_DEBUG=false DB_CONNECTION=sqlite DB_DATABASE=:memory: CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync MAIL_MAILER=array LARAVEL_STORAGE_PATH=/private/tmp/psr-engineering-audit/storage APP_CONFIG_CACHE=/private/tmp/psr-engineering-audit/no-config-cache.php '/Users/sergiolopez/Library/Application Support/Herd/bin/php85' -d memory_limit=768M vendor/bin/phpunit tests/Feature/Authorization/ScopedAuthorizationTest.php tests/Feature/Authorization/AuthorizationTest.php tests/Feature/Admin/AdminIntegrationTest.php --cache-directory /private/tmp/psr-phase1-core-tests

PSR_AUTH_MYSQL_REHEARSAL=1 '/Users/sergiolopez/Library/Application Support/Herd/bin/php85' tests/Browser/rehearse-scoped-authorization.php
```

El segundo comando requiere MySQL **local** configurado, permiso para crear/eliminar el esquema temporal y la aplicación en entorno `local`; el script rechaza hosts remotos. No es una copia ni restauración de la base comercial. No ensaya volumen productivo ni carreras entre procesos.

El script comprueba tanto la base como el nombre interno de conexión y la resolución de los modelos antes del DDL. Un ensayo intermedio con nombre de conexión incorrecto intentó insertar un Admin duplicado en la base local original; MySQL lo rechazó. Se corrigió y repitió el ensayo con éxito. No se aplicó la migración a negocio ni se crearon cuentas/roles allí; pudo avanzar el contador interno de roles. El detalle y la lectura posterior de conteos/esquema constan en [la bitácora](avance.md) y la evidencia. Este incidente no ocurrió en producción.

Para revisión manual futura en un entorno desechable: aplicar migraciones, ejecutar `AuthorizationSeeder`, crear identidades ficticias con recuperación Root permanente, preparar técnico+cajero para una persona, comprobar que no cambia su acceso antes de activar, activar explícitamente, consultar `/api/me/authorization`, revocar técnico y comprobar que caja permanece y móvil falla. Para Carlos probar Matriz/Sucursal 2 y límites 999/1000/1001 en la policy; la venta real con límites corresponde a fase 5.

## Introducción gradual y recuperación

1. Antes de una futura instalación: respaldo y restore verificado, medir tablas/locks y revisar versiones móviles. **No se ejecutó una instalación en negocio ni producción en esta fase.**
2. Instalar código compatible y esquema aditivo; el modo por defecto mantiene la ruta anterior. Ejecutar la semilla de autorización de forma controlada. No activar cuentas por lote ni por coincidencia de nombre/contacto.
3. Preparar concesiones y revisar diferencias y relaciones. Activar solo cuentas ficticias/piloto de módulos cuyas políticas se hayan completado y aceptado. No sustituir accesos de almacén/eventos/POS antes de fases 4/5.
4. Ante fallo, detener la activación y corregir concesiones mediante operaciones auditadas desde la recuperación válida. Conservar columnas, asignaciones e historial. `down()` rechaza borrar historia.
5. Tras activar cuentas versión 2, **no volver a un binario anterior que ignore el modo**, ni cambiar el modo a 1: recuperaría permisos antiguos. La recuperación usa esta versión compatible o una corrección posterior, manteniendo el resolvedor nuevo y sus revocaciones. Antes de cualquier activación, retirar solo este código es posible porque no hay cuentas versión 2, pero no necesita borrar el esquema.

## Límites y siguientes pasos

Fase 1 no equivale a integración contextual completa de todos los módulos. Las comprobaciones anteriores sin contexto permanecen aisladas para cuentas versión 1; las nuevas políticas no usan fallback. Las cuentas versión 2 con concesiones acotadas reciben denegación en entradas antiguas que no pueden evaluar su contexto. Esto evita ensanchar un ámbito y obliga a completar la integración correspondiente antes de habilitarlo en operación.

Pendientes: identidad real de cuentas, recuperación técnica inicial, vista previa y UI de concesiones, revisiones de definiciones de roles y editores legados de fase 2, navegación/almacenamiento Flutter de fase 3 y políticas de eventos/POS/comercial de fases posteriores. No se ensayaron restauración de datos productivos, carga concurrente ni dispositivos físicos. Las pruebas no acreditan que una operación con ámbito ya funcione de punta a punta en POS, inventario o portal.

Se aplicaron los estándares TejuinoLabs de gobierno, documentación, seguridad, concurrencia y datos, Laravel DATA_AND_SECURITY, workflow DATABASE_MIGRATION y checklists DATABASE/SECURITY, junto con la skill `laravel-expert`. No hubo cambios de dependencias, compilación frontend ni cambios Flutter; las pruebas de contrato y menús cubren la compatibilidad relevante para esta fase.
