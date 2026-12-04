# Autorización central: implementación y validación

## Resultado y arquitectura

Se amplió el RBAC propio; no se instaló Spatie ni se creó otro catálogo de personas. `AuthorizationService` calcula permisos desde roles activos (primario + pivote), permisos del rol, concesiones existentes `inventory_permissions` y denegaciones `user_permission_denials`. Una denegación prevalece sobre todos los roles. `InventoryAccess`, `AdminAccess`, Gates, middleware, navegación y contrato móvil consumen ese cálculo. Los permisos no se guardan en claims del token y se consultan de nuevo en cada solicitud; cambiar permisos no requiere expirar el token para que el servidor los rechace.

`AuthorizationBoundary` protege rutas heredadas por controlador/acción y deniega por defecto los controladores internos no catalogados. Los servicios con autorización de recurso conservan sus validaciones específicas. Livewire aplica middleware persistente y autorización en `boot` de componentes de edición: acceder al listado no concede capacidad de guardar. Las acciones financieras no se autorizan con un permiso genérico de edición. Los usuarios inactivos se rechazan también con una sesión/token previamente emitido.

El panel `/authorization` permite crear/editar usuarios, activar/desactivar, vincular empleado existente, asignar varios roles, consultar permisos efectivos, conceder/denegar permisos y asignar almacenes/puntos de venta. Las membresías comerciales continúan en `/commercial`. Un actor no puede conceder facultades que no posee ni modificar credenciales de una cuenta superior, tampoco si la cuenta o uno de sus roles privilegiados está inactivo. La comparación del resultado usa las facultades del actor anteriores al cambio: quitar una denegación propia no permite elevarse aprovechando un rol heredado. Solo root administra cuentas root. Se protegen los perfiles esenciales root/admin y el último administrador efectivo activo, incluso frente a denegaciones individuales. La comprobación se serializa bloqueando roles antes de cambios de usuario/rol. Las bajas son desactivaciones, sin borrar historia.

Los cambios de autorización registran antes/después, motivo, actor, hora y UUID de solicitud en la auditoría existente. No se auditan contraseñas, tokens ni cuerpos privados. La edición explícita de un conjunto de roles/permisos representa una decisión administrativa; el seeder nunca reemplaza conjuntos existentes. La edición heredada de empleados conserva otros roles y solo retira el anterior rol primario cuando se solicita cambiarlo.

## Modelo aditivo y perfiles

Migración `2026_12_03_000003`: agrega `roles.active`, `roles.permissions_configured`, catálogo `permissions`, `role_permissions`, `user_permission_denials`, `authorization_scopes` y `inventory_audits.request_id`. Reutiliza `users.role_id`, `user_role` e `inventory_permissions`. No se reasignan usuarios automáticamente ni se eliminan roles históricos. La migración 000004 incorpora solicitudes de ajuste; 000005 comprobantes de efectivo y solicitudes de cancelación de ventas.

`AuthorizationSeeder` agrega catálogo/perfiles faltantes e inicializa únicamente perfiles recién creados. Repetirlo conserva IDs, asignaciones, desactivaciones y personalizaciones. `RoleSeeder` ahora es idempotente y lo invoca. `permissions_configured=false` conserva los defaults históricos del rol; guardar explícitamente un rol cambia esa marca y sus permisos pasan a ser el conjunto administrado. Los roles sin equivalencia conocida no reciben permisos por inferencia.

