# Bitácora de implementación — accesos y clientes

## Estado de control

- Documento rector: [CODEX_Accesos_y_Clientes_San_Rafael.md](../CODEX_Accesos_y_Clientes_San_Rafael.md), leído completamente; copia de Descargas idéntica.
- Solicitud vigente: implementar la siguiente fase pendiente, fase 5. [Implementación y verificaciones](fase-5.md). La decisión de modalidades fue resuelta por el documento del propietario del 20-12-2026: mantener importes e incorporar consignación híbrida. Ver [avance específico](../consignaciones/avance.md); se conserva la entrada histórica del bloqueo.  Antecedente: implementar la matriz de permisos por rol. [Matriz y actualización de plantillas](matriz-permisos-roles.md); corrección transversal posterior a fase 4, sin declarar completadas las fases 5–8. El ajuste previo de [panel interno](panel-interno-unificado.md) permanece.
- Fase 0: **completada como diagnóstico/documentación**; su entrada histórica permanece debajo.
- Fase 1: **implementada y verificada localmente** como base de autorización compatible en Laravel. No activada en cuentas de negocio.
- Fase 2: **implementada y verificada localmente**: Usuarios y accesos, invitaciones, sesiones y diagnóstico de consolidación con fixtures.
- Fase 3: **implementada y verificada localmente**: contextos y espacios compatibles, aislamiento de sesión/persistencia, transporte y revocación de navegación.
- Fase 4: **implementada y verificada localmente**: permisos por evento/almacén, solicitudes y aprobación independiente, protección de proyecciones/PDF y aceptación compartida Laravel/Flutter.
- Fase 5: **implementada localmente; decisión financiera resuelta con ampliación híbrida en validación**, conforme a [fase-5.md](fase-5.md).
- Fases 6–9: **pendientes**. No se presentan las funciones anteriores del workspace como aceptación de esas fases.
- Siguiente paso: cerrar aceptación integrada con la ampliación híbrida autorizada y revisar sus verificaciones. No iniciar fase 6.
- Sin publicación, cambios de producción, migraciones en la base habitual ni reasignación de personas reales. Las fases 3 y 4 permanecen sin commits sobre los cambios locales anteriores; no se solicitó generarlos en esta ejecución. Fase 4 agrega una migración aditiva probada solo con SQLite aislado, sin dependencias. El incidente histórico del ensayo MySQL de fase 1 permanece documentado debajo.

## Entrada 2026-12-18 — Fase0

**Objetivo.** Determinar qué autenticación/roles/permisos/relaciones existen en Laravel y Flutter y cómo extenderlos sin perder acceso administrativo ni historia comercial.

**Descubrimiento.** Repositorios Laravel `pirotecnia-sr-web` (`sergio/new-design`) y Flutter `pirotecnia_san_rafael_app` (`main`). Se analizaron código actual, migraciones, rutas v1/v2/web, guards, políticas, servicios, Livewire, menús, contrato móvil, persistencia y pruebas existentes. Se respetaron todos los cambios previos del workspace.

**Hallazgos principales.** Ya existen roles múltiples, grants, denegaciones y contrato móvil; no crear otro sistema de autenticación. Faltan concesiones ligadas a ámbito/vigencia/límite; Admin y Root aún comparten facultades por default. El token móvil se guarda actualmente en SharedPreferences. El catálogo preferencial, vínculo de portal y membresía comercial son relaciones distintas. Las validaciones actuales de independencia deben mantenerse; la excepción de revisión por un tercero del propio evento necesita diseño posterior.

**Muestra anonimizada.** Lectura exclusiva de MySQL local en transacción READ ONLY: diez usuarios activos, un Admin, nueve User, ningún usuario Root, sin multirrol, ocho empleados vinculados, cero clientes, cinco tipos, una cuenta comercial con una membresía. No se exportaron nombres/contactos/IDs personales. Un Admin no se clasifica automáticamente como compartido o individual. Sin fuente humana verificable, la identidad permanece pendiente; cero duplicados de contacto no prueba identidad única.

**Reutilización.** `AuthorizationService/AuthorizationAdmin`, `PermissionCatalog/PreparationPermissions`, `WarehouseScope/EventResourceAccess`, `CommercialAccess`, `WebsiteIdentity/WebsiteVerification`, links de portal y eventos, catálogo/tarifas/POS, auditoría, revisiones/PDF, outbox, `AuthorizationData/AuthorizedNavigation`, sesión y router Flutter. No se agregaron dependencias.

**Documentos creados en Laravel.**

1. `docs/accesos/diagnostico-fase-0.md`: arquitectura real, relaciones, correspondencia de doce roles, evidencia anonimizada, riesgos priorizados y límites.
2. `docs/accesos/matriz-fase-0.md`: módulo/acción, archivo, permiso actual, facultad futura conceptual, ámbito, condición, campos sensibles y prueba positiva/denegada.
3. `docs/accesos/transicion-fase-0.md`: secuencia de fases, conservación de acceso, compatibilidad móvil/datos y reversión.
4. `docs/accesos/evidencia/conteos-locales.json`: exclusivamente agregados y metadatos de índices/columnas.
5. `docs/accesos/evidencia/verificacion.json`: resumen de las verificaciones realmente ejecutadas.
6. `docs/accesos/avance.md`: esta bitácora.

**Documento creado en Flutter.** `docs/accesos/FASE_0.md`, enlace al diagnóstico canónico y alcance local. Ningún archivo funcional modificado por esta fase.

### Pruebas base ejecutadas

PHP8.5 de Herd, Laravel con SQLite **en memoria**, caché/sesión array, cola sync, correo array y storage/llaves sintéticas temporales:

```sh
env APP_ENV=testing APP_DEBUG=false DB_CONNECTION=sqlite DB_DATABASE=:memory: CACHE_STORE=array SESSION_DRIVER=array QUEUE_CONNECTION=sync MAIL_MAILER=array LARAVEL_STORAGE_PATH=/private/tmp/psr-engineering-audit/storage APP_CONFIG_CACHE=/private/tmp/psr-engineering-audit/no-config-cache.php '/Users/sergiolopez/Library/Application Support/Herd/bin/php85' -d memory_limit=768M vendor/bin/phpunit tests/Feature/Authorization/AuthorizationTest.php tests/Feature/Authorization/PanelNavigationTest.php tests/Feature/CustomerCatalogAccessTest.php tests/Feature/Website/WebsiteCustomerPlatformTest.php tests/Feature/Commercial/CommercialTest.php --cache-directory /private/tmp/psr-access-phase0-tests
```

Resultado: **105 pruebas / 1247 aserciones / 0 fallos**. Comprueba, entre otros, usuario multirrol, denegación de acceso web directo, revocación y conservación del administrador, aislamiento comercial y verificación/vinculación de clientes. Las semillas/DDL que ejecuta RefreshDatabase pertenecen únicamente a esa conexión en memoria, no a MySQL de negocio.

Desde Flutter:

```sh
.fvm/flutter_sdk/bin/flutter test test/core/authorization/authorization_test.dart test/features/employee_menus_test.dart
```

Resultado: **13 aprobadas**. No se añadieron tests ni se adaptó implementación para cambiar el resultado. No se ejecutaron builds ni todas las suites porque esta fase solo documenta; no se reutilizan resultados de fases anteriores como si fueran nuevos. No se enviaron correos/push, no se inició sesión en producción y no se revalidaron dispositivos físicos.

