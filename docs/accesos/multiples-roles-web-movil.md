# Múltiples roles: panel, móvil y matriz de acceso

Verificación local: 22 de diciembre de 2026. Laravel 12 / PHP 8.5; Flutter 3.44.7 / Dart 3.12.2.

## Asignación desde el panel

En **Configuración → Usuarios y accesos → Editar accesos**, seleccionar varios roles y pulsar **Preparar roles seleccionados**. Cada ficha permite revisar ámbito, vigencia y límites. Es necesario indicar el motivo, generar la vista previa y confirmar el resultado. La vista previa no persiste concesiones. Agregar roles conserva los anteriores y evita duplicados globales vigentes y fichas repetidas.

Las fichas nuevas empiezan en ámbito **Global**, expresamente indicado en pantalla. Cambiarlo cuando el acceso corresponda solo a un almacén, punto de venta, evento o cuenta comercial. Para renovar una asignación o dar el mismo rol en otro ámbito, usar **Agregar otro rol**.

Las cuentas heredadas requieren revisar su cobertura y activar explícitamente las concesiones nuevas; prepararlas sin activar no modifica su autorización efectiva. No se migraron usuarios ni se ejecutaron seeders sobre bases habituales.

El apartado **¿A qué tiene acceso cada rol?** consulta los permisos concedibles del perfil almacenado (`grant_permissions`). Las plantillas y roles personalizados pueden diferir de esta matriz. Solo quienes tengan las facultades correspondientes pueden asignarlos; el servidor mantiene la validación y las facultades reservadas de Root.

## Resolución del acceso

Los roles no son mutuamente excluyentes. El servidor combina sus concesiones vigentes junto con permisos adicionales, aplicando ámbitos, límites, relaciones y denegaciones explícitas. Una denegación prevalece aunque varios roles concedan la facultad. El acceso a un almacén no concede acceso global. Revocar un rol conserva los otros y modifica la revisión del contrato.

La app conserva la lista completa `authorization.roles` y navega usando permisos/capacidades verificados, no el primer rol ni identificadores numéricos. Inicio y perfil muestran los roles recibidos. Las funciones adicionales siguen disponibles en **Más** cuando no caben en la navegación principal. Un cambio de ámbito retira todas las ramas anteriores del navegador antes de abrir módulos con otra partición; conserva los borradores e identificadores originales. Las API continúan autorizando cada operación y recurso.

## Matriz de perfiles canónicos

Base: `CanonicalRoles::definitions()`, resolución real de `AuthorizationService`, catálogo de navegación web y `AuthorizedNavigation` móvil. Supone plantilla canónica vigente, concesión global, cuenta activa, sin permisos adicionales, sin denegaciones y sin membresías adicionales. Los nombres entre paréntesis son claves canónicas, no IDs de base de datos.

| Rol | Facultades base del servidor / panel | Destinos móviles disponibles por defecto | Límites relevantes |
|---|---|---|---|
| Root (`root`) | Todo el catálogo, usuarios, roles, permisos y facultades técnicas reservadas | Todos los módulos móviles implementados | No crea pantallas móviles inexistentes ni elimina políticas sobre recursos |
| Administrador general (`general_admin`) | Administración y operación del catálogo salvo `platform.admin`, `system.setup`, `mobile.protocol.manage` | Mismos destinos operativos que Root | No concede las facultades reservadas |
| Coordinador de eventos (`event_coordinator`; nombre almacenado `operations_manager`) | Consulta de eventos, preparación, contratos y anticipos; facultades granulares de coordinación; clientes, personal y catálogos | Eventos, preparación/material, empleados, paquetes, productos, equipos | Sin nómina, utilidad, ajuste de inventario o aprobación de cancelaciones. Alta/edición heredada sigue requiriendo `events.manage`: la plantilla canónica no puede completar esos formularios |
| Encargado de almacén (`warehouse_manager`) | Inventario, captura y revisión, recepción, preparación, salidas/devoluciones, entradas, cantidades, pérdidas, transferencias, kits e identificadores; consulta de compras y catálogos | Eventos, material, inventario, captura inteligente, compras, productos, equipos | Solicita ajustes; no los aprueba. Sin precios, edición de catálogo, importación o pagos a técnicos |
| Técnico instalador (`technician`) | Eventos y equipos asignados; captura; recibir, registrar, corregir registros propios, reportar incidencias, devolver, adjuntar y cerrar operación | Mis eventos, material/mi equipo, mis ganancias, captura inteligente | Recursos asignados; sin inventario general, precios, administración o pago de nómina |
| Supervisor operativo (`operations_supervisor`) | Eventos asignados, supervisión, checklists, documentos e incidencias de cumplimiento | Mis eventos, material/supervisión, mis ganancias | Sin sustituir registros de técnico ni cantidades de almacén. Ganancias se limita a la identidad/empleado vinculado |
| Vendedor / Cajero (`cashier`) | Precios de consulta, ventas propias, turno propio, solicitud de descuentos/cancelación, clientes POS; cuentas POS propias y operaciones de consignación habilitadas | Punto de venta | Sin alteración excepcional de precios, captura de catálogo, corrección de ventas, inventario general ni acceso a todas las sucursales |
| Encargado de sucursal (`branch_manager`) | Inventario/captura, consulta de ventas, caja, turnos, descuentos autorizados, cuentas POS de sucursal, revisión/aprobación de consignaciones; personal/clientes/productos | POS/caja, ventas, inventario, captura inteligente, empleados, productos | No recibe `sales.record_own`: combinar con Cajero para venta propia. Se mantienen controles de sucursal y de cada acción |
| Finanzas (`finance_manager`) | Cuentas comerciales, compras, ventas y caja; reportes, costos/utilidades, conciliación y pagos; compensaciones/pagos a técnicos, auditoría y revisión financiera de consignaciones | Cuentas comerciales, compras, ventas, POS/caja, productos | Sin venta propia, preparación de almacén, asignación de permisos o reversión de pago a técnicos; no puede pagarse a sí mismo. Administración de pagos a técnicos y auditoría no tienen destino móvil |
| Cliente (`customer`; `website_customer`) | Sin permisos internos; solicitudes y recursos propios publicados por el portal | Perfil/cuenta personal; sin módulos internos por el rol solo | Requiere identidad y vínculo verificado de cliente. No presupone paridad del portal web en móvil |
| Distribuidor (`distributor`; `commercial_partner`) | Sin permisos internos; funciones de su cuenta comercial según membresía | Cuentas comerciales únicamente si tiene membresía autorizada | Relación activa, cuenta autorizada y banderas de recepción/reporte; el rol solo no crea membresía |
| Organizador (`event_organizer`) | Sin permisos internos; recursos externos a los que esté vinculado | Perfil/cuenta personal y destinos por vínculos adicionales | El rol solo no concede eventos internos ni implementa acuerdos/comisiones del organizador |

