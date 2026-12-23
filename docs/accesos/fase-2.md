# Fase 2 — Usuarios y accesos y piloto familiar

Implementación local del 18 de diciembre de 2026 según el [documento maestro](../CODEX_Accesos_y_Clientes_San_Rafael.md). Continúa la [fase 1](fase-1.md). Resultados finales y siguiente paso en [la bitácora](avance.md) y [la evidencia](evidencia/fase-2-verificacion.json). No inicia fase 3 ni activa cuentas reales.

## Funciones entregadas

La entrada **Configuración → Usuarios y accesos** abre el módulo existente `/authorization`. Conserva también el acceso administrativo anterior. El listado busca por nombre, correo o teléfono, filtra estado y muestra funciones, ámbitos y último acceso si el esquema lo proporciona. En la muestra actual no existe esa fecha y se informa «no disponible»; no se inventa.

La edición precarga los datos y reutiliza empleados y clientes. Elegir un empleado ya vinculado exige editar su cuenta original; no se duplica. Vincular cliente usa `WebsitePlatformService::setCustomerAccess`, con sus permisos y restricciones actuales. No cambia tipos de cliente, tarifas, compras o historial. Coincidir en nombre, correo o teléfono no vincula ni migra una identidad.

Cada función o permiso adicional tiene su propio recurso, inicio, vencimiento y límites. Se pueden preparar varias concesiones, marcar revocaciones individuales y consultar permiso, origen, otorgante, motivo y ámbito. La UI captura porcentajes/importes y envía enteros en puntos base/unidades monetarias menores, sin sumar límites. Estos límites no sustituyen las validaciones del dominio ni acreditan un checkout contextual, que corresponde a fase 5.

Las cuentas heredadas conservan su modo hasta marcar explícitamente la activación y confirmar la revisión. Las nuevas cuentas se registran inicialmente inactivas en el formulario; si no se establece una contraseña, reciben una aleatoria no comunicada para habilitar el recorrido por invitación. No se crea otra identidad de autenticación ni otro catálogo de personas.

## Revisión, guardado y concurrencia

`UserAccessEditor` utiliza **los mismos escritores** `AuthorizationAdmin` y `AssignmentAdministration` en revisión y confirmación. La revisión valida y simula dentro de una transacción que siempre se revierte. No persiste cuentas, concesiones, revocaciones, sesiones o auditoría, ni envía invitaciones. En MySQL las secuencias pueden avanzar al simular inserciones; los huecos de IDs son normales y no se restauran. Los IDs de registros nuevos en una revisión son provisionales.

La pantalla muestra cambios de contacto, estado, vínculos, autorización, permisos globales, denegaciones y concesiones resultantes con sus ámbitos y límites. Contraseñas y tokens no aparecen en el resultado. Un sobre cifrado de quince minutos liga actor, destinatario, intención y huella del estado revisado. La confirmación vuelve a autorizar y rechaza cambios concurrentes con 409; conserva el formulario para revisar de nuevo.

Un nonce de revisión identifica la confirmación auditada. Los escritores serializan el acceso mediante los mismos locks de roles y destinatario de fase 1. Un reintento con el mismo sobre/intención devuelve el resultado anterior, sin duplicar cuenta ni concesiones. Si se pierde la respuesta, la UI conserva exactamente la petición pendiente y exige reintentar antes de editar. No necesita una tabla de revisiones ni otro sistema de permisos.

Los permisos globales son una proyección conservadora: las concesiones acotadas siguen visibles por separado, no se aplanan. No se recuperan facultades por el rol principal ni por grants anteriores después de activar modo 2. La UI de definiciones de rol presenta diferencias antes de confirmar y envía una revisión de su definición para rechazar ediciones desactualizadas. Los endpoints legados mantienen sus contratos, validación y auditoría; el ciclo nuevo exige revisión.

## Invitaciones y sesiones