**Control de integridad de alcance.** El estado Git anterior a la documentación se comparó con el inicial: sin cambios. Al concluir se comprueba que los únicos cambios de estado de esta sesión sean los directorios nuevos `docs/accesos/` en ambos repositorios. Ningún estado previo desaparece. Se ejecuta `git diff --check`; sin correcciones de código, rollback de DB ni comandos destructivos.

**Migraciones/banderas.** Ninguna nueva ni ejecutada sobre base de negocio. Las posibilidades de migración/activación futura son propuestas documentadas. No existe bandera nueva activada en Fase0.

**Lo que puede hacer ahora el usuario.** Consultar un inventario verificable, riesgos y plan de transición. Los accesos y facultades de las personas permanecen iguales. No hay nuevos privilegios ni cuentas habilitadas por esta auditoría.

**Decisiones pendientes.** Identidad y uso real de Admin; vía Root recuperable; equivalencias de roles/tipos comerciales, límites y ámbitos por concesión; versiones móviles instaladas; política exacta de revisión independiente y autoaprobación; membresías de empresas. Se requiere evidencia del negocio y fases posteriores antes de cualquier consolidación o retiro.

**Siguiente fase habilitada para solicitar, no ejecutada.** Fase1 puede partir del resolvedor existente y los riesgos R01/R02/R06. Debe preservar el acceso administrativo y probar concesiones completas antes de ampliar navegación/piloto.

**Instrucción para retomar:** «Lee `docs/accesos/avance.md` y el documento rector. Ejecuta exclusivamente la Fase1, verificando primero el código y la configuración actuales; no avances a Fase2».

**Cierre:** detenerse al entregar Fase0. No continuar por cuenta propia.

## Entrada 2026-12-18 — Fase 1

**Objetivo y alcance.** Se revisaron nuevamente maestro, diagnóstico, transición y estado real del código. Se implementó la siguiente fase pendiente: extender el resolvedor y catálogo existentes con concesiones completas y mantener compatibilidad. Se conservaron los cambios locales previos de eventos, preparación, precios y Flutter. La huella inicial de archivos permite distinguir esta entrega de ese trabajo.

**Resultado funcional.** Una identidad ficticia puede acumular técnico y cajero con la misma contraseña y sesión; revocar técnico conserva cajero. Las concesiones reúnen permiso o rol, ámbito, recurso, vigencia, límites, otorgante, motivo y revocación. El permiso debe cubrir la acción completa: no cruzar sucursales ni sumar límites. Las denegaciones explícitas prevalecen. Se conserva la última recuperación administrativa permanente y se auditan las escrituras.

**Decisiones.** Sin otra librería RBAC ni autenticación. Dos tablas normalizadas extienden el catálogo actual; no duplican usuarios ni catálogos. `authorization_version=1` conserva la compatibilidad de cuentas actuales; el modo 2 requiere activación expresa y no recupera acceso por rol principal, pivot o permiso directo antiguo. Una policy contextual nueva deniega para modo legado, sin alternativa permisiva. Las entradas antiguas sin contexto solo pueden recibir concesiones globales ilimitadas en modo 2. La integración contextual completa de cada dominio sigue en su fase.

**Archivos Laravel de esta fase.**

- Nuevos: `app/Services/Authorization/{AccessContext,AssignmentAdministration,AssignmentResolver,CanonicalRoles}.php`, `app/Policies/ScopedAccessPolicy.php`, `database/migrations/2027_01_11_000001_extend_scoped_authorization.php`, `database/seeders/ScopedAuthorizationSeeder.php`, `tests/Feature/Authorization/ScopedAuthorizationTest.php`, `tests/Browser/rehearse-scoped-authorization.php`.
- Modificados: `app/Services/Authorization/{AuthorizationService,AuthorizationAdmin}.php`, `app/Services/Inventory/InventoryAccess.php`, `app/Services/Mobile/TechnicianEventService.php`, `app/Http/Controllers/API/AuthorizationController.php`, `app/Providers/AppServiceProvider.php`, `database/seeders/AuthorizationSeeder.php`, `routes/authorization.php`.
- Documentación: esta bitácora, [implementación y operación](fase-1.md), [matriz actualizada de fase 1](matriz-fase-1.md), [ADR](../adr/0001-concesiones-de-autorizacion.md), [evidencia de pruebas](evidencia/fase-1-verificacion.json) y [ensayo MySQL](evidencia/fase-1-mysql.json).

**Flutter.** Únicamente se añadió `docs/accesos/FASE_1.md`. No se modificó Dart ni la persistencia o autenticación. Se reusó y probó el consumo actual de roles, permisos y módulos. El contrato Laravel mantiene `roles`, `permissions`, `modules`, `commercial_accounts`, `revision`; para cuentas migradas la revisión incorpora concesiones. No se envían permisos acotados como globales. La navegación contextual nueva pertenece a fase 3.

### Pruebas y resultados de fase 1

Se usó PHP 8.5.10 de Herd, SQLite en memoria, caché/sesión array, correo array, cola sync y almacenamiento/llaves sintéticas temporales. Prefijo de entorno idéntico al de la entrada fase 0. Los comandos y procedimiento MySQL se detallan en [fase-1.md](fase-1.md).

| Verificación ejecutada | Resultado | Alcance |
|---|---|---|
| `phpunit tests/Feature/Authorization/ScopedAuthorizationTest.php tests/Feature/Authorization/AuthorizationTest.php tests/Feature/Admin/AdminIntegrationTest.php` | **63 pruebas / 622 aserciones / 0 fallos** | Incluye 13 pruebas nuevas de políticas/API, multirrol, revocación parcial, denegaciones, límites, vigencia, último Root/Admin, reintentos, delegación, recursos ajenos y excepción móvil legada |
| `phpunit tests/Feature/Mobile tests/Feature/Authorization/PanelNavigationTest.php tests/Feature/CustomerCatalogAccessTest.php tests/Feature/Website/WebsiteCustomerPlatformTest.php tests/Feature/Commercial/CommercialTest.php` | **103 pruebas / 1687 aserciones / 0 fallos** | Contratos/acciones móviles y compatibilidad de navegación, catálogo cliente, portal y comercial |
| `phpunit` completo | **931 pruebas / 11324 aserciones / 8 fallos** | Barrido completo antes del último ajuste móvil; después se ejecutaron las dos suites dirigidas anteriores sobre el código final. No se declara la suite global en verde |
| Comparación aislada con siete clases originales verificadas por SHA-256 contra el inicio | **Los mismos 8 casos fallan / 50 aserciones** | Clases cargadas desde copias temporales; no se revirtieron archivos del workspace. Confirma fallos previos de clasificación, promociones, título de preparación y publicación, listados en evidencia |
| `PSR_AUTH_MYSQL_REHEARSAL=1 php85 tests/Browser/rehearse-scoped-authorization.php` | **Aprobado en MySQL 9.2.0** | Esquema sintético desechable: migración real, identidades/accesos legados intactos, 12 claves, semillas repetidas, dos funciones, revocación parcial e historial intacto; esquema temporal eliminado |
| Flutter: `.fvm/flutter_sdk/bin/flutter test test/core/authorization/authorization_test.dart test/features/employee_menus_test.dart` | **13 aprobadas** | Compatibilidad de autorización y menús; datos ficticios, sin producción |
| Pint y sintaxis PHP | **17 archivos aprobados** | Solo archivos PHP de esta fase |
| `git diff --check`, enlaces y comparación de huellas | **Aprobados** | Documentación enlazada y archivos previos ajenos a la fase conservados |