| Perfil nuevo o reutilizado | Equivalencia/compatibilidad | Facultades iniciales y límites |
| --- | --- | --- |
| admin | admin existente; root conserva protección adicional | Administración integral con validaciones de dominio; ambos perfiles esenciales protegidos |
| operations_manager | Nuevo; sales no se renombra ni se reasigna | Eventos/asignaciones, clientes dentro de eventos, lectura de personal/catálogos; sin RBAC, pagos o ajustes físicos |
| warehouse_manager | Nuevo y acotado; warehouse/supervisor/purchasing legados se preservan | Inventario/captura/entregas/devoluciones en ubicaciones asignadas, solicitud de ajustes; no aprobación propia, precios comerciales o distribución regulada por defecto |
| technician | Perfil equivalente existente reutilizado | Eventos/equipo asignado, checklist, observaciones/evidencia y devoluciones reportadas; se retira el antiguo acceso global `events.view` en favor de `events.view_assigned` |
| cashier | Nuevo; sales conserva su permiso interno histórico | Catálogo/precio autorizado, ventas/cobros propios en punto asignado, solicitud de cancelación; sin ventas globales, edición de precios o aprobación propia |
| finance_manager | Nuevo; finance legado se conserva | Cuentas comerciales, validación/aplicación/reversión, comprobantes y auditoría; sin inventario físico o gestión de permisos |
| commercial_partner | Nuevo; pertenencia comercial existente sigue siendo necesaria | Rol nominal externo; cada cuenta y sus facultades se obtienen de membresías activas, nunca del nombre del rol |
| maintenance_manager | Complementario disponible sin asignar usuarios | Lectura de equipos y conjunto de permisos de mantenimiento; el historial/taller integral no se simula |
| compliance_manager | Complementario disponible sin asignar usuarios | Permisos documentales/checklist/incidencias/auditoría; no aprobación regulatoria automática ni contabilidad |

Se preservan también user, management y demás aliases de configuración. `user` conserva sus capacidades operativas históricas y lectura asignada, sin acceso administrativo. Tener múltiples roles acumula permisos, pero no elimina alcances o revisión independiente.

## Flujos verticales completados

**Cajero**: `/cashier` usa `CashierService` sobre `SaleService` y el Kardex existente. Solo `authorization_scopes.kind=sale_location` habilita ubicaciones. El servidor toma precios del catálogo y rechaza importes/descuentos/precios enviados por el cajero. Registra venta y efectivo exactamente una vez por UUID; recibo en centavos enteros, operaciones propias y puntos todavía autorizados. No vende mercancía regulada ni activos individuales por esta vía. La venta confirmada no se edita desde el endpoint global; su cancelación exige solicitud y otro aprobador autorizado, también cuando posee varios roles. El revisor accede a su cola con `sales.cancel.approve`. No se presenta este registro de efectivo como conciliación bancaria o apertura/corte de caja.

**Almacén**: `/inventory/adjustment-requests` permite solicitar conteo con cantidad esperada y contada. No altera saldos hasta aprobación independiente; rechaza versión obsoleta y existencias cambiadas. `warehouse_manager` se limita a scopes de almacén: consultas de existencias/Kardex, contexto de captura/activos/custodias y disponibilidad filtran sus ubicaciones. Retirar la revisión documental o cambiar la clasificación de un producto existente exige además el permiso regulado independiente; gestionar el catálogo no permite desactivar ese control. El movimiento final valida almacenes de origen/destino por actor, además de los controles existentes de reserva/protección/documentación. Los perfiles internos legados que ya tenían acceso global lo conservan; no se les aplica una reducción implícita. El agregado global de dashboard de inventario se deniega al perfil acotado; consulta su inventario seleccionado.

**Eventos**: detalles legados y v2, dashboard v2, listados personales, protocolos y evidencias respetan asignación activa para técnicos. El DTO operativo omite precios, anticipos, salarios, costos y PDFs financieros. Coordinación tiene gestión/asignación por permiso independiente; modificar un anticipo requiere `events.financial.manage`. Los contratos/PDF financieros se sirven desde almacenamiento privado, con sesión/token y permiso actual. No se conserva generación nueva en `/storage/pdf/event_ID.pdf`.

**Comercial**: se mantiene el módulo anterior y su aislamiento por cuenta, pagos pendientes/confirmados/aplicados, precios históricos y conciliación. Un miembro externo con facultades financieras adicionales no confirma el pago que él reportó. El flujo interno administrativo existente conserva su política explícita; múltiples roles no eliminan la restricción del miembro externo.

**Navegación y móvil**: `config/authorization.php` define ID/título/icono/orden/ruta/permisos de módulos existentes. El menú web y el espacio `/workspace` muestran la unión autorizada sin duplicados. Flutter recibe permisos efectivos y usa el mismo criterio para menús, rutas y acciones de escritura; IDs nuevos/desconocidos funcionan con el contrato aditivo. La selección de roles en edición de empleado consume el catálogo real; los IDs antiguos solo quedan como compatibilidad explícita cuando un backend antiguo no proporciona autorización. No se agregó otra aplicación.