La migración `2027_01_12_000001_create_access_invitations.php` añade `users.session_version` con cero inicial y `access_invitations`, con UUID, FKs restrictivas, hash de token único, vínculo al hash del correo registrado, otorgante, motivo, vencimiento y fechas de aceptación/revocación. No modifica identidades, contraseñas ni roles existentes. Su `down()` impide borrar historia o recuperar sesiones retiradas.

La invitación se envía al correo **guardado** del usuario después del commit. El enlace canónico usa `app.url`, vence en 48 horas, es personal y de un uso; no se devuelve en la API ni se muestra en el panel. Solo se guarda su hash. Una nueva invitación revoca las anteriores pendientes. Es posible revocarla manualmente y consultar su estado sin exponer credenciales.

Aceptar permite elegir una contraseña de doce caracteres o más, verifica el acceso al correo invitado, revoca sesiones anteriores y abre la misma identidad. Una cuenta inactiva solo se reactiva si el administrador lo autorizó expresamente al emitir la invitación y conserva facultades para hacerlo al aceptarla. Se revalidan también las facultades actuales del otorgante. Cambio de correo, suspensión, revocación o vencimiento impiden usar el enlace anterior.

La página de aceptación no carga recursos externos y responde con `no-store` y `no-referrer`. Sus POST conservan CSRF y throttle. No se registran tokens o contraseñas en auditoría. El formulario de acceso ahora declara la configuración de Livewire para evitar su doble inicio y rechaza cuentas suspendidas antes de mantener una sesión autenticada.

Revocar sesiones rota el token de recordar, revoca tokens Passport y sus refresh tokens —incluidos los vinculados a access tokens ya revocados— y elimina sesiones almacenadas en DB. La versión de sesión invalida también sesiones web de otros drivers. `Login` registra la versión actual; una sesión antigua sin versión equivale a cero. Reactivar no recupera sesiones retiradas. El contador interno se oculta de la serialización de `User`.

Las rutas de credenciales limpian una sesión anterior inválida y permiten continuar anónimamente al login o invitación; no conceden acceso por esa sesión. Los demás recursos rechazan la sesión. No se renovaron tokens de dispositivos reales ni se cambió el almacenamiento Flutter en esta fase.

El envío real depende del correo configurado. Las pruebas interceptan la notificación o usan transporte array; no acreditan entrega a un proveedor externo. Un fallo de correo posterior al commit permite emitir una nueva invitación, invalidando la anterior.

## Delegación y auditoría

`AuthorizationAdmin::assertCanManage` y `AssignmentAdministration::assertDelegable` comprueban las facultades actuales y el contexto completo. Los grants no pueden ampliar ámbito, límite o vigencia del actor. Se conserva la protección de la última recuperación administrativa permanente.

La edición de roles exige autoridad sobre las facultades anteriores y nuevas, para que un operador no desactive ni vacíe un perfil superior. Las facultades reservadas requieren Root aunque estén dentro de un rol de otro nombre. Se conserva el identificador de roles canónicos y su techo; no se agregan excepciones a un perfil base por esa vía. El permiso actual no permite retirar una denegación propia para elevarse.

Se revisaron también los escritores existentes de empleados y vínculo de portal: los cambios de credenciales/identidad pasan por los controles centrales; una cuenta con concesiones no cambia de funciones a través del rol principal de empleados. Las modificaciones de identidad desde empleados revocan sesiones y conservan recuperación administrativa. No se reescribió el módulo de empleados o clientes.

La auditoría registra actor, petición, motivo, recurso y cambios de concesiones, estado y vínculos. Las definiciones conservan permisos anteriores y posteriores. Los contactos de usuario se registran mediante huellas HMAC anteriores/posteriores, para detectar el cambio sin guardar copias de correo/teléfono en el historial. Contraseñas, tokens y datos de nómina quedan excluidos.

## Vista previa de consolidación