**Acceso directo y multirrol.** Las pruebas invocan directamente las APIs de concesiones y consulta de autorización, sin depender del menú. Un actor sin facultades recibe 403; tampoco puede elevarse a Root ni ampliar ámbito, límite o vigencia al delegar. Carlos vende en dos ámbitos en la policy y administra solo Matriz; 999/1000 pasan y 1001 no pasa con techo 1000. Esto verifica la base de políticas, no el checkout contextual completo de fase 5. El editor anterior rechaza reconfigurar roles/scopes de cuentas migradas. La excepción móvil usa la nueva concesión vigente en modo 2 y no restaura la anterior después de revocarla.

**Regresión de rendimiento corregida.** La prueba del dashboard detectó lecturas duplicadas al consultar estado/modo y rol principal. Se combinaron las lecturas y se usó una subconsulta para el rol, sin caché de permisos. El presupuesto existente de menos de 45 consultas y su independencia del número de productos pasa. Los selectores mantienen filtros del llamador en las ramas legada y migrada; una prueba específica impide que un OR deje escapar usuarios fuera del filtro.

**Migración y recuperación.** Aditiva y con modo 1 por defecto. No se aplicó a MySQL de negocio ni se sembraron roles en él. Se ensayó el motor real en tablas sintéticas; no una restauración de negocio, volumen ni carreras entre procesos. FKs restrictivas, índices, UUID, locks y transacciones conservan historia. `down()` rechaza borrar concesiones. Tras activar modo 2 no se debe volver al binario anterior ni restablecer modo 1, porque recuperaría privilegios antiguos. Recuperar mediante código compatible y concesiones auditadas, conservando la vía técnica permanente. Procedimiento detallado en fase-1.md.

**Incidente del ensayo local y corrección.** La primera ejecución aislada pasó. Al reforzar el manejo de URL de conexión, una segunda versión reutilizó también el nombre interno `mysql`: Schema siguió sobre la base temporal, pero Eloquent resolvió la conexión local original al crear el rol ficticio Admin. MySQL rechazó el duplicado por `roles_name_unique` antes de iniciar migración o semillas. No se creó ni reasignó una cuenta o rol, ni se aplicó DDL a la base de negocio. El intento puede haber consumido un valor de autoincremento de roles; no se conoce el contador inicial y no se intentó restaurarlo. Se informó al usuario. Se corrigió el nombre interno y se agregaron comprobaciones explícitas de base/conexión de Eloquent antes de todo DDL. El ensayo corregido terminó aprobado y eliminó su esquema temporal. Una lectura posterior en transacción READ ONLY confirma diez usuarios, tres roles, un único rol Admin y ausencia de las columnas/tablas de esta migración en negocio. Esa evidencia acredita conteos/esquema, no una comparación íntegra de todos los datos. No se accedió a producción.

**Estándares.** Aplicados gobierno/IA/documentación, datos/concurrencia, seguridad y pruebas TejuinoLabs; stack Laravel `DATA_AND_SECURITY`, workflow `DATABASE_MIGRATION`, checklists `DATABASE_CHECKLIST` y `SECURITY_CHECKLIST`, y skill `laravel-expert`. Se registran por separado las pruebas ejecutadas y los ensayos operativos futuros. No se añadió ninguna dependencia.

**Qué puede hacer ahora el usuario.** Revisar y probar localmente el catálogo y el ciclo de concesiones mediante API autenticada con fixtures; mantener las identidades actuales en compatibilidad y preparar una transición explícita. La UI de gestión contextual y el piloto familiar todavía no están entregados. No hay nuevas cuentas ni credenciales por defecto.

**Riesgos y pendientes.** Identidad real y recuperación Root inicial siguen pendientes: la muestra tiene un Admin y ningún usuario Root y no se cambió esa situación. La amplitud de Admin legado persiste para módulos pendientes. Completar UI/delegación integral y revisión de editores en fase 2, sesión/navegación Flutter en fase 3 y políticas de dominio en sus fases antes de activar cuentas acotadas en operación. Restore productivo, carga/locks y carreras MySQL, dispositivos físicos y compilación frontend/Flutter no se verificaron; no hubo cambios frontend/Dart que compilar. Los ocho fallos globales previos permanecen identificados fuera de esta fase.

**Siguiente fase habilitada, no iniciada.** Fase 2 — Usuarios y accesos y piloto familiar con datos ficticios, conservando cuentas originales. No activar automáticamente una cuenta real ni sustituir accesos compartidos.

**Instrucción para retomar:** «Lee el documento maestro y `docs/accesos/avance.md`. Implementa exclusivamente la Fase 2 sobre el código actual. Verifica primero recuperación administrativa y concesiones, respeta los cambios locales y no avances a Fase 3 ni modifiques producción».

**Cierre:** Fase 1 completada localmente como base compatible y verificada; detenerse sin iniciar otra fase.

## Entrada 2026-12-18 — Fase 2

**Solicitud y alcance.** Se consultaron completamente el maestro y esta bitácora y se verificó el estado actual de ambos repositorios. La siguiente fase pendiente era Usuarios y accesos y piloto familiar. Se implementó únicamente fase 2, reutilizando el módulo, resolvedor, concesiones, identidades, vínculos, Passport y auditoría existentes. Sin otra librería ni sistema de autenticación.

**Resultado.** Configuración incluye Usuarios y accesos. Hay búsqueda por nombre/correo/teléfono y estado, funciones/ámbitos resumidos, editor precargado, vínculos explícitos de empleado/cliente, varias concesiones por persona, límites/vigencia, origen y permisos efectivos. El último acceso se muestra si existe; la muestra no lo registra. La revisión usa los mismos escritores y revierte toda simulación; la confirmación exige una huella vigente y es reintentable sin duplicar datos. Los conflictos conservan el formulario.

Se añadieron invitaciones privadas de un uso con caducidad/revocación, contraseña elegida por el destinatario y reactivación expresamente autorizada. Suspender o modificar credenciales desde administración revoca sesiones. La versión por usuario cubre todos los drivers web, además de tokens Passport/refresh y recordar. Se bloquea el inicio de sesión de cuentas suspendidas. Una invitación válida puede abrirse tras limpiar una sesión anterior revocada, sin recuperar sus privilegios. Se corrigió la doble inicialización de Livewire en login encontrada por Chrome.

Se reforzaron las definiciones de roles y escritores existentes de empleados/vínculo de portal. Las facultades reservadas requieren Root aun dentro de roles personalizados. El actor no amplía su ámbito/límite/vigencia ni elimina una denegación propia para elevarse. La auditoría conserva permisos y vínculos antes/después y huellas HMAC de contactos, sin guardar contraseñas o tokens.

La consolidación es exclusivamente diagnóstica: muestra referencias/conflictos de ambas cuentas y conciliaciones pendientes. Compartida exige identidades personales independientes; incierta permanece pendiente. No calcula saldos, fusiona registros ni transfiere operaciones. La falta de registro compatible de turnos se informa como revisión manual. `can_execute` siempre es falso.

