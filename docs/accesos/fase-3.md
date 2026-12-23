# Fase 3 — Navegación Laravel y Flutter

Implementación local del 18 de diciembre de 2026 conforme al [maestro](../CODEX_Accesos_y_Clientes_San_Rafael.md). Continúa la fase 2. No activa cuentas reales ni inicia las políticas granulares de eventos, POS o portal de las fases siguientes.

## Resultado

Una sesión reúne Vista general, Operación, Mis eventos, Ventas y Mi cuenta personal según sus módulos disponibles. Se puede elegir contexto de almacén, punto de venta o cuenta comercial entre los autorizados, sin elegir un rol ni otra contraseña. El contexto se muestra en la cabecera y el selector web y en el espacio de trabajo Flutter. Los módulos no se repiten dentro del espacio elegido.

Laravel agrega al contrato existente de sesión/perfil:
- `access_version`: modo compatible o concesiones de fase 1.
- `contexts`: identificador, nombre, tipo/recurso, capacidades y límites originales por concesión, módulos implementados y espacios.
- `active_context`: selección de la petición/sesión.
- `revision`: cambia al cambiar accesos, ámbitos, vigencias o membresías. Seleccionar otro contexto no cambia por sí mismo esta revisión.

Se conservan `roles`, `permissions`, `modules` y `commercial_accounts`. Los permisos limitados o de otro ámbito no se promueven a permisos globales. Las capacidades de dos concesiones conservan sus límites separados; no se suman.

Los ámbitos provienen de concesiones vigentes, almacenes permitidos por el mecanismo existente, establecimientos realmente disponibles en caja y membresías comerciales propias. No se publican ámbitos ajenos por conocer un identificador. Los contextos de evento se publican como capacidades; sus accesos contextuales de dominio se integrarán en fase 4.

## Componentes reutilizados

Se extienden AuthorizationService, AssignmentResolver, AccessContext, AuthorizationBoundary, PanelNavigation, WarehouseScope, CashierService.locations y CommercialAccess. NavigationContext coordina la proyección de navegación y su acotación, sin otro sistema de roles/autenticación.

Flutter conserva AuthorizationData, AuthorizationService, AppDataManager, GoRouter, WorkspaceScreen, los repositorios existentes de recepción/materiales/protocolos, CaptureStore y el POS. SecureTokenService implementa el mismo TokenProvider y utiliza flutter_secure_storage ya instalado. No se agregaron dependencias.

## Fronteras y decisiones

La selección visual **no autoriza una operación**. La petición intersecta el contexto elegido con las políticas que ya existían. WarehouseScope acota consultas/movimientos y CashierService acota los establecimientos consultables/elegibles; no se agregaron excepciones de precio, descuento, crédito, pagos o revisión propia.

Solo se ofrecen módulos respaldados por las superficies existentes. Una concesión exclusivamente acotada cuya superficie aún requiere permiso global aparece como capacidad, sin habilitar artificialmente esa superficie. Su política contextual corresponde a las fases 4/5. No se activaron cuentas del negocio para sortear esta limitación.

En la cuenta personal se ocultan navegación, búsqueda y avisos internos y se deniegan sus rutas, incluso si la persona también administra. Se enlaza al portal actual y al perfil móvil; no se duplica ni adelanta el portal de fase 6. En una empresa seleccionada se filtran las cuentas y se deshabilitan facultades internas de personal; ser Admin no convierte esa vista comercial en la consola administrativa.

El contrato general conserva las cuentas que ya podía consultar la identidad para compatibilidad; los datos y acciones del contexto comercial seleccionado pasan por su filtro y membresía. No se elige automáticamente otra tarifa o una empresa más favorable.

## Sesión, transporte y persistencia

Web:
- POST /workspace/context valida y guarda la selección en la sesión, bajo una clave por usuario.
- GET /workspace/access reutiliza el recurso de autorización con Cache-Control privado/no-store.
- Las páginas autenticadas incluyen propietario, contexto y revisión en metadatos. Los transportes de POS, inventario/preparación, comercial y accesos los adjuntan a las peticiones.
- X-Access-User impide usar una pestaña anterior con la siguiente identidad. X-Access-Context se valida de nuevo. Una escritura con X-Access-Revision obsoleto se deniega antes de mutar datos.
- La navegación se revalida al recuperar visibilidad, ante denegaciones y cada minuto. La señal de cambio de persona en almacenamiento del navegador retira la pestaña anterior.
- Borradores de preparación y dispositivo de carrito se particionan también por contexto. Se preservan las claves históricas del contexto general.