El administrador selecciona origen, principal propuesta y clasificación explícita: misma persona con evidencia revisada, compartida o incierta. El resultado muestra las dos cuentas, referencias y conflictos de empleado, cliente, cuentas comerciales, custodia, documentos, evidencias, carritos, capturas y operaciones pendientes. Informa por separado la necesidad de conciliación financiera, sin exportar importes o documentos privados.

Cuando no existe un registro compatible de turnos, se indica **comprobar manualmente**. No se presenta como cero. Las referencias de custodia son antecedentes que requieren revisar estado y cantidades en su módulo; no equivalen a existencias físicas pendientes. Los conteos financieros no calculan un saldo ni acreditan que sea cero.

Una cuenta compartida nunca se propone como una persona: la salida exige cuentas personales independientes. La identidad incierta queda pendiente. Declarar «misma persona» tampoco autoriza una fusión. `can_execute` siempre es falso y no existe endpoint para ejecutarla. La herramienta no actualiza registros, asignaciones, saldos ni autores. La conciliación completa y cualquier traslado corresponden a fase 9.

## API administrativa compartida

Las nuevas rutas se registran en `routes/authorization.php`, bajo `/api/authorization` con Passport y `/inventory/operations/authorization` con sesión/CSRF. Los permisos y servicios son los mismos.

| Método y sufijo | Uso |
|---|---|
| GET `/users/{user}` | Datos administrativos precargados, concesiones y estado de invitaciones sin tokens |
| POST `/access/preview`; POST `/access` | Revisar y confirmar una nueva cuenta |
| POST `/users/{user}/access/preview`; PUT `/users/{user}/access` | Revisar y confirmar edición |
| POST `/users/{user}/invitations` | Emitir invitación al contacto guardado |
| DELETE `/users/{user}/invitations/{uuid}` | Revocar invitación de ese destinatario |
| POST `/users/{user}/revoke-sessions` | Revocar dispositivos sin eliminar la identidad |
| POST `/consolidation/preview` | Diagnóstico de dos cuentas, sin ejecución |

La edición usa datos básicos, `employee_id`, `client_id` opcional, `denials`, `grants`, `revoke`, `activate_scoped` y motivo. Cada nueva concesión usa el formato de fase 1 y UUID estable. Confirmar añade el `review_token` recibido. Los endpoints de invitación requieren motivo y `activate_on_accept` explícito. Emisión, revocación de sesiones y modificaciones vuelven a comprobar el destinatario; saber su ID no concede autoridad.

No se cambiaron los campos de contrato móvil `roles`, `permissions`, `modules`, `commercial_accounts`, `revision`. El retorno al workspace existente para cuentas operativas sin dashboard evita una pantalla de inicio denegada; no introduce la navegación contextual de fase 3.

## Pruebas reproducibles y evidencia

La [matriz de fase 2](matriz-fase-2.md) vincula cada capacidad a su caso positivo y denegado. El JSON de evidencia contiene cifras finales y los ocho fallos previos de la suite global. Se usó PHP 8.5 de Herd, dependencias instaladas y ninguna dependencia nueva.

- `UserAccessManagementTest`: piloto de almacén+técnico y caja+coordinación, una identidad/contraseña, revisión con rollback, reintento, conflicto concurrente, enlaces explícitos, no coincidencia automática, invitación única/vencida/revocada, correo cambiado, suspensión, epoch, refresh tokens, delegación y roles.
- Regresión dirigida: autorización, navegación, administración, móvil, catálogo cliente, portal y comercial; ver comando exacto en bitácora/evidencia.
- `node --test tests/Browser/authorization-panel.test.mjs`: reintento congelado, revisión vencida, conversión de límites, revocación individual, carrera entre búsquedas, cuenta ya vinculada y confirmación de definición.
- Vite: compilación desde el lockfile existente en `/private/tmp/psr-access-phase2-build`; conserva el aviso de chunks grandes del proyecto.
- Chrome real: formulario/CSRF, revisión sin escrituras, confirmación, dos funciones, clasificación compartida sin ejecución, invitación, inicio de sesión, acceso directo denegado, escritorio, móvil y teclado, sin errores de ejecución.
- MySQL 9.2: esquema **nuevo y sintético**, migraciones 1/2 reales, semilla repetida, rollback de revisión, confirmación/reintento, invitación tras commit y aceptación/epoch. Nombre y base PDO de Eloquent se comprueban antes de todo DDL. La base temporal se elimina; no se escribe en la base habitual.
- Flutter: las trece pruebas existentes de autorización/menús; no hubo cambios Dart ni build de aplicación.