**Archivos Laravel.** Lista exacta en [evidencia](evidencia/fase-2-verificacion.json), comparada con las huellas del inicio de fase:

- Servicios nuevos: `UserAccessEditor`, `UserAccessView`, `AccessInvitations`, `SessionRevocation`, `AccountConsolidationPreview`, dentro de `app/Services/Authorization/`; notificación `app/Notifications/AccessInvitation.php` y controlador `app/Http/Controllers/Auth/AccessInvitationController.php`.
- Servicios existentes ampliados: `AuthorizationAdmin`, `AssignmentAdministration`, `AdminEmployeeService`, `WebsitePlatformService`; controladores `API/AuthorizationController`, `Auth/AuthController`, `AuthorizationBoundary`, `AppServiceProvider`, modelo `User` y rutas de autorización/web.
- UI: `resources/views/panel/authorization/index.blade.php`, `resources/js/authorization-panel.js`, `resources/css/access-management.css` importado desde `app.css`, formulario de invitación y configuración Livewire en login; entrada en `config/panel-navigation.php`.
- Migración aditiva `2027_01_12_000001_create_access_invitations.php`.
- Pruebas: `UserAccessManagementTest.php`; `authorization-panel.test.mjs`; `user-access-connected.test.mjs`; fixture, servidor aislado y ensayo MySQL de accesos en `tests/Browser/`.
- Documentación: [detalle de fase 2](fase-2.md), [matriz actualizada](matriz-fase-2.md), [ADR 0002](../adr/0002-revision-e-invitaciones-de-acceso.md), evidencia, capturas ficticias y esta entrada. La documentación histórica de fases 0/1 se conserva.

**Flutter.** Solo se añadió `docs/accesos/FASE_2.md`. No se modificó Dart, persistencia, navegación ni se adelantó fase 3. Se mantuvieron los campos del contrato de autorización y la denegación en servidor tras revocar tokens.

### Verificación de fase 2

Todos los datos fueron ficticios y aislados. PHP 8.5.10 de Herd, Laravel 12.53, PHPUnit existente, SQLite en memoria para la suite, caché/sesión/mail array y almacenamiento/llaves sintéticas bajo `/private/tmp`.

| Prueba / comprobación | Resultado |
|---|---|
| Base de autorización/administración, antes de cambios | 63 pruebas / 622 aserciones / 0 fallos |
| Cierre dirigido de autorización, editor, navegación, administración, móvil, catálogo cliente, portal y comercial | **183 pruebas / 2475 aserciones / 0 fallos**, incluidas **17 nuevas** de fase 2 |
| Suite completa sobre el código de cierre | **949 pruebas / 11498 aserciones / 8 fallos**; los ocho nombres coinciden exactamente con la evidencia previa de fase 1. No se declara en verde |
| Estado JS del editor: `node --test tests/Browser/authorization-panel.test.mjs` | **8 aprobadas** |
| Chrome real en loopback, sesiones de DB y CSRF habilitado | **6 comprobaciones aprobadas**, sin errores de ejecución: dos perfiles familiares con revisión/confirmación, diagnóstico compartido sin ejecución, escritorio/móvil/teclado, invitación y dos espacios operativos con acceso administrativo directo denegado |
| MySQL 9.2.0, `rehearse-user-access.php` con opt-in explícito | Aprobado: migraciones aditivas reales en esquema sintético nuevo, PDO de modelos comprobado antes de DDL, rollback de revisión, confirmación/reintento, multirrol, invitación tras commit, aceptación y versión de sesión; esquema temporal eliminado |
| Build Vite en directorio temporal, desde dependencias/lockfile existentes | Aprobado; permanece el aviso del proyecto por chunks mayores a 500 kB |
| Flutter autorización/menús | **13 aprobadas** |
| Pint y sintaxis PHP | **27 archivos aprobados**; enlaces, alcance y `git diff --check` registrados en evidencia |

Comando del cierre dirigido, usando el prefijo de entorno aislado de fase 0:

```sh
php85 -d memory_limit=768M vendor/bin/phpunit tests/Feature/Authorization/UserAccessManagementTest.php tests/Feature/Authorization/ScopedAuthorizationTest.php tests/Feature/Authorization/AuthorizationTest.php tests/Feature/Authorization/PanelNavigationTest.php tests/Feature/Admin/AdminIntegrationTest.php tests/Feature/Mobile tests/Feature/CustomerCatalogAccessTest.php tests/Feature/Website/WebsiteCustomerPlatformTest.php tests/Feature/Commercial/CommercialTest.php --cache-directory /private/tmp/psr-phase2-final-tests
```

Los comandos completos de entorno y herramientas constan en [evidencia](evidencia/fase-2-verificacion.json) y [fase-2.md](fase-2.md). No se usaron correos, notificaciones push ni dispositivos reales. Chrome consumió la invitación de su fixture y utilizó login real; no hubo cabeceras de usuario forzado ni bypass de CSRF.

**Aceptación comprobada.** Una cuenta ficticia combina almacén y técnico y otra caja y coordinación, con una sola identidad y contraseña por persona; pueden abrir el workspace y ver las funciones permitidas. La revisión explica qué concesión actúa y dónde. La consulta directa de administración falla para ambas. La confirmación no borra cuentas originales ni cambia contraseña al agregar funciones. Se verifican vínculo explícito, contacto coincidente sin vínculo, empleado/cliente ocupado, revisión obsoleta/manipulada/vencida, reintento tras confirmación, ámbito/límite/vigencia delegados, reservas técnicas, sesión revocada, invitación y estados de suspensión/reactivación. No se presenta como aceptación de preparación física, doble firma o checkout de fases posteriores.

**Migración, instalación y recuperación.** No se aplicaron las migraciones ni se sembraron cuentas/roles en la base habitual; el funcionamiento se probó en las bases temporales. El esquema incorpora versión inicial cero e invitaciones; no reasigna personas ni cambia contraseñas. El editor informa 503 si falta su migración, sin intentar reparaciones automáticas. Antes de instalar en una base habitual: respaldo/restore, medición DDL/locks, migraciones en orden, semilla controlada y acceso administrativo recuperable. No bajar contadores, restaurar tokens ni volver a un binario que ignore modo 2/epoch. No borrar historia mediante `down()`. Una revisión MySQL puede consumir secuencias sin persistir registros; no se restauran IDs.

**Estándares y decisiones.** TejuinoLabs: gobierno/documentación, seguridad/privacidad, datos/concurrencia, Laravel datos/UI/pruebas, workflows de funcionalidad y migración y checklists FEATURE/SECURITY/DATABASE; skill `laravel-expert`. Se optó por reutilizar escritores y auditoría como recibo de confirmación y por invitación a identidad existente, sin módulos duplicados. Se preservaron los cambios locales anteriores del workspace. Sin commits, push ni despliegue.

**Límites abiertos.** Persisten ocho fallos globales previos de clasificación, promociones, título de preparación y publicación. No se verificaron SMTP externo, restauración de negocio, volumen/contención MySQL ni dispositivos físicos. La fecha de último acceso sigue ausente en la muestra. La clasificación humana de cuentas reales y bootstrap Root inicial siguen pendientes; no se creó una vía de recuperación artificial. No sustituir cuentas compartidas o activar ámbitos de módulos pendientes antes de las fases 3/4/5. No se ejecutó una consolidación.

