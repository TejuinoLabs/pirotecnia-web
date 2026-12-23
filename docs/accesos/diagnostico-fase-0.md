# Fase 0 — Diagnóstico de accesos y clientes

Fecha: 2026-12-18. Estado: diagnóstico completado; ninguna fase funcional iniciada.

Se leyó por completo `docs/CODEX_Accesos_y_Clientes_San_Rafael.md`; coincide byte a byte con la copia de Descargas. El alcance de esta ejecución se limita a inspección, pruebas existentes aisladas y documentación. No se cambian reglas, autenticación, contraseñas, cuentas, concesiones, relaciones ni esquema de la base de negocio. No se ejecutan semillas, consolidaciones ni migraciones de negocio. No hubo despliegue ni commits.

## 1. Repositorios y arquitectura

| Proyecto real | Rama al iniciar | Arquitectura y versiones comprobadas |
|---|---|---|
| `pirotecnia-sr-web` | `sergio/new-design` | PHP8.5; Laravel12.53.0, Passport13.5.0, Sanctum4.3.1 instalado, Livewire4.2.1 según composer.lock. Blade, JS modular/Alpine, servicios de dominio y acceso compartidos; controladores `App/Http` y una superficie API `App/Presentation` v2 coexistentes |
| `pirotecnia_san_rafael_app` | `main` | Flutter3.44.7/Dart3.12.2 del SDK FVM; Stacked/Provider/GetIt, GoRouter, Dio, Hive, preferencias y outbox existente |

Se respetaron AGENTS del proyecto, índices core/Laravel/Flutter de los estándares TejuinoLabs, seguridad, compatibilidad y documentación. Guías aplicadas: laravel-code-review y flutter-code-review. Revisión de autorización, datos, sesión, clientes, navegación y pruebas realizada en el agente principal, **sin delegación**. UI visual, rendimiento de consultas, infraestructura y hardware no forman parte de esta auditoría de accesos; no se presentan como auditados integralmente.

El workspace ya contenía cambios extensos de trabajos anteriores. Las conclusiones se basan en el código actual, incluido código sin commit, no solo en HEAD. La existencia de una funcionalidad en este workspace no acredita que esté desplegada o probada en producción. Los únicos archivos agregados por esta fase son los documentos listados en [avance.md](avance.md).

## 2. Autenticación y sesión actuales

### Laravel

- `config/auth.php`: provider Eloquent `users`; guard `web` por sesión y `api` por Passport. Sanctum está instalado pero no es el guard API configurado; no se propone reemplazar Passport.
- `routes/web.php:78` y `app/Http/Controllers/Auth/AuthController.php`: login con correo/contraseña, remember, regeneración de sesión y logout con invalidación/CSRF. La cuenta sin permisos efectivos va al portal; no se decide su identidad real por el nombre de usuario.
- `routes/api.php:21`, `app/Http/Controllers/API/AuthController.php:14`: login que rechaza cuenta inactiva y emite token; devuelve usuario, capacidades comerciales y `authorization`. `app/Presentation/Http/Routes/api.php` mantiene `/api/v2/login`, registro/recuperación retirados y endpoints v2. Ambos login incluyen el contrato actual.
- `/api/register` y `/api/recovery` heredados responden410; el registro y recuperación del sitio sí existen por rutas propias. No confundir su retiro con ausencia total de registro.
- `AuthorizationBoundary` se agrega a web y API en `bootstrap/app.php`. Comprueba estado activo y protege rutas heredadas; las superficies autorizadas por servicios conservan sus verificaciones de acción/recurso. Las rutas closure requieren revisar su guarda propia, no asumir protección por nombre de controlador.
- `AuthorizationAdmin::user` revoca tokens Passport, refresh tokens y sesiones persistidas al desactivar cuentas. Roles/denegaciones se releen en cada solicitud; no hay caché de permisos persistente en el resolvedor. Revocar una concesión no equivale a revocar todos los tokens: se rechazan las acciones por sus permisos actuales.
- `WebsiteIdentity`, `WebsiteVerification` y `WebsiteIdentityController`: registro mínimo, contraseña de12 caracteres, OTP con propósito y consumo, recuperación con broker existente, cambio de contraseña y sesiones. No deducir `MustVerifyEmail` de la existencia de `email_verified_at`: User no implementa ese contrato; las rutas y servicios aplican su verificación específica.
- No se observa throttle explícito en las declaraciones de login web/v1/v2; hay throttles específicos en registro/OTP/recuperación y otros módulos. Verificar limitación efectiva en middleware/gateway antes de afirmar exposición pública o introducir un cambio. No se realizaron ataques de autenticación.