Restaurar sesión valida `/api/me/authorization` antes de mostrar datos protegidos. 403 invalida las pistas locales y actualiza permisos; 401 cierra sesión. Una respuesta de otra sesión no instala permisos. Revisión nueva limpia snapshots de lectura, conserva el outbox propio sin autorizar su envío y elimina ámbitos de captura afectados abiertos. Logout limpia datos del usuario y claves de captura. La cola antigua de acciones de evento ahora es por usuario y deja de reenviar tras cambiar sesión o revocar acceso; la clave histórica sin propietario no se reproduce automáticamente.

Los medios de catálogo mantienen capacidades firmadas de 30 minutos, ahora vinculadas a usuario activo y huella de permisos/scopes: cambios de autorización invalidan enlaces emitidos. No sustituyen los endpoints privados de evidencia financiera/operativa asociados a cuentas/eventos.

## Contrato y endpoints

Login legado y v2 amplían `data.user.authorization` con `roles`, `permissions`, `modules`, `commercial_accounts` y `revision`. `/api/profile` incluye el mismo objeto; `/api/me/authorization` actualiza permisos sin volver a iniciar sesión. El cliente nunca envía permisos efectivos como autoridad.

| Endpoint API | Web equivalente / función |
| --- | --- |
| GET /api/authorization | Panel /authorization: usuarios paginados, roles, catálogo, permisos efectivos y auditoría autorizada |
| GET /api/authorization/role-options | Catálogo real de roles activos para actores con permissions.assign |
| POST /api/authorization/users; PUT …/users/{id} | Creación/edición/desactivación y asignaciones auditadas |
| POST /api/authorization/roles; PUT …/roles/{id} | Perfiles activos y conjuntos de permisos explícitos |
| GET /api/events/{id}/pdf | Descarga financiera privada, events.view |
| GET/POST /api/inventory/adjustment-requests | Solicitudes propias/cola autorizada y contexto de captura |
| POST …/adjustment-requests/{id}/approve o reject | Revisión independiente versionada |
| GET /api/cashier/context; GET/POST /api/cashier/sales; GET …/sales/{id} | Catálogo autorizado, registro e historial propio con comprobante |
| POST …/sales/{id}/cancellation-requests | Solicitud de cancelación propia |
| GET /api/cashier/cancellation-requests; POST …/{id}/approve o reject | Cola y decisión independiente |

Las rutas de mutación/consulta anteriores se sirven también bajo `/inventory/operations/…` con sesión/CSRF para los paneles. Rutas heredadas de productos/paquetes/eventos delegan al dominio vigente; inventario obsoleto y puestos vacíos responden 410, sin menús nuevos. El registro público web dirige al alta administrativa y no crea usuarios sin supervisión. Registro/recuperación API que eran stubs ya no simulan éxito: responden 410; creación/reset se realizan desde administración.

## Antes y después / hallazgos

| Hallazgo inicial | Corrección / evidencia | Estado |
| --- | --- | --- |
| Login bastaba para crear administrador, resetear o eliminar otro usuario en panel | Servicio administrativo, límites del actor, desactivación auditable y último administrador; pruebas de acceso directo/escalamiento | Corregido |
| Un endpoint de detalle v2 y dashboard v2 permitían eventos ajenos | Comprobación de asignación y filtrado de repositorio antes de serializar; pruebas de propio/ajeno/listado | Corregido |
| DTO técnico con datos financieros y PDF | Proyección operativa sin datos financieros; PDF separado con permiso global | Corregido |
| Nuevos contratos/PDF en disco público predecible | Generación privada y descarga autorizada; prueba de caché privada y acceso denegado | Corregido para generación nueva; históricos requieren despliegue/retirada |
| Token de usuario inactivo seguía en rutas parciales | Barrera global de estado y revocación de sesiones/tokens al desactivar por administración | Corregido |
| Permisos y menús basados en nombres/IDs rígidos | Servicio único, roles activos/configurables, unión, denegaciones y navegación por capacidades | Implementado |
| Funciones Livewire podían invocarse sin permiso de escritura | Boot autorizado por módulo en cada solicitud y middleware persistente | Corregido; prueba específica |
| Cajero potencial con ventas globales y precios manipulables | Permisos propios, punto asignado, precio servidor y comprobantes; cancelación independiente | Implementado y probado |
| Almacén sin solicitud/revisión independiente de conteos | Borrador, versión, revisión por otra persona y validación de cantidad esperada | Implementado y probado |
| Flutter restauraba roles obsoletos y no reaccionaba a 403 | Validación en servidor, invalidación, hub de módulos reales, limpieza y respuesta tardía rechazada | Implementado y probado |
| Seeder duplicaba roles | firstOrCreate e inserción solo de perfiles faltantes, sin sync destructivo | Corregido y probado |