**Qué puede hacer ahora el usuario.** Revisar el editor local y reproducir el piloto con sus fixtures, preparar concesiones con contexto, revisar cambios antes de guardar, invitar/revocar/suspender cuentas autorizadas y diagnosticar conflictos sin alterar historia. Para usarlo en la base habitual se requiere instalar las migraciones documentadas; no se activó automáticamente ninguna cuenta real.

**Siguiente fase habilitada, no iniciada.** Fase 3 — Navegación Laravel y Flutter.

**Instrucción para retomar:** «Consulta el maestro y `docs/accesos/avance.md`. Implementa exclusivamente la Fase 3, verificando antes el código y recuperación administrativa. Conserva los contratos, los cambios locales y la separación por usuario/contexto; no adelantes fases 4–9 ni modifiques producción».

**Cierre:** Fase 2 implementada y verificada localmente. Detenerse sin iniciar fase 3.


## Entrada 2026-12-18 — Fase 3

**Alcance.** Se consultaron completamente el maestro y la bitácora y se confirmó que la siguiente fase era Navegación Laravel y Flutter. Se implementó exclusivamente fase 3 en ambos repositorios, sobre la rama local `sergio/microcommits-operacion-20261218`. Se preservaron los microcommits previos y todos los Markdown ajenos a esta fase. No se activaron personas reales ni se migraron datos del negocio.

**Resultado funcional.** Una sesión reúne Vista general, Operación, Mis eventos, Ventas y Mi cuenta personal, con módulos únicos según capacidades. El selector permite los contextos de almacén, establecimiento y cuenta comercial que la identidad ya tenía permitidos y muestra el activo. La cuenta personal no revela menús, búsqueda o avisos internos y las rutas internas también se deniegan en servidor. En la empresa seleccionada se filtran las cuentas y desaparecen las facultades internas de staff. Los ámbitos desconocidos/revocados y el propietario anterior de una pestaña se rechazan.

**Contrato y decisiones.** Se extiende el recurso actual con `access_version`, `contexts` y `active_context`, manteniendo los campos planos y clientes instalados. Se conservan capacidades/límites por concesión y la revisión de accesos; cambiar de contexto por sí mismo no modifica esa revisión. El contexto únicamente intersecta las autorizaciones existentes. Las superficies que aún necesitan una política contextual de fases 4/5 no se habilitan convirtiendo sus permisos acotados en globales. Se reutilizan los selectores de almacén/caja y membresías y no se modifican descuentos, pagos, dobles firmas ni reglas comerciales. [Detalle](fase-3.md), [matriz](matriz-fase-3.md) y [ADR 0003](../adr/0003-contextos-de-navegacion-y-sesion.md).

**Aislamiento.** Borradores, carritos, dispositivos de venta y colas conservan usuario/contexto y sus UUID originales. Las instancias de repositorio y las peticiones quedan ligadas a la identidad/contexto de origen. Cambiar identidad/contexto o revisión retira el módulo montado antes de abrir otro. Antes de sincronizar se refrescan accesos y cada escritura se revalida en el servidor, que rechaza revisión obsoleta. Una respuesta tardía no aplica permisos ni cierra la sesión siguiente. Web revalida visibilidad/denegaciones y periódicamente; se comprobó la revocación desde una segunda sesión real. Flutter migra el TokenProvider a almacenamiento protegido ya instalado y elimina la copia de preferencias/Hive después de comprobarla; no añade librería ni recupera secretos por una alternativa insegura.

### Archivos y reutilización

Laravel:
- `NavigationContext` nuevo; se extienden `AuthorizationService`, `API/AuthorizationController`, `AuthorizationBoundary`, `PanelNavigation`, `WarehouseScope`, `CashierService.locations` y `CommercialAccess`.
- Rutas `authorization.php`/`web.php`; `workspace.blade.php`, layout y sidebar existentes; nuevo `access-context.js` y adopción en los transportes de accesos, inventario, POS y comercial y en las claves de preparación/dispositivo.
- Nuevas regresiones `NavigationContextTest.php`, `access-context.test.mjs` y `navigation-context-connected.test.mjs`.
- Esta bitácora, fase/matriz/ADR y evidencias ficticias. Lista exacta de archivos de código en [fase-3-verificacion.json](evidencia/fase-3-verificacion.json).

Flutter:
- Se extienden `AuthorizationData/AuthorizationService`, `AppDataManager`, `GoRouter`, `WorkspaceScreen`, interceptores, composición de dependencias y sincronización.
- Se reutilizan los repositorios de recepción/materiales/protocolos, la cola del ciclo de evento, `CaptureStore`, captura inteligente, comercial y POS. Las claves generales anteriores se conservan.
- Nuevos `SecureTokenService` sobre TokenProvider y `navigation_context_test.dart`; `docs/accesos/FASE_3.md`. No hay cambios nativos ni nuevas dependencias.

### Pruebas de cierre

PHP 8.5.10, Laravel 12.53.0, SQLite en memoria, caché/sesión array, correo array y storage sintético temporal. Chrome usa sesiones y CSRF reales con un fixture SQLite desechable; ningún usuario automático o bypass de autenticación.

| Verificación | Resultado |
|---|---|
| Autorización, accesos, navegación, administración, móvil, catálogo/portal, comercial, borradores POS y preparación | **258 pruebas / 3093 aserciones / 0 fallos** |
| Último subconjunto de contextos tras acotar módulos comerciales sin membresía | **8 pruebas / 66 aserciones / 0 fallos**, incluidas en la cobertura anterior |
| Flutter 3.44.7 / Dart 3.12.2: autorización, menús, colas, materiales, recepción, protocolos y POS | **154 aprobadas** |
| Analizador Dart sobre los archivos modificados | **19 archivos, sin incidencias** |
| Analizador completo de Flutter | **34 diagnósticos existentes; cero nuevos** frente al reporte anterior. No se presenta como análisis global sin avisos |
| APK `flutter build apk --debug --no-pub` | **Compilado** en `build/app/outputs/flutter-apk/app-debug.apk`; sin instalación/publicación |
| Vite a directorio temporal | **Aprobado**; conserva advertencia de chunk mayor de 500 kB |
| Node: acceso, editor y formato | **10 aprobadas** |
| Chrome con sesión real | **Aprobado**: contexto personal/operativo sin otra contraseña, ruta interna denegada, dos roles, revocación desde otra sesión, menú actualizado y segundo rol conservado |
| Escritorio 1440×1000, tableta 768×1024 y móvil 390×844 | **Sin desbordamiento horizontal**; capturas ficticias guardadas |
| Pint / diff --check | **11 PHP aprobados** y ambos repositorios sin errores de whitespace |