Ensayo MySQL opcional local con privilegio para un esquema temporal:

```sh
PSR_ACCESS_PHASE2_MYSQL_REHEARSAL=1 '/Users/sergiolopez/Library/Application Support/Herd/bin/php85' tests/Browser/rehearse-user-access.php
```

Para reproducir Chrome, compilar con `--base=/qa-access-build/ --outDir /private/tmp/psr-access-phase2-build --emptyOutDir`, ejecutar `create-user-access-fixture.php` y pasar el manifiesto privado tanto a `PSR_ACCESS_FIXTURE_MANIFEST` del servidor `php85 -S 127.0.0.1:8804 tests/Browser/serve-user-access.php` como a `node tests/Browser/user-access-connected.test.mjs <manifiesto>`. Usar un fixture nuevo por ejecución: las pruebas confirman cambios y consumen su invitación. El servidor no fuerza usuarios ni omite CSRF y rechaza conexiones no loopback. El manifiesto contiene exclusivamente credenciales ficticias y no se versiona.

Capturas con personas ficticias: [escritorio](evidencia/fase-2-escritorio.png), [móvil](evidencia/fase-2-movil.png).

## Instalación gradual, recuperación y límites

La base habitual continúa sin estas migraciones aplicadas. El editor responde con un aviso 503 claro si falta la tabla de invitaciones; no intenta reparar ni sembrar datos automáticamente. Los endpoints legados y el resolvedor compatible conservan su trayectoria anterior. No se crearon cuentas reales, se reclasificó Admin ni se retiró un acceso compartido.

Antes de instalar en otra base: respaldo/restore verificado, dimensionar DDL y locks en copia equivalente, aplicar las migraciones aditivas en orden y la semilla de autorización controlada. Comprobar una vía administrativa recuperable. Probar primero con identidades ficticias y recursos explícitos, revisar resultados y solo entonces considerar cuentas piloto autorizadas. La muestra inicial sigue sin un usuario Root; no hay bootstrap ni contraseña Root automática.

La recuperación conserva tablas, huellas, invitaciones consumidas y versiones de sesión. Revocar selectivamente concesiones o enlaces mediante sus operaciones auditadas, o emitir nueva invitación. No reducir `session_version`, reactivar tokens, recuperar grants por modo 1 ni volver a un binario que ignore modo 2 o el epoch: restauraría acceso retirado. No borrar historia con rollback DDL. No se ensayaron restauración de datos productivos, volumen/contención concurrente ni un proveedor de correo real.

La fase no entrega navegación contextual Laravel/Flutter, separación de carritos/colas por contexto, integración completa de eventos/POS por ámbito ni consolidación ejecutable. No habilitar esos módulos con concesiones acotadas en operación antes de sus fases. El piloto valida la identidad y permisos con concesiones globales **ficticias**, sin ventas, custodias o saldos reales.

Se aplicaron los estándares TejuinoLabs de seguridad, datos/concurrencia, Laravel, workflow de funcionalidades/migraciones y checklists FEATURE, SECURITY y DATABASE; se reutilizó `laravel-expert`. No hay commits, publicación ni acceso a producción. Siguiente fase habilitada: **3**, previa solicitud; detenerse al cerrar esta fase.
