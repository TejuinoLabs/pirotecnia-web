# Matriz de permisos por rol

> Para la verificación actual de múltiples roles, módulos web/móvil y ampliaciones posteriores de Caja, Sucursal y Finanzas, consultar [Múltiples roles: panel, móvil y matriz de acceso](multiples-roles-web-movil.md). El resto de este documento conserva el informe de aquella entrega.

## Alcance de esta revisión

Solicitud: implementar los permisos de cada rol del documento maestro. Se hizo explícita la definición de los doce perfiles en `CanonicalRoles::definitions()` sin heredar accidentalmente cambios de los perfiles legados de `PermissionCatalog::profiles()`. Root conserva el catálogo completo y administrador general lo recibe sin `platform.admin`, `system.setup` ni `mobile.protocol.manage`.

Esta entrega configura los perfiles sobre las capacidades que existen en el sistema. No declara terminadas las fases 5–8 ni transforma todas las rutas heredadas en políticas granulares. En particular, `events.create` queda definido para coordinación, pero los formularios heredados de alta todavía exigen `events.manage`; se requiere adaptar ese flujo con sus restricciones de precios y nómina antes de presentarlo como aceptación completa de coordinación. No se concedió `events.manage` como atajo. Los turnos, límites de descuentos, sucursales y las ampliaciones del portal/organizador continúan en sus fases correspondientes.

## Perfiles internos

Los permisos indicados son los permisos base del catálogo. La compatibilidad de preparación expande sus acciones granulares y las denegaciones explícitas prevalecen. Una asignación por evento/almacén/sucursal no se convierte en autorización global. Verificación por rol en `CanonicalRolePermissionsTest`.

### Root (`root`)

Todo el catálogo de permisos actual.

### Administrador general (`general_admin`)

Todo el catálogo salvo las tres facultades técnicas reservadas indicadas arriba. No puede otorgar Root ni delegar facultades superiores a las propias.

### Coordinador de eventos (`event_coordinator`)

`events.view`, `events.create`, `events.assign_staff`, `events.reschedule`, `events.package.update`, `events.cancel.request`, `events.contract.view`, `events.contract.update`, `events.advance.record`, `events.preparation.view`, `events.preparation.extras`, `customers.view`, `customers.manage`, `employees.view`, `packages.view`, `products.view`, `equipment.view`, `checklists.view`.

### Encargado de almacén (`warehouse_manager`)

`inventory.view`, `inventory.capture`, `inventory.capture.review`, `inventory.capture.receive`, `inventory.dispatch`, `inventory.return`, `inventory.departure.issue`, `inventory.departure.revoke`, `events.prepare`, `events.view`, `products.view`, `equipment.view`, `purchases.view`, `purchases.receive`, `inventory.adjustments.request`, `inventory.entries.record`, `inventory.quantities.change`, `inventory.loss.record`, `inventory.transfers.manage`, `inventory.kits.manage`, `inventory.identities.manage`.

### Técnico instalador (`technician`)

`events.view_assigned`, `equipment.view_assigned`, `inventory.capture`, `mobile.receive`, `mobile.record`, `mobile.correct_own`, `mobile.incident`, `mobile.return`, `mobile.attach`, `mobile.close`.

### Supervisor operativo (`operations_supervisor`)

`checklists.view`, `events.view_assigned`, `events.supervise`, `compliance.documents.view`, `compliance.incidents.review`.

### Vendedor / Cajero (`cashier`)

`prices.view`, `sales.view_own`, `sales.record_own`, `sales.cancel.request`.

### Encargado de sucursal (`branch_manager`)

`inventory.view`, `inventory.capture`, `inventory.capture.review`, `inventory.capture.receive`, `sales.view`, `customers.view`, `employees.view`, `products.view`, `prices.view`.

### Finanzas (`finance_manager`)

`commercial.view_all`, `commercial.report`, `commercial.finance`, `purchases.view`, `purchases.create`, `customers.view`, `finance.dashboard.view`, `finance.reports.view`, `audit.view`, `sales.view`, `events.contract.view`, `events.profit.view`, `events.advance.record`, `technicians.view`, `technicians.configure`, `technicians.reconcile`, `technicians.pay`.

## Perfiles externos: capacidades condicionadas por relación

Estos tres roles **no reciben permisos internos**. No se les asigna `commercial.report`, `commercial.view_all` o `events.view`: esas claves corresponden al personal y podrían eludir las restricciones por miembro o exponer eventos ajenos.