Pruebas dirigidas:
```sh
# Con el prefijo aislado de entorno descrito en fase 0/1:
php85 -d memory_limit=768M vendor/bin/phpunit tests/Feature/Authorization/NavigationContextTest.php tests/Feature/Authorization/UserAccessManagementTest.php tests/Feature/Authorization/ScopedAuthorizationTest.php tests/Feature/Authorization/AuthorizationTest.php tests/Feature/Authorization/PanelNavigationTest.php tests/Feature/Admin/AdminIntegrationTest.php tests/Feature/Mobile tests/Feature/CustomerCatalogAccessTest.php tests/Feature/Website/WebsiteCustomerPlatformTest.php tests/Feature/Commercial/CommercialTest.php tests/Feature/Authorization/PosDraftTest.php tests/Feature/Inventory/EventPreparationUxTest.php --cache-directory /private/tmp/psr-phase3-tests

.fvm/flutter_sdk/bin/flutter test --no-pub test/core/authorization test/features/employee_menus_test.dart test/features/event_operations_outbox_test.dart test/features/material_control_test.dart test/features/receipt_test.dart test/features/event_progress_test.dart test/features/pos
.fvm/flutter_sdk/bin/flutter build apk --debug --no-pub

node --test tests/Browser/access-context.test.mjs tests/Browser/authorization-panel.test.mjs tests/Browser/preparation-format.test.mjs
npm run build -- --outDir /private/tmp/psr-phase3-build --emptyOutDir
```

El recorrido conectado reutiliza `create-user-access-fixture.php`/`serve-user-access.php` con manifiesto privado desechable y `navigation-context-connected.test.mjs`. Las credenciales del fixture no se copiaron a documentación. [Evidencia](evidencia/fase-3-verificacion.json), [escritorio](evidencia/fase-3-escritorio.png), [tableta](evidencia/fase-3-ipad.png), [móvil](evidencia/fase-3-movil.png).

**Estándares y checklists.** Aplicados principios de gobierno, datos/concurrencia, seguridad, IA/Git; Laravel arquitectura/datos; Flutter arquitectura/red/UI; workflow NEW_FEATURE y habilidades laravel-expert/flutter-expert. FEATURE: aceptación del maestro y estados de verificación/vacío/rechazo en workspace. SECURITY: objeto/contexto/propietario/revisión comprobados por API, CSRF real y credenciales fuera de evidencias. MOBILE: respuestas tardías, migración/logout y particiones comprobados; POS ya incluye pruebas de texto máximo y visuales. La comprobación física de lector de pantalla, iPad, Android y Keychain/iOS permanece pendiente y no se sustituye por una casilla aprobada.

**Migraciones, compatibilidad y recuperación.** Sin migraciones/semillas nuevas ni cambios en la base habitual. Se conservan las concesiones de fase 1 y los contratos antiguos. La migración del token solo afecta almacenamiento local de la app cuando se usa. No revertir cuentas migradas a modo legado ni reponer tokens en preferencias: una app anterior debe iniciar sesión nuevamente. Mantener los borradores cifrados y recuperar cada operación con su UUID; nunca copiarla bajo otra persona o empresa. Las políticas completas de dominio siguen en sus fases.

**Límites.** No se ejecutaron iOS ni dispositivos físicos, lector de pantalla nativo, push/SMTP externos ni restauración de negocio. Los avisos de Gradle 8.13/Kotlin 2.2.10 y Vite permanecen; no se actualizaron dependencias. No se repitió ni se declara verde la suite global con los ocho fallos previos documentados. Los fixtures compartidos no son una validación de identidad de familiares reales ni autorizan retirar cuentas actuales.

**Qué puede hacer ahora el usuario.** Probar localmente navegación multirrol y contextos con una sola sesión, verificar la revocación y el aislamiento del carrito/colas en fixtures, y revisar APK/capturas. No hay personas nuevas habilitadas ni datos comerciales reclasificados. La fase 3 queda cerrada localmente y se detiene aquí.

**Para retomar:** «Consulta el maestro y `docs/accesos/avance.md`. Implementa exclusivamente la **Fase 4 — Eventos y almacén** sobre el código actual, ejecuta su aceptación y actualiza la bitácora. No avances a fase 5 ni modifiques producción».

## Entrada 2026-12-18 — Fase 4

**Alcance.** Se consultaron nuevamente el maestro, bitácora, arquitectura y cambios locales de ambos repositorios. Se ejecutó exclusivamente Eventos y almacén. Se preservaron los cambios de fase 3 que ya estaban en el workspace. No se migró la base habitual, no se activaron personas reales y no se hicieron commits, merges, push, publicación o cambios productivos.

**Resultado.** La autorización llega al evento real, almacén y a todas las partidas/eventos de una salida. Las consultas filtran antes de contar/paginar y no elevan concesiones acotadas a globales. El catálogo distingue reprogramación, paquete, anticipo, precios, contrato, cancelación y aprobación posterior a preparación, además de operaciones independientes de inventario. Las capacidades existentes de preparación siguen separadas. Coordinación no obtiene finanzas por conservar `events.manage`.

Se agregó un sobre durable de solicitud/revisión sobre el evento existente: otra persona autoriza, se revalidan permisos y fuente, se auditan ambos actores y se aplican los servicios actuales dentro de una transacción. Los reintentos mantienen UUID, se comprueba el permiso antes de recuperar una escritura y una fuente modificada requiere nueva solicitud. Los bloqueos históricos no se omiten mediante una aprobación.

Almacén y técnico comparten la misma hoja, con declaraciones independientes y evidencia conservada. El ayudante puede consultar lo asignado sin confirmar por el responsable ni ver el saldo encargado a otro. Mis ganancias conserva empleado y eventos propios autorizados. Supervisión revisa sin modificar declaraciones, atribución económica ni cantidades. Un multirrol puede preparar su propio evento pero no también confirmar esa recepción. Recolección, tránsito e ingreso utilizable conservan sus efectos distintos; un cobro no cierra el regreso.

**Proyecciones y PDF.** Se revisaron lectura, listas y respuestas de escritura, no solo botones. La lectura operativa elimina campos económicos/contratos. Para una lectura completa se comprueban las facultades correspondientes; un permiso financiero aislado tampoco amplía el payload de preparación. El saldo autorizado del responsable sigue siendo una proyección específica. El PDF sin saldo tiene una caché distinta de la variante con cobro y de la completa; cambiar responsable no reutiliza el archivo más amplio. Otra identidad autenticada no puede usar el enlace del autor. Se conserva la compatibilidad de enlaces de capacidad ya instalados para navegador externo anónimo, con revalidación de origen; no se afirma que ese navegador adquiere una autenticación propia.

**Archivos y decisiones.** [Detalle](fase-4.md), [matriz](matriz-fase-4.md), [ADR 0004](../adr/0004-autorizacion-contextual-de-eventos.md) y [lista exacta/evidencia](evidencia/fase-4-verificacion.json). Laravel: 59 archivos funcionales/vistas/rutas/fixtures/pruebas de esta fase, incluyendo adaptadores `EventAccess/EventPermissions`, solicitudes `EventChanges`, migración aditiva y controladores; se integran preparación, hoja, salidas, custodia, incidencias, catálogo de inventario, proyecciones/PDF y ganancias. Flutter: ocho archivos Dart/pruebas; navegación contextual verificada, repositorio/cola, controles existentes y `EventChangesView`. Sin nuevas dependencias ni cambios nativos. No se duplicó un libro, captura o modelo de evento.

### Verificación de cierre