### Flutter

- `AuthService` usa `/api/login` y `/api/logout`; `LoginUseCase` guarda token y usuario y aplica grants explícitos. No hay otra contraseña para pasar de módulo.
- `AuthorizationData`: roles, permisos, módulos, cuentas comerciales y revisión. `AuthorizationService` consume `/api/me/authorization`, comparte una petición concurrente y descarta respuestas de otra sesión.
- `AppDataManager`: restauración pendiente hasta revalidar; grants vacíos no se convierten en Admin; al cambiar revisión limpia snapshots y conserva/revalida operaciones pendientes según sus repositorios.401 cierra sesión;403 invalida permisos y solicita actualización.
- **Almacenamiento real del token**: GetIt registra `SharedPreferencesTokenService` en `lib/core/lib/injection.dart:38`; su implementación real está en `lib/core/shared_preferences/shared_prederences_token_service.dart` y escribe `auth_token` en SharedPreferences. Que exista `flutter_secure_storage` y evidencias cifradas no significa que este token ya use el almacén seguro.
- `UserRole` conserva IDs fijos1=Root,2=Admin,3=empleado; la rama normal con `authorization` explícito usa capacidades. Persisten fallbacks para servidores antiguos sin contrato y una restauración404. No deben retirarse sin inventariar clientes instalados.
- Navegación (`AuthorizedNavigation`, GoRouter, drawer, bottom navigation, workspace) reúne módulos implementados sin duplicarlos. La app actual no contiene un portal general de cliente/organización equivalente a todo el sitio; no se debe presentar un módulo vacío como integrado.

## 3. Roles, concesiones y ámbitos

`User` conserva `role():BelongsTo` sobre `users.role_id` y `roles():BelongsToMany` sobre `user_role`. `AuthorizationService::roles` reúne ambos, elimina duplicación mediante consulta de roles y filtra roles activos. Esto ya soporta varias funciones por identidad; Fase1 debe extenderlo y probarlo, no crear otro RBAC paralelo.

`AuthorizationService::potential` reúne permisos configurados de roles, defaults cuando `permissions_configured=false` y concesiones directas de `inventory_permissions`. Resta `user_permission_denials`, aplica compatibilidad de `PreparationPermissions` y vuelve a restar denegaciones. `root` y `admin` heredan todo el catálogo si no tienen configuración explícita. El flag `sensitive` no constituye por sí mismo una política de delegación o un límite monetario.

`AuthorizationAdmin` exige subconjunto de facultades del actor, protege perfiles esenciales, guarda razón/auditoría y conserva al menos un administrador activo. La asignación/modificación de Root exige actor Root y conserva el último Root cuando existía. No hay un modelo completo de concesión con ámbito, vigencia, límite y autorizador por asignación.

**Precedencia vigente:** cuenta inactiva → sin permisos; roles inactivos no aportan; denegación explícita gana a roles y grants directos; negar un permiso maestro de preparación también retira sus capacidades derivadas. No introducir un fallback legado que recupere lo ya denegado. La precedencia futura de denegaciones con ámbito debe especificarse y probarse antes de agregarla.

`authorization_scopes` contiene solo `id,user_id,kind,resource_id`. No referencia `user_role` ni distingue el rol que concedió el ámbito. `WarehouseScope::restricted` incluye/excluye restricciones por nombres de rol. `CashierService::locations` utiliza ámbitos de venta por usuario, exceptuando Root/Admin. `CommercialAccess` aplica una frontera más específica mediante membresías de cuenta y sus capacidades. Ninguno debe sustituirse por una unión global de IDs suministrados desde Flutter.

### Correspondencia de los 12 roles solicitados