Permisos completos de las plantillas: `app/Services/Authorization/CanonicalRoles.php`. La matriz anterior describe módulos autorizados y restricciones comprobadas; no equivale a un ensayo manual completo de cada operación financiera o de inventario en ambos clientes.

### Compatibilidad y hallazgos

- `users.role_id` y `user_role` siguen admitidos para cuentas heredadas. No se eliminó esa compatibilidad. El contrato moderno usa todas las asignaciones válidas de `authorization_role_assignments`.
- Los roles legados o personalizados se revisan en el inspector del panel. `admin` legado puede ser más amplio que Administrador general; las plantillas antiguas de Cajero o Almacén también pueden tener facultades más amplias. No se sustituyen silenciosamente por la plantilla canónica.
- Mantenimiento (`maintenance_manager`) tiene consulta de equipos y mantenimiento; móvil ofrece el catálogo de equipos, no una pantalla específica de mantenimiento. Seguridad/cumplimiento (`compliance_manager`) tiene checklists, documentos/incidencias y auditoría; no existe destino móvil dedicado para ese conjunto. Esta comprobación es de catálogo/código, no ensayo operativo completo.
- Usuarios/roles, auditoría, solicitudes de ajuste y pagos administrativos a técnicos siguen siendo funciones del panel sin pantalla móvil equivalente. Configuración móvil contiene solo sus pantallas implementadas.
- El permiso granular `events.create` de Coordinación y los formularios que todavía exigen `events.manage` constituyen una limitación existente. No se concedió un permiso más amplio como atajo ni se alteraron reglas de negocio en esta entrega.

## Verificación de esta entrega

- PHP: **53 pruebas / 655 aserciones**, sin fallos. Incluye los doce perfiles con permisos positivos/negativos y módulos del contrato, ámbitos, denegaciones, revisión/guardado atómico, tres roles combinados y revocación independiente.
- JavaScript: **11 pruebas** del panel aprobadas, incluyendo selección múltiple, deduplicación, exclusión de roles reservados/inactivos, solo lectura y permisos del inspector.
- Chrome con sesión y CSRF reales sobre SQLite ficticio: dos cuentas con dos roles cada una, selección por casillas, vista previa sin escrituras, guardado, acceso combinado y rechazo de administración no autorizada. Diseño de escritorio/móvil y teclado aprobados. Evidencia temporal en `/private/tmp/psr-access-phase2-ui`.
- `npm run build`: aprobado; conserva el aviso de tamaño de bundle mayor a 500 kB.
- Flutter: **320 pruebas aprobadas, 5 omitidas**, incluida una combinación real de tres roles, etiquetas múltiples, conservación del contrato y cambio de ámbito con descarte de ramas anteriores sin alterar el borrador.
- `flutter analyze`: sin errores; **34 observaciones existentes** (8 warnings y 26 infos). No se presenta como ejecución sin avisos.
- Pint dirigido sobre archivos PHP modificados: aprobado. Sin migraciones, cambios de permisos base, nuevas dependencias, cambios de API, commits o despliegue. No se validó esta entrega en dispositivo físico ni se modificó producción.

Estándares aplicados: TejuinoLabs (seguridad/autorización en servidor, compatibilidad, ciclo de vida asíncrono, preservación de datos y pruebas de regresión); procedimientos `laravel-expert` y `flutter-expert`.