| Comprobación realmente ejecutada | Resultado |
|---|---|
| Barrido ampliado PHP: autorización, inventario, eventos, móvil, administración, técnicos y CSV | **551 pruebas / 6235 aserciones; 546 aprobadas y 5 fallos previamente documentados** |
| Último endurecimiento de proyecciones: autorización acotada, preparación UX y hoja técnica | **77 pruebas / 705 aserciones / 0 fallos**, posterior al barrido anterior |
| Regresión Flutter: autorización/contextos, menús, cola, materiales, recepción, progreso y POS | **157 aprobadas** |
| Análisis de los ocho archivos Dart de fase 4 | **Sin incidencias** |
| APK debug final | **Compilado**, sin instalación ni publicación |
| Vite final a directorio temporal | **Aprobado**; conserva aviso de chunk superior a 500 kB |
| Pruebas Node de contexto, accesos y formato | **10 aprobadas** |
| Flutter conectado con Laravel, SQLite nuevo y actores sintéticos acotados | **Dos etapas aprobadas**: captura de almacén y recepción/corrección independiente del técnico |
| Chrome conectado al mismo fixture | **Preparación/entrega y consulta de hoja validada aprobadas**; refleja ambas capturas, kit compartido e historial |
| Anchos 1440/768/390 | **Sin desbordamiento horizontal medido**; las fuentes de iconos externas no se reproducen completamente en el fixture sin red |
| Pint y `git diff --check` | **Aprobados** sobre código de fase 4 y ambos repositorios |

Los cinco fallos del barrido coinciden exactamente con un subconjunto de los ocho registrados en fases 1/2: clasificación en `PosCameraScannerTest`, tres de `ProductIdentificationTest` y el título anterior de preparación en `InventorySupplyTest`. No se modificaron sus expectativas ni se declara verde la aplicación completa. El piloto de coordinación de accesos sí se actualizó para comprobar `events.reschedule`, porque en modo acotado la facultad amplia anterior ya no pertenece a ese perfil.

La aceptación conectada comprobó dos revisiones independientes, diferencia de cantidades, corrección de una partida sin borrar la otra revisión, prohibición del técnico ajeno, kit compartido, **15 radios** de existencia final y reintento de salida con el mismo UUID sin duplicación. La regresión adicional verificó ingreso parcial/custodia acotada y pago completo con recolección todavía pendiente. Las capturas de [escritorio](evidencia/fase-4-hoja-escritorio.png), [tableta](evidencia/fase-4-hoja-ipad.png) y [móvil](evidencia/fase-4-hoja-movil.png) contienen solo datos ficticios. El fixture selecciona identidades sintéticas en loopback para ejercitar las políticas reales; no sustituye una prueba de autenticación productiva.

Comandos de referencia (el prefijo aislado de fase 0/1 fija `APP_ENV=testing`, SQLite `:memory:`, caché/sesión array, correo array, storage temporal y PHP 8.5 de Herd):

```sh
php85 -d memory_limit=768M vendor/bin/phpunit tests/Feature/Authorization tests/Feature/Inventory tests/Feature/Events tests/Feature/Mobile tests/Feature/Admin/AdminIntegrationTest.php tests/Feature/Technicians tests/Feature/Products/ProductCsvTest.php --cache-directory /private/tmp/psr-phase4-tests
php85 -d memory_limit=768M vendor/bin/phpunit tests/Feature/Authorization/EventScopedAccessTest.php tests/Feature/Inventory/EventPreparationUxTest.php tests/Feature/Inventory/EventTechnicianSheetTest.php --cache-directory /private/tmp/psr-phase4-tests
.fvm/flutter_sdk/bin/flutter test --no-pub test/features/event_access_phase4_test.dart test/core/authorization test/features/employee_menus_test.dart test/features/event_operations_outbox_test.dart test/features/material_control_test.dart test/features/receipt_test.dart test/features/event_progress_test.dart test/features/pos
.fvm/flutter_sdk/bin/flutter build apk --debug --no-pub
npm run build -- --outDir /private/tmp/psr-phase4-build --emptyOutDir
node --test tests/Browser/access-context.test.mjs tests/Browser/authorization-panel.test.mjs tests/Browser/preparation-format.test.mjs
```

El análisis Dart se limitó a los ocho archivos exactos de la evidencia; no se presenta como un análisis global sin los avisos anteriores. Para repetir el recorrido conectado, usar el orden y guardas de [fase-4.md](fase-4.md). No copiar manifiestos privados de fixtures, tokens ni llaves a documentación.

**Migración/activación.** Nueva tabla `event_change_requests` con referencias restrictivas e historial de autor/revisor. Migración ejecutada solo por RefreshDatabase/fixtures SQLite. Antes de habilitar el nuevo flujo en otro entorno, aplicar su migración y revisar catálogo/concesiones conforme al procedimiento del proyecto. No existe bandera nueva. Los seeders preservan personalizaciones: actualizar el catálogo no asigna automáticamente facultades nuevas a roles configurados. La aplicación habitual y las personas reales no se convirtieron a modo acotado.

**Compatibilidad y recuperación.** Se conservan rutas y clientes previos, UUID, particiones de sesión/contexto y controles de stock/regulación/custodia. Para retirar una activación, revocar solo sus concesiones y coordinar la versión móvil, preservando solicitudes y evidencias. No volver indiscriminadamente a modo legado ni borrar la tabla si contiene historia. Las ramas y HEAD permanecieron iguales a los iniciales.

**Estándares.** Core de gobierno/seguridad/datos-concurrencia/Git; Laravel autorización/datos; Flutter arquitectura/red/offline/UI/pruebas; workflow NEW_FEATURE, checklists FEATURE/SECURITY/MOBILE y habilidades laravel-expert/flutter-expert. Se probaron accesos directos fuera del menú, dos roles en una identidad, denegaciones, revocación y usuario desactivado con objeto previamente cargado.

**Límites.** No se probaron producción, SMTP/push externos, MySQL nativo/carreras sobre MySQL, iOS, dispositivos físicos ni lector de pantalla nativo. Se conservan los avisos existentes de Gradle/Kotlin y Vite y los fallos previos descritos. El aislamiento por permisos se comprobó con identidades ficticias; no se verificó ni consolidó la identidad de familiares reales.

**Qué puede hacer ahora el usuario.** Revisar localmente el flujo compartido y sus pruebas, solicitar/revisar cambios con facultades independientes y probar los rechazos por ámbito, revocación o conflicto sin alterar movimientos de inventario. La activación en cuentas reales queda fuera de esta ejecución.

**Siguiente fase habilitada, no iniciada.** Fase 5 — POS, sucursales, caja y finanzas.

**Para retomar:** «Consulta el maestro y `docs/accesos/avance.md`. Implementa exclusivamente la **Fase 5**, ejecuta su aceptación y actualiza la bitácora. Conserva las fases previas y no modifiques producción».

**Cierre:** fase 4 completada localmente; detenerse aquí.

## Entrada 2026-12-18 — Ajuste aprobado: panel interno unificado

El usuario aprobó simplificar los espacios tras expresar desacuerdo con su implementación. Se unificó el menú interno Laravel/Flutter, se retiró el selector global de recursos y se conservaron cuentas reales de cliente/empresa y filtros dentro de los módulos. No se ampliaron permisos globales ni se reasignaron borradores/outbox; se añadió compatibilidad `workspaces` y protección de ciclo de vida al cambiar el filtro móvil.

**Aceptación ejecutada:** Laravel 300 pruebas/3770 aserciones; Flutter 160 pruebas; JavaScript 10 pruebas, todas aprobadas. Chrome con login y CSRF reales sobre fixture aislado confirmó multirrol, revocación, filtro local, continuidad de pendiente y tres anchos. Pint, analizador dirigido, Vite y APK debug aprobados. No certifica dispositivos físicos/iOS ni suites completas.