| Rol lógico objetivo | Existe/reutilizable | Decisión pendiente, sin cambios en Fase0 |
|---|---|---|
| root | `root` | Conservar identidad y protección; verificar recuperación real antes de cualquier retiro |
| general_admin | `admin` es candidato, hoy también técnico/global | Separar facultades comerciales de reservadas; no renombrar ni recortar automáticamente |
| event_coordinator | `operations_manager` | Equivalencia parcial; descomponer `events.manage` y finanzas por acción |
| warehouse_manager | Mismo nombre; además `warehouse` heredado | Mapear diferencias de ámbitos y catálogo, no duplicar ni equiparar a ciegas |
| technician | Mismo nombre; `user` aporta permisos móviles heredados | No clasificar todos los User como técnicos; comprobar relación y funciones |
| operations_supervisor | `supervisor` y `compliance_manager` son candidatos parciales | No equivalen al supervisor objetivo: el legado puede ajustar inventario |
| cashier | Mismo nombre | Preservar POS; faltan límites y asignación sucursal/caja/turno por concesión |
| branch_manager | No equivalente exacto | `commercial_partner` mezcla etiqueta distribuidor/puesto; no reutilizar como concesión automática |
| finance_manager | Mismo nombre; `finance` legado | Conservar libros, separar registrar/autorizar y pagos propios |
| customer | `website_customer` y vínculo explícito de portal | Mapear sin conceder panel ni exigir expediente laboral |
| distributor | `commercial_partner` + membresía comercial | Separar distribuidor externo de puesto interno; el tipo comercial no concede membresía |
| event_organizer | No identificado como rol implementado completo | Reutilizar solicitudes/eventos; no crear tarifa adicional ni comisión sin convenio |

Los perfiles `maintenance_manager`, `compliance_manager` y otros legados no se eliminan porque no aparezcan en la lista objetivo. El `AuthorizationSeeder` crea perfiles faltantes y no pisa permisos personalizados existentes; no se ejecutó en la base local.

## 4. Relaciones y fuentes de información

```mermaid
erDiagram
    USERS ||--o{ USER_ROLE : posee
    ROLES ||--o{ USER_ROLE : asigna
    USERS }o--o| ROLES : rol_principal_legado
    ROLES ||--o{ ROLE_PERMISSIONS : concede
    USERS ||--o{ AUTHORIZATION_SCOPES : ambitos_globales_actuales
    USERS ||--o{ USER_PERMISSION_DENIALS : deniega
    USERS ||--o{ EMPLOYEES : enlace_sin_unicidad_DB
    EMPLOYEES ||--o{ EMPLOYEE_EVENT : participa
    EVENTS ||--o{ EMPLOYEE_EVENT : equipo
    USERS ||--o| WEBSITE_CUSTOMER_LINKS : cliente_actual
    CLIENTS ||--o{ WEBSITE_CUSTOMER_LINKS : relacion_portal
    CLIENT_TYPES ||--o{ CLIENTS : tarifa_vigente
    CLIENTS ||--o| PUBLIC_CUSTOMER_CATALOG_ACCESS : habilitacion_tarifa
    USERS ||--o{ COMMERCIAL_MEMBERS : membresia
    COMMERCIAL_ACCOUNTS ||--o{ COMMERCIAL_MEMBERS : autoriza
```

- `employees.user_id` es nullable; el modelo expresa HasOne, pero el índice local observado no es único. La migración original usa unsignedBigInteger/constrained, por lo que no asumir que declaró correctamente FK/unicidad. La muestra no tiene enlaces huérfanos o duplicados. El alta web de empleado puede existir sin cuenta; el servicio administrativo móvil puede crear/vincular User. Se deben conservar ambos casos.
- `employee_event` vincula participación/salario; `events.responsible_technician_id` es la responsabilidad de salida, no otro rol ni sinónimo de todos los empleados asignados. No consolidar automáticamente a quien figure en el equipo.
- `clients` y `client_types` son datos comerciales independientes de User/Employee. El POS registra un tipo vigente; precios por presentación se reutilizan en `price_list_items` y las ventas conservan snapshots. El seeder histórico contempla Mayorista Crédito; hay cinco tipos locales, pero no se presume que coincidan con los cinco objetivos ni se renumeran.
- `public_customer_catalog_access`: cliente/tipo y HMAC del correo aprobado; requiere usuario activo y correo verificado coincidente. Concede tarifa del catálogo, **no** acceso a historial, empleo o cuenta por cobrar. No se propone sustituirlo por login de otro empleado.
- `website_customer_links`: usuario único hacia cliente; el servicio prohíbe asignar ese cliente a otro usuario. `WebsiteCustomerRead` y `website_event_access` limitan solicitudes, cuentas y contratos. Un cliente histórico no se vincula automáticamente por coincidencia: el registro verificado deja la revisión administrativa pendiente.
- `commercial_members` permite varias personas en una cuenta comercial con `can_report/can_receive`, estado y par único. Es reutilizable para consignación, pero no constituye aún toda la membresía de empresa del documento, con contexto elegido, permisos de propietario/contabilidad y vigencias.
- Hay portal responsive, catálogo público, carritos, solicitudes, cotizaciones, eventos, contratos autorizados, comprobantes y notificaciones. Preservar invitado y POS sin registro obligatorio. No duplicar estos módulos en fases futuras.

