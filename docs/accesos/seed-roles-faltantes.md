# Completar roles faltantes

Para actualizar además los permisos de plantillas originales existentes, usa `php artisan db:seed --class=RolePermissionsSeeder`. Consulta la [matriz de permisos y reglas de conservación](matriz-permisos-roles.md). El comando de abajo sigue limitado a crear ausentes.

Ejecutar únicamente el seeder dedicado, en el entorno previsto y con las migraciones de autorización ya aplicadas:

```sh
php artisan db:seed --class=MissingRolesSeeder
```

`MissingRolesSeeder` verifica el esquema antes de escribir y reutiliza `ScopedAuthorizationSeeder` y `CanonicalRoles::definitions()`, sin otro catálogo. Completa los doce roles lógicos: Root, administrador general, coordinador de eventos, encargado de almacén, técnico, supervisor operativo, cajero, encargado de sucursal, finanzas, cliente, distribuidor y organizador de eventos.

Conserva los identificadores equivalentes (`operations_manager`, `website_customer`, `commercial_partner`), roles personalizados, permisos existentes y perfiles desactivados. Solo los roles nuevos reciben los permisos iniciales del catálogo. Etiquetar un equivalente existente con `canonical_key` no sustituye sus permisos. El administrador legado no se convierte automáticamente en administrador general.

No crea usuarios ni asignaciones, no activa autorización por ámbitos en cuentas existentes, no modifica tarifas ni ejecuta otros seeders de demostración. Se puede repetir. Muestra cuántos roles fueron creados. Si faltan tablas o columnas necesarias, falla antes de escribir e indica revisar `php artisan migrate:status`; no ejecuta migraciones automáticamente.

Validación: `MissingRolesSeederTest` y `ScopedAuthorizationTest`, con SQLite en memoria. Cubren catálogo completo, equivalencias, repetición, conservación de usuarios/permisos/asignaciones y rechazo de esquema incompleto. No constituye ensayo sobre MySQL ni se ejecutó sobre la base habitual o producción. Se aplicaron los estándares TejuinoLabs de cambios incrementales, idempotencia y pruebas de autorización aisladas.
