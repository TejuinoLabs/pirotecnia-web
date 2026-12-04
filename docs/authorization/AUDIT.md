# Auditoría y plan de autorización — 3 de diciembre de 2026

## Estado comprobado antes de modificar código

Laravel 12.53/PHP 8.5, Passport 13, Livewire 4.2; Flutter FVM 3.44.7 con Provider/ChangeNotifier/Stacked, Dio, GoRouter y Hive. Sin Spatie Permission. La solución propia tiene `roles`, `users.role_id`, `user_role` y concesiones directas `inventory_permissions`. `InventoryAccess` combina roles/configuración y concede todo a root/admin; `AdminAccess` exige nombres root/admin. No hay catálogo persistente de permisos ni permisos configurables por rol, estado de rol, denegación individual, UI de autorización o protección del último administrador.

Roles en seeder: root, admin, user (inserción no idempotente). Perfiles adicionales en configuración: warehouse, purchasing, technician, supervisor, management, sales, finance. No se supone que todos existan como registros/asignaciones reales. No se consultó producción ni se ejecutaron migraciones en la base de trabajo. Se añadirá diagnóstico de solo lectura para revisar usuarios/asignaciones antes de desplegar.

Inventario inteligente y cuentas comerciales están implementados en ambos repositorios y verificados en la entrega anterior: 213 pruebas Laravel/85 Flutter, compilaciones Android e iOS. Se preservan esos cambios. El dominio comercial separa cuenta/usuario, membresías múltiples, custodia, cargos y aplicaciones de dinero.

Hallazgos iniciales confirmados: rutas web administrativas protegidas solo por login permiten creación de administradores y modificación/eliminación de usuarios; falta guardia del último administrador. PDF de evento por identificador es público y se escribe en almacenamiento público predecible. La API v2 de detalles consulta identificadores sin comprobar asignación. Algunas rutas de catálogos/CRUD legado solo exigen token. Usuarios desactivados con token conservan acceso a rutas sin comprobación de estado. Flutter confía en IDs de roles/cache restaurada, rechaza IDs desconocidos y carece de actualización de permisos ante 403.

## Matriz funcional inicial

| Rol/perfil | Módulo/función | Mecanismo inicial | Alcance | Web / API / Flutter | Estado inicial |
| --- | --- | --- | --- | --- | --- |
| root/admin | Usuarios/roles | login web, AdminAccess parcial API | global sin último administrador | /panel/users; /api/admin; menús admin | Implementada sin autorización adecuada |
| coordinación / sales | Eventos/asignación | AdminAccess y checks dispersos | global o empleado según endpoint | /panel/events; /api/event, /api/v2/event; /events | Parcial/inconsistente |
| user/technician | Eventos, checklist/evidencia | servicios móviles con empleado asignado | asignado; v2 no lo valida | /api/technician; /employee_dashboard | Implementada; bypass en endpoint legado/v2 |
| warehouse/supervisor | Inventario/activos/captura | InventoryAccess + servicios transaccionales | inventario general y custodia por servicio | /inventory; /api/inventory; /intelligent-inventory | Implementada; perfiles/gestión de permisos parciales |
| finance | Pagos/cuentas comerciales | CommercialAccess + InventoryAccess | global interno; miembro propio | /commercial; /api/commercial/accounts; /commercial-accounts | Implementada/verificada en tarea anterior |
| miembro externo | Cuentas, pagos reportados, documentos | membresía activa por cuenta | cuenta asignada | mismos canales comerciales | Implementada/verificada; rol nominal no disponible |
| ventas / cajero | Venta directa | SaleService + permisos sales | general; no caja/establecimiento asignado | /panel/sales; /api/sales; /sales | Parcial; falta caja operativa y alcance propio |
| mantenimiento | Activos/revisión | operaciones de inventario existentes | permisos dispersos | inventario | Perfil específico pendiente |
| cumplimiento | Auditoría/evidencia | audit.view/documentos por servicio | interno | /inventory/audit y móvil | Perfil específico pendiente |
| coordinación | Clientes/cotizaciones/contratos | datos dentro de eventos | ligado al evento | vistas/contrato de evento | Parcial; no módulos independientes completos |
| finanzas | Egresos/contabilidad/banco | compras/ventas/cuentas existentes | según módulo | varios | No hay contabilidad/banco integral comprobado |

## Plan previo a implementación

1. Ampliar el RBAC propio: conservar IDs, rol primario y pivote; catálogo central, permisos por rol, rol activo, concesiones existentes y denegaciones directas explícitas. Sin nuevo paquete ni segundo motor paralelo.
2. Definir siete perfiles principales y dos complementarios, reutilizar aliases legados sin reasignar usuarios automáticamente. Seeder aditivo/idempotente; datos existentes conservados.
3. Hacer que InventoryAccess, Gates, middleware, menús y contrato móvil utilicen el mismo cálculo efectivo. Denegar rutas sensibles no catalogadas; controles de recurso permanecen en servicios.
4. Gestión web real de usuarios/roles/permisos y alcance, con facultades del actor, protección del último administrador y auditoría sin contraseñas/tokens. Cierre de bypasses de handlers legados y acceso Livewire.
5. Corregir IDOR/PDF privado, usuarios inactivos y separación de responsabilidades. Completar flujos existentes antes de exponer nuevos menús. No habilitar módulos inexistentes.
6. Flutter: contrato aditivo, roles múltiples y permisos efectivos; hub y rutas reales, restauración validada en servidor, reacción ante 401/403, limpieza de datos al revocar.
7. Pruebas de permisos/roles/revocación/asignación/último admin/escalamiento/scopes/documentos/seeder y regresión completa. Solo SQLite de pruebas. Documentar matriz final, límites y migración manual de staging.

## Superficie revisada y componentes disponibles

El inventario de archivos al cierre confirma estas áreas; los conteos describen superficie, no cobertura automática de cada línea.

| Área | Archivos PHP |
| --- | --- |
| Modelos | 19 |
| Controladores | 52 |
| Servicios | 76 |
| Form Requests | 2 |
| Middleware | 4 |
| Jobs | 2 |
| Factories | 1 |
| Seeders | 13 |
| Pruebas Feature | 25 |

Además existen repositorios/use cases en `app/Core` y `app/Infraestructure/Persistence`, rutas API v2 en `app/Presentation/Http/Routes`, recursos/DTO y servicios de dominio móviles. La autenticación usa Passport y sesiones; hay correo/recordatorios y jobs existentes, sin envíos reales durante esta tarea. Factories y RefreshDatabase configuran SQLite de pruebas. Se inspeccionaron las rutas legadas, operativas, comerciales, móviles, administración y descargas; los controles de recursos existentes se conservaron y las correcciones verificables están en la matriz final. No se auditaron datos de producción ni el contenido de credenciales.