| Rol | Acceso existente | Condición que lo autoriza | Funciones adicionales del maestro |
|---|---|---|---|
| Cliente (`website_customer`) | Solicitudes propias, pedidos/historial vinculado y documentos publicados | Identidad autenticada, verificación y `website_customer_links`; proyecciones `WebsiteCustomerRead` | Completar fase 6 |
| Distribuidor (`commercial_partner`) | Cuenta comercial propia, recepción y reporte habilitados, estado de cuenta | `commercial_members` activa, cuenta autorizada y banderas `can_receive`/`can_report`; `CommercialAccess` | Completar fase 7 |
| Organizador (`event_organizer`) | Capacidades actuales del cliente o cuenta a los que esté vinculado | El rol por sí solo no crea vínculo ni da acceso a eventos internos | Acuerdos, comisiones y relaciones específicas de fase 8A pendientes |

No se crearon permisos ficticios sin una política que los aplique. Tipo de cliente/precio, rol y membresía comercial siguen siendo relaciones distintas. Las pruebas del portal y comercial se incluyeron en la regresión; asignar un perfil externo sin vínculos no concede acceso administrativo ni a pagos de técnicos.

## Controles funcionales corregidos

- `sales.discounts.authorize`: autoriza descuentos/bonificaciones en `PosDiscountService`; sustituye la comparación de nombre Root/Admin.
- `sales.correct`: controla la corrección de venta confirmada además de exigir `sales.manage` y `sales.view`.
- `sales.locations.all`: controla la consulta de todos los puntos de venta en caja y borradores; los demás usuarios conservan sus ubicaciones autorizadas. No sustituye la implementación completa de asignaciones POS de fase 5.
- Finanzas recibe las facultades existentes de consulta, configuración de compensaciones, conciliación y registro de pago a técnicos. No recibe reversión por defecto. `EarningsService::pay` impide pagar al empleado vinculado a la misma identidad, incluso si tiene otro rol.
- Almacén recibe las operaciones granulares existentes para entradas, cantidades, pérdidas, transferencias, kits e identificadores en sus ámbitos. Importación y aprobación de ajustes requieren una concesión adicional.
- Cajero no recibe corrección, descuentos excepcionales, alteración de precios, alta de catálogo ni inventario. Encargado de sucursal necesita además cajero para vender. Supervisor no puede sustituir cantidades de almacén o registros del técnico.

## Actualización de instalaciones existentes

```sh
php artisan db:seed --class=RolePermissionsSeeder
```

El seeder invoca `MissingRolesSeeder` para completar las definiciones ausentes. Después compara los permisos almacenados con huellas de las plantillas previas conocidas y agrega los faltantes **solo a plantillas reconocidas y activas**. Los perfiles personalizados/no configurados se conservan y se reportan para revisión. Si un rol tiene más permisos que la nueva definición no se le borran: la compatibilidad heredada se conserva y la resolución de concesiones por ámbito continúa aplicando el techo canónico.

No cambia usuarios, contraseñas, asignaciones, ámbitos, denegaciones, fechas de vigencia ni activación de autorización v2. Sí puede ampliar las facultades efectivas de quienes ya tengan una plantilla original actualizada; por eso es una ejecución explícita y no se añadió al seeder general ni se ejecutó en bases habituales/producción. El operador debe conservar la salida y revisar las personalizaciones mediante Usuarios y accesos; no hay modo force que las sobrescriba.

`MissingRolesSeeder` mantiene su comportamiento anterior: crear ausentes y conservar existentes. `RolePermissionsSeeder` permite completar las plantillas originales sin vaciar ni reconstruir tablas de permisos. Repetirlo es idempotente. Requiere las migraciones de autorización ya aplicadas; no las ejecuta.

## Verificación y límites

- Suite final dirigida: **42 pruebas, 496 aserciones, cero fallos**, incluyendo las doce matrices, denegaciones, ámbitos, actualización de plantillas, preservación de personalizaciones y pago/reintento a otro empleado sin duplicados.
- Regresión amplia de autorización, técnicos, comercial y clientes: **352 pruebas, 4029 aserciones, cuatro fallos** en clasificación de productos (`PosCameraScannerTest`: uno; `ProductIdentificationTest`: tres), coincidentes con los históricos documentados antes de esta entrega. No se presentan como solucionados. Esa corrida precedió la adición final de operaciones granulares de almacén/compra de finanzas, verificada después en la suite dirigida.
- Pint aprobado en los archivos nuevos/modificados dirigidos; sintaxis PHP comprobada en los dos servicios que ya contenían cambios previos y `git diff --check` sin errores.
- SQLite aislado en memoria, almacenamiento/caché/sesión de prueba. Sin ensayo MySQL, builds Flutter/Vite, cambios de esquema, producción o commits. La autorización se resuelve en Laravel y el contrato móvil sigue siendo aditivo.

Estándares aplicados: TejuinoLabs, cambios incrementales/compatibilidad, autorización en servidor, separación de responsabilidades, idempotencia y pruebas aisladas; skill `laravel-expert`. Los demás cambios locales del usuario se conservaron.