## Alcance pendiente: no se declara completo todo el ERP

| Funcionalidad | Estado y dependencia |
| --- | --- |
| Apertura/corte/arqueo de caja por establecimiento | Pendiente: no había dominio de turnos/caja; no se simula con la suma de ventas |
| Conciliación bancaria/contabilidad externa, egresos y reportes financieros integrales | Pendiente de módulos/conectores y reglas del negocio; cuentas comerciales y compras sí tienen sus controles existentes |
| Taller/historial/programación integral de mantenimiento | Complemento de permisos disponible; flujo integral pendiente de dominio de mantenimiento |
| Vigencias/capacitaciones/reportes completos de cumplimiento | Complemento de permisos disponible; no hay autorización regulatoria automática; módulo integral pendiente |
| Clientes/cotizaciones como módulos independientes | Parcial: datos/cotización/contrato dentro del flujo de eventos existente; no se inventa un CRM separado |
| Dashboard de métricas específicas de cada especialidad y checklist administrativo global | Parcial: espacio por permisos y módulos operativos reales; indicadores adicionales requieren proyecciones/alcances propios |
| PDFs antiguos ya publicados y copias CDN | Retirada y purga de caché necesarias al desplegar; el código nuevo no puede revocar archivos estáticos ya servidos por Nginx/CDN |
| Usuarios/asignaciones reales de producción y MySQL concurrente | No consultados ni modificados; ejecutar preflight y pruebas de staging con personal autorizado |
| Dispositivos físicos, proveedor IA real y prueba de usuarios | Pendiente de validación externa; sin llamadas reales de IA ni despliegue |

## Migración y validación manual de staging

1. Respaldar base/archivos y tomar inventario de asignaciones con `php artisan authorization:audit` (solo lectura; compatible con esquema anterior). Revisa IDs sin rol, links duplicados y permisos no catalogados; no imprime credenciales. No se ejecutó contra la base de trabajo.
2. En mantenimiento, aplicar las migraciones aditivas, incluyendo las anteriores de inventario/comercial si faltan, y ejecutar `php artisan db:seed --class=AuthorizationSeeder`. No ejecutar seeders ficticios de inventario, usuarios o ventas. No hay reasignación automática de aliases ni usuarios.
3. Ejecutar de nuevo preflight, revisar root/admin y probar al menos dos administradores antes de modificar facultades. Conceder explícitamente scopes `warehouse` y `sale_location` a los perfiles nuevos; sin scopes no obtienen almacenes/puntos de venta por defecto.
4. Revisar `php artisan authorization:quarantine-event-pdfs` (simulación). El `--apply` explícito copia cada PDF heredado a disco privado, comprueba hash y solo después retira el original. No se ejecutó sobre archivos reales. Bloquear adicionalmente las URLs antiguas en servidor/CDN y purgar caché; ejemplo Nginx: `location ~ ^/storage/pdf/event_[0-9]+\\.pdf$ { return 404; }`. Mantener copias privadas conforme a la política del negocio.
5. Compilar recursos y limpiar caché de rutas/vistas según el procedimiento del proyecto. Publicar app compatible antes de asignar nuevos IDs de rol como primarios a usuarios que aún usan versiones móviles antiguas. Los IDs legados existentes no se cambian.
6. Verificar admin → usuarios/roles/historial; coordinación → crear evento/asignar; almacén → ubicación propia/ajena, solicitar conteo y aprobarlo con otra cuenta; técnico → propio/ajeno y checklist; cajero → precio/cobro propio y cancelación por otro; finanzas → pago/estado, inventario denegado; miembro → puesto propio/ajeno; dos miembros → mismo saldo; cuenta con dos roles → unión sin duplicados.
7. Revocar un permiso con sesión abierta; comprobar 403 del servidor, refresco móvil y desaparición del módulo. Desactivar usuario y comprobar rechazo de todas las rutas protegidas. Intentar quitar facultades al último administrador y verificar rollback.