## 5. Muestra local anonimizada

Consulta agregada en transacción **READ ONLY**, terminada con rollback; sin contraseñas, correos, teléfonos ni IDs personales exportados. No se consultó producción. [Evidencia agregada](evidencia/conteos-locales.json).

| Medida | Observado localmente |
|---|---:|
| Usuarios activos | 10 |
| Usuarios con Root / Admin / User (unión principal+pivot) | 0 / 1 / 9 |
| Usuarios multirrol / sin rol | 0 / 0 |
| Enlaces `user_role` / duplicados de par | 0 / 0 |
| Empleados / sin cuenta / enlaces huérfanos | 8 / 0 / 0 |
| Grupos de empleados con el mismo usuario | 0 |
| Clientes / tipos de cliente | 0 / 5 |
| Vínculos de portal / habilitaciones de tarifa | 0 / 0 |
| Cuentas comerciales / membresías | 1 / 1 |
| Scopes / grants directos / denegaciones | 0 / 0 / 0 |
| Permisos registrados / enlaces de permiso por rol | 20 / 0 |

Solo hay tres roles locales, aunque el código contiene perfiles nuevos. Las facultades actuales dependen de los defaults, no del número de filas en permissions. Esto es deriva entre **capacidad implementada** y **configuración de esta muestra**, no autorización para ejecutar semillas.

La muestra tiene un único Admin y ningún usuario Root; no se acredita una recuperación Root operativa. No existe `last_login_at` en users. No se puede deducir persona real, uso compartido o función efectiva por nombre, correo o rol.

| Clasificación requerida | Resultado Fase0 |
|---|---|
| Admin individual | No acreditado; requiere validación del titular y tareas |
| Admin compartido | No acreditado; no marcar automáticamente al único Admin como compartido |
| Cuentas de una misma persona | Ninguna identidad duplicada acreditada; cero grupos de teléfono normalizado repetido en la muestra, lo cual no demuestra ausencia de duplicados humanos |
| Identidad incierta | Todas las cuentas sin validación documental/operativa permanecen sin clasificación personal; no se fusionan |

**Dependencias potenciales del acceso compartido:** en esta muestra los permisos globales de usuarios/roles, configuración, dashboard administrativo, finanzas amplias, clientes preferenciales y gestión global recaen en el único Admin. Si el negocio confirma que se comparte, esas son rutas de corte prioritarias. No puede afirmarse quién lo comparte ni que sean exclusivas de esa persona. Los accesos técnicos por pertenencia de evento/comercial se deben verificar por separado.

## 6. Riesgos priorizados y evidencia

Las prioridades expresan brechas frente al documento objetivo, no regresiones introducidas por esta fase.

