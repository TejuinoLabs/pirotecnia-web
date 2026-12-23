# Matriz de navegación y sesión — Fase 3

Complementa la [matriz de fase 2](matriz-fase-2.md). Roles y permisos de negocio se conservan; elegir un espacio no concede otro rol.

| Acción / superficie | Rol o facultad | Ámbito y condición | Datos sensibles | Prueba positiva | Prueba denegada |
|---|---|---|---|---|---|
| Perfil de autorización | Identidad activa | Solo autenticado; sin usuario objetivo enviado por cliente | Concesiones propias, sin tokens | Contrato aditivo compatible | ID de propietario anterior no coincide |
| Vista general / Operación / Mis eventos / Ventas | Unión de módulos implementados | Permisos efectivos; una sola sesión | Sin datos de negocio en el menú | Hermano ficticio almacén+técnico | Retirar almacén conserva técnico y deniega inventario |
| Selector de almacén | inventory.view y alcance existente | Intersección con almacenes ya permitidos | Existencias y movimientos | Scope seleccionado y consulta local | Otra ubicación explícita rechazada |
| Selector de caja/sucursal | Facultad de venta ya vigente | Establecimientos autorizados por caja | Carrito, cliente, cobro | Sucursal seleccionada precargada | ID de otra ubicación rechazado |
| Capacidades acotadas | Concesión vigente | Rol/permiso, recurso y límites de una concesión | Límites propios | Capacidades presentes sin hacerlas globales | Dos límites no se suman; no habilitan superficie plana |
| Mi cuenta personal | Identidad activa | Exclusivamente perfil/portal actual | Sin avisos, costos ni datos internos | Cambia y vuelve sin otra contraseña | Admin en modo personal no abre settings |
| Cambiar empresa | Membresía comercial activa propia | Cuenta elegida; no poderes internos de staff | Estado de cuenta/miembros ajenos | Consulta acotada sin can_manage | Empresa B por ID desde A; alta administrativa; membresía revocada |
| Escritura pendiente | Permiso vigente del dominio | Propietario, contexto y revisión actuales | Operación original | Misma identidad y contexto | Revisión anterior: rechazo antes de mutación |
| Recuperar cola | Sesión vigente y permisos revalidados | Usuario+contexto; payload y UUID originales | Evidencias y capturas | Regresa a su partición | Otra persona/contexto no ve ni transmite esa cola |
| Recuperar carrito cifrado | Operador original | Usuario+contexto+dispositivo | Productos/cliente/cobro pendiente | Su propio borrador persiste | Segundo usuario y otro contexto lo leen vacío |
| Cambiar sesión con petición en vuelo | Sesión original de la petición | Identidad y contexto capturados | Respuesta privada/token | Nuevo refresco independiente | Respuesta anterior no sobrescribe la nueva sesión |
| Guardar credencial | TokenProvider existente | Almacenamiento protegido comprobado | Token excluido de API/logs/evidencias | Migra y elimina copia anterior | Logout serializado elimina ambas copias |

Las capacidades son pistas de navegación. Las policies/servicios del servidor siguen decidiendo acciones y objetos; esta matriz no certifica por anticipado las fases de eventos, POS, clientes ni consolidación.