Las pruebas usan SQLite temporal/en memoria, archivos y HTTP simulados; nunca datos ficticios como solución de producción. No se ejecutaron migraciones en la base de trabajo ni se desplegó.

## Revisión y límites de verificación

Se hicieron pases de seguridad/alcances, arquitectura/datos, estado/persistencia móvil, UI y pruebas. Hubo investigación/implementación delegada inicial; la consolidación y verificación final pertenecen al agente principal, sin presentarse como una segunda auditoría independiente completa. Jobs y colas de notificación conservan la infraestructura previa; no se enviaron mensajes externos durante la verificación. La concurrencia financiera del módulo comercial mantiene sus pruebas previas; el guardia del último administrador y los flujos nuevos necesitan además validación concurrente sobre el motor de staging. El cálculo de permisos favorece lecturas actuales sin caché persistente; medir volumen de consultas antes de ampliar listados administrativos.

## Resultados reales al cierre (3 de diciembre de 2026)

| Verificación ejecutada | Resultado |
| --- | --- |
| Suite Laravel completa, PHP 8.5 Herd | **234 pruebas pasadas, 2,574 aserciones** |
| Nuevas pruebas de autorización dentro de esa suite | 21 pruebas: perfiles/idempotencia, unión, denegaciones, revocación, inactivos, último administrador, escalamiento, eventos propios/ajenos/v2, coordinación/asignación, caja propia, ajustes, medios, Livewire y registro público |
| Suite Flutter completa, FVM 3.44.7 | **94 pruebas pasadas** |
| Análisis de autorización/workspace/router/estado/interceptor/shared admin | **Sin incidencias**; el análisis global previo también contiene avisos preexistentes fuera de esta superficie |
| Navegador, gestión de usuarios a 390 px | **7 aserciones pasadas**: varios roles numéricos, revisión/payload, contraseña vacía y diseño |
| Navegador, cajero y ajustes a 390 px | **9 aserciones pasadas**: recibo, UUID estable tras respuesta perdida, precio servidor y ausencia de aprobación propia |
| npm run build y compilación de vistas Blade | Correctos |
| Android debug, SDK instalado | APK compilado |
| iOS simulador ARM64 sin firma | BUILD SUCCEEDED |
| git diff --check en ambos repositorios | Sin errores de espacios |

Las pruebas existentes de contratos/eventos y Livewire ahora usan un actor administrativo explícito. Los eventos creados con ese actor generan requerimientos operativos: la prueba del camino legado comprueba que llamar al descuento antiguo no salta el despacho confirmado. El fixture del dashboard que antes carecía de rol recibió un rol administrativo, sin conceder permisos implícitos a usuarios sin rol. Se retiraron cambios de formato ajenos en archivos de login.

Casos de aceptación: administrador y guardias (1), coordinación/asignación y límites (2), almacén/solicitud/alcance (3), técnico propio/ajeno/checklist/evidencia (4), cajero propio/cancelación (5), finanzas sin inventario (6), socio propio sin confirmar su pago (7), puesto compartido (8), unión de roles sin quitar separación (9), revocación activa (10), acceso directo (11) y compatibilidad de asignaciones/seeders/regresión (12) cuentan con evidencia en `AuthorizationTest`, las suites de dominio existentes y `authorization_test.dart`. Esto acredita la capa de autorización y las entregas verticales descritas; no convierte las dependencias pendientes del ERP en funcionalidades terminadas.

Archivos y estado del workspace: [FILES.md](FILES.md). Auditoría previa: [AUDIT.md](AUDIT.md). Matriz completa: [MATRIX.md](MATRIX.md).

## Ampliación de accesibilidad del POS

El cajero ya dispone de `/pos` en Flutter y catálogo visual accesible en `/cashier`. El backend entrega fotografía firmada, variante y presentación sin ampliar facultades del catálogo interno. Evidencia y criterios P0 todavía pendientes en `docs/POS_ACCESSIBILITY.md`. El registro de efectivo sigue sin sustituir un dominio de apertura/corte/arqueo.