| ID | Prioridad/estado | Evidencia y escenario | Tratamiento futuro mínimo y prueba |
|---|---|---|---|
| R01 | P1, confirmado en diseño | `AuthorizationService.php:26`, `WarehouseScope.php:11`, esquema de scopes: permisos y ámbitos planos. Un multirrol no conserva origen del grant para decidir Carlos/Matriz/Sucursal2 | Fase1: concesión que cubra acción+recurso+ámbito+límite completa; probar Carlos positivo/denegado, sin sumar porcentajes |
| R02 | P1, confirmado en fuente/muestra | `PermissionCatalog.php:40` da todo a Root/Admin no configurados; hay un solo Admin y cero cuentas Root | No retirar Admin/defaults antes de una vía técnica individual verificada. Definir privilegios reservados y recuperación autorizada; probar último administrador y Root |
| R03 | P1, confirmado en fuente | TokenProvider registrado en `injection.dart:38` usa SharedPreferences, no secure storage | Fase3: migración compatible y comprobada del token al almacén seguro, borrado seguro del legado y pruebas de reinicio/logout; no se ejecuta ahora |
| R04 | P1, brecha funcional confirmada | `EventHandoffService.php:112` impide que quien selló prepare y reciba; no existe aquí el flujo excepcional de validación independiente solicitado para una misma persona | Fase4: conservar bloqueo y diseñar aprobación independiente identificable, sin permitir doble firma del mismo actor |
| R05 | P1, brecha confirmada en fuente | `OperationService.php:258` permite excepción de autovalidación a miembro sin rol explícito partner si tiene platform.admin. `EarningsService.php:248` y `TechnicianPaymentPolicy::create` verifican technicians.pay, pero no un flujo universal separado de autorizador y receptor | Fases5/7: definir política uniforme de autoaprobación y registro/autorización; pruebas de cuenta mixta, propio abono y propio pago. No afirmar explotación real ni cambiar reglas actuales |
| R06 | P2, confirmado esquema local | `user_role` carece de índice único compuesto; employees.user_id no es único. No hay colisiones observadas | Fase1/2: diagnóstico por lote, resolver ambigüedades con humanos y solo después constraints aditivos en copia MySQL |
| R07 | P2, confirmado | Enlaces de portal de una sola cuenta y concesión de tarifa por correo no modelan varias organizaciones ni vigencias | Fase6/8: membresías comerciales explícitas, invitación verificable y contexto, manteniendo el adaptador 1:1 legado |
| R08 | P2, confirmado | Flutter aún tiene IDs1/2/3 y fallbacks sin contrato; `AdminEmployeeService` edita rol principal y conserva pivot | Mantener compatibilidad controlada por versión; no retirar principal ni convertir User indiscriminadamente en técnico |
| R09 | P2, cobertura por completar | Borde por nombre de controlador y permisos amplios `events.manage/settings.manage`; cobertura por servicios y Livewire existe pero no acredita cada ruta futura | Matriz por acción y recurso, listado/búsqueda/contador/archivo/exportación/job; pruebas fuera del menú por módulo |
| R10 | P2, dato desconocido | No hay fuente que acredite cuenta compartida o consolidación humana, ni último acceso en users | Validación humana y vista previa; no fusionar por contacto/nombre ni transferir historia cerrada |
| R11 | P2, código heredado no expuesto en las rutas revisadas | `API/AuthController::importFromEmployees` contiene rol fijo y contraseña literal; `testFirebase` adjunta pivots. No se identificó su registro activo en las rutas revisadas | No ejecutar esos métodos como migración. Revisar su retiro o comando seguro en fase autorizada; no publicar el valor literal |
| R13 | P2, confirmado en fuente | `AuthorizationAdmin::user` audita roles/permisos efectivos/estado, pero sus snapshots antes/después no incluyen todos los scopes, denegaciones explícitas y vínculo de empleado que puede cambiar la misma operación | Fase1/2: diff completo de concesiones y relaciones con motivo/otorgante, sin secretos; probar reconstrucción de cambios de ámbito, no solo ausencia de password |
| R12 | P2, requiere verificar entorno | Login sin throttle explícito en declaraciones inspeccionadas; no se auditó gateway | Confirmar controles efectivos y cobertura de cuentas/invitaciones sin enumeración antes de cambiar límites |

Se reutilizan controles ya válidos: ajustes con autor/revisor distintos, aislamiento comercial, documentos privados, filtros de campos, idempotencia, snapshots, auditoría, verificación de responsable real y denegaciones explícitas. No suprimirlos para que el piloto multirrol parezca completo.

## 7. Verificación y límites

Ejecutadas **sin editar tests ni implementación**:

- Laravel: `AuthorizationTest`, `PanelNavigationTest`, `CustomerCatalogAccessTest`, `WebsiteCustomerPlatformTest`, `CommercialTest`: **105 pruebas, 1247 aserciones, aprobadas**. Incluyen acceso directo denegado, rol múltiple, revocación, administrador protegido, cliente sin privilegios, vínculo histórico y cuenta comercial ajena.
- Flutter: `test/core/authorization/authorization_test.dart` y `test/features/employee_menus_test.dart`: **13 aprobadas**. Cubren grants vacíos, ID desconocido con contrato, roles múltiples, respuesta tardía de otra sesión, navegación y notificaciones aisladas.
- Laravel usa exclusivamente SQLite `:memory:`, caché/sesión/cola array/sync, storage y llaves sintéticas en `/private/tmp`. Las escrituras de fixtures/migraciones de RefreshDatabase ocurren solo en esa conexión efímera; nunca en MySQL de negocio. La lectura MySQL separada fue READ ONLY. Flutter usa dobles y almacenamiento temporal de pruebas.
- No se repiten builds web/móviles ni la suite completa: no cambió código ejecutable. No se prueban login real de producción, gateway, emisión/entrega de correo/push externos, hardware ni versiones instaladas. Un test con role id1 como Admin es fixture, no demuestra IDs reales del negocio.
- No se afirma aceptación futura de Carlos, límites por concesión, validación independiente excepcional, invitaciones empresariales ni consolidación: aún no existen como entrega aprobada de esta fase.

[Matriz por módulo/acción](matriz-fase-0.md) · [Transición y reversión](transicion-fase-0.md) · [Bitácora](avance.md).