**Documentación:** [diseño, archivos y límites](panel-interno-unificado.md), [ADR 0005](../adr/0005-panel-interno-unificado.md), [evidencia](evidencia/panel-interno-unificado-verificacion.json). Sin commits, cambios en base habitual ni publicación. Los cambios previos permanecen. **Siguiente fase: 5, pendiente.**

## Entrada 2026-12-18 — Seeder dedicado de roles faltantes

Se agregó `MissingRolesSeeder` como entrada operativa que valida el esquema y reutiliza `ScopedAuthorizationSeeder`/`CanonicalRoles`, sin duplicar definiciones ni ejecutar el seeder general. Completa roles ausentes y conserva equivalentes, permisos personalizados, usuarios y asignaciones. No ejecutado en la base habitual ni producción.

Verificación: **16 pruebas / 147 aserciones / cero fallos**, SQLite en memoria (`MissingRolesSeederTest` y `ScopedAuthorizationTest`); Pint aprobado para los dos archivos PHP y `git diff --check` sin errores. [Uso y límites](seed-roles-faltantes.md). Fase 5 continúa pendiente.

## Entrada 2026-12-18 — Matriz explícita de permisos por rol

Se separaron los perfiles canónicos de las plantillas heredadas, se completaron facultades existentes de coordinación, almacén, supervisión, sucursal y finanzas y se mantuvieron los tres perfiles externos sin permisos internos. Sus capacidades siguen condicionadas por cliente/cuenta/evento vinculado; no se inventaron concesiones globales para sustituir esas relaciones. Tres controles de caja basados en Root/Admin ahora verifican permisos de descuento, corrección y ubicaciones. Se bloquea el pago al propio empleado en el servicio financiero.

`RolePermissionsSeeder` es una actualización explícita de plantillas originales reconocidas; agrega faltantes, conserva roles personalizados/inactivos, privilegios legados y asignaciones/denegaciones. `MissingRolesSeeder` no cambia su comportamiento. Ninguno se ejecutó en la base habitual ni producción.

**Pruebas:** suite final dirigida 42 pruebas/496 aserciones, aprobada; regresión amplia 352 pruebas/4029 aserciones con cuatro fallos históricos de clasificación de productos, documentados en la matriz. Pint, sintaxis PHP y diff sin errores. Sin cambios Flutter, dependencias, migraciones ni commits.

**Límites expresos:** esto configura perfiles y corrige controles existentes, no completa las fases 5–8. El alta heredada de eventos aún exige `events.manage` y necesita adaptación para aplicar `events.create` sin exponer precios/nómina; no se dio ese permiso amplio al coordinador. La [matriz](matriz-permisos-roles.md) separa definiciones, controles aplicados y flujos pendientes. Fase 5 sigue pendiente.

## Entrada 2026-12-19 — Fase 5

Se consultaron completamente maestro y bitácora, identificando POS, borradores, recibos, operaciones comerciales, concesiones y navegación reutilizables. Se implementaron ámbitos de sucursal, cajas/turnos/cortes, excepciones con aprobación independiente ligada al contenido, abonos en revisión, proyección sensible, permisos financieros y pantallas web/Flutter. Detalles, activación y riesgos en [fase 5](fase-5.md), [matriz](matriz-fase-5.md) y ADR 0006. Sin dependencias, commits, publicación, migraciones en base habitual ni asignaciones reales.

Pruebas: PHPUnit dirigido 59/726 aprobadas; regresión amplia 451/5042 con cuatro fallos previos de clasificación y una expectativa contextual anterior corregida y aprobada en la selección dirigida. Node 12 aprobadas. Flutter 165 aprobadas y una conectada adicional. Chrome con sesión/CSRF reales verifica sucursales, turno, aprobación, cambio, idempotencia y corte; capturas 1440/768/390. Vite compila. DDL nuevo pasa MySQL aislado; migración histórica 2026_12_04_000005 falla 1055 e impide certificar cadena completa. Esquemas desechables eliminados.

**Decisión pendiente consultada expresamente:** el maestro dice mantener modalidades por línea, pero el checkout existente reparte importes y sus pruebas rechazan modalidad por producto. Se conserva el comportamiento hasta recibir definición; no se asume autorización por silencio. Por ello fase 5 queda en curso y no se habilita fase 6. No se declaran certificados dispositivos, iOS ni concurrencia MySQL. Los resultados finales adicionales se registran debajo.

**Verificación final:** regresión amplia 451 pruebas / 5043 aserciones / cuatro fallos previos de clasificación; sin el fallo contextual inicial. Dirigidas 59/726 aprobadas; Flutter 165 más una conectada, análisis limpio y APK debug compilado; Node 12; Chrome conectado aprobado. Sintaxis PHP 41 archivos, Pint acotado y formato Dart verificados. Estilo heredado detectado en servicios existentes se conserva sin reformateo masivo. HEAD y ramas de ambos repositorios permanecen iguales. Normas aplicadas: instrucciones de repositorio y estándares centrales core/Laravel/Flutter, workflow de nueva funcionalidad; reutilización, concesiones completas, enteros monetarios, auditoría, idempotencia y compatibilidad.

**Limpieza pendiente:** la revisión automática no permitió terminar el servidor PHP local 127.0.0.1:8804 por falta de créditos del workspace; comando no ejecutado, sin eludir el control. Permanece con fixture sintético. Esquemas MySQL temporales sí eliminados. No confundir el servidor de pruebas con producción.

## Entrada 2026-12-20 — Decisión y ampliación de consignaciones

El nuevo documento del propietario resuelve expresamente la contradicción consultada en fase 5: conservar reparto por importes y no implementar modalidades por línea para consignaciones. Se actualizan ambos maestros; subfases H0–H7 se siguen en [bitácora de consignaciones](../consignaciones/avance.md). Se implementa cuenta híbrida optativa con mercancía y dinero separados, reutilizando la infraestructura actual. Las funciones históricas quedan preservadas; ninguna persona ni cuenta de negocio fue convertida. La fase 6 de clientes no se inicia por esta ampliación.

**Cierre local de la ampliación:** 171 pruebas PHP, 128 Flutter, 50 JavaScript y recorridos conectados web/Flutter aprobados; detalle de solapamientos y límites en la bitácora específica. El caso de 6,000 a favor y reembolso a cero queda verificado. El servidor de fixtures que permanecía activo desde la ejecución anterior fue detenido con autorización automática y el puerto dejó de escuchar. Sin migración de base habitual ni producción.


## Entrada 2026-12-20 — Cierre local de consignaciones híbridas

Se completaron los pendientes automáticos de la ampliación: cadena completa y concurrencia MySQL/InnoDB, API con Passport real, reapertura con motivo y actualización de indicadores, respuestas asíncronas acotadas al cliente/cuenta/acción y regresión Flutter. [Bitácora específica](../consignaciones/avance.md) e [informe y pruebas](../consignaciones/cierre-local-2026-12-20.md). Estado IMPLEMENTADO_Y_VALIDADO_LOCALMENTE; quedan dispositivos físicos y ensayo de datos representativos para un despliegue autorizado. Se conserva el alcance de las demás fases; no se inicia fase 6. Base habitual y producción sin cambios; sin commits ni merge.