Flutter:
- La autorización activa deriva del contexto elegido. Cambiar de espacio no cambia contraseña ni rol. Al revocar el contexto se vuelve a uno todavía permitido.
- Los repositorios de materiales, recepción y protocolos se crean por identidad de sesión/contexto, reutilizando las cajas actuales. Sus claves conservan usuario y contexto. Las instancias anteriores quedan inhabilitadas para enviar.
- Los borradores cifrados de POS, captura y comercial y la cola del ciclo de evento están separados. No se cambia la cantidad, precio, UUID ni autor para reutilizar un borrador en otro contexto.
- Antes de sincronizar se refrescan los accesos. El servidor vuelve a validar cada operación; un rechazo conserva el conflicto/bloqueo y no se transforma en éxito offline.
- Los interceptores descartan peticiones/respuestas de una identidad/contexto anterior, incluso si el cambio ocurre mientras se obtiene el token. Una respuesta tardía no cierra la sesión siguiente.
- El token pasa de preferencias/Hive a almacenamiento protegido. La copia anterior solo se retira tras verificar la persistencia protegida. Las operaciones de credenciales se serializan con el borrado de sesión. No hay retorno silencioso a almacenamiento sin protección.

La selección móvil comienza de nuevo en un contexto permitido al restaurar sesión; no se hereda la empresa o sucursal de otra persona. Los datos que ya se limpiaban al cerrar sesión conservan esa política. Las capturas pendientes no se reasignan a otra identidad.

## Verificación

Los resultados finales, comandos, archivos y limitaciones están en [la bitácora](avance.md) y [la evidencia de fase 3](evidencia/fase-3-verificacion.json). Matriz: [matriz-fase-3.md](matriz-fase-3.md). Decisión: [ADR 0003](../adr/0003-contextos-de-navegacion-y-sesion.md).

Los fixtures y sesiones de navegador son ficticios y se ejecutan con SQLite desechable bajo /private/tmp, nunca con la conexión habitual. El APK de depuración es un artefacto local; no se instaló ni publicó.

## Operación y reversión

No hay migraciones, semillas nuevas, permisos nuevos ni banderas de activación de cuentas. Permanecen las dependencias/migraciones de fases 1/2 y la compatibilidad de fase 1. No se aplicaron a la base habitual durante esta fase.

Para una futura entrega: desplegar primero el contrato aditivo de servidor; actualizar la app después; verificar con identidad ficticia de dos funciones antes de clasificar cuentas reales. No retirar clientes instalados ni accesos compartidos hasta las fases 4/5/9.

La recuperación mantiene las concesiones y los movimientos. No copiar un borrador de otro contexto ni volver una cuenta migrada al modo legado. Si hay que volver a una app anterior, exigir nuevo inicio de sesión; no recrear el token en preferencias para darle compatibilidad. Conservar el almacenamiento cifrado y resolver operaciones ambiguas mediante sus UUID originales.

Pasos manuales: iniciar sesión con dos funciones; cambiar Vista general/Operación/Mis eventos; elegir un almacén/establecimiento autorizado; intentar otro identificador; entrar a la cuenta personal y probar ruta interna directa; retirar una función desde otra sesión; comprobar menú y bloqueo; cambiar de persona en el dispositivo y verificar que no aparezca el carrito previo.

## Límites

No se ejercitaron iOS ni dispositivos físicos. Chrome responsivo y pruebas Flutter no sustituyen la comprobación en un iPad real. El acceso al almacenamiento protegido requiere validación nativa antes de distribuir. No se verificaron SMTP/push externos ni restauración de negocio. Los escenarios globales previos con ocho fallos ajenos siguen documentados; esta fase reporta suites dirigidas y no declara toda la aplicación libre de fallos.

Las fases 4 y 5 deben completar la autorización de cada dominio por recurso, límites y separación de firmas. Las fases 6–8 completarán las relaciones comerciales y vistas nuevas. La fase 9 es la única que retira compatibilidad tras su aceptación. No se migraron personas reales ni se dedujeron funciones a partir de sus nombres.
