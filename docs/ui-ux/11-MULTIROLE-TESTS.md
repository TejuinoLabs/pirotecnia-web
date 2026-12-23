# Pruebas multirrol

Ejecución local aislada: SQLite :memory:, PHP 8.5, PHPUnit existente. No se abrieron cuentas productivas. `NavigationContextTest` comprueba almacén+técnico, revocación, contexto personal de administrador, dos cuentas comerciales, permisos limitados y revisión obsoleta. `UnifiedPanelNavigationTest` comprueba módulos de evento y almacén en un único menú sin promover grants, además de aislamiento personal/comercial.

| Combinación solicitada | Cobertura de esta ejecución |
|---|---|
| Almacén + Técnico | HTTP: módulos combinados y revocación; flujo físico pendiente |
| Técnico + Cajero | HTTP menú y rutas sin duplicados; proceso completo pendiente |
| Almacén + Cajero | HTTP menú y rutas sin duplicados; proceso completo pendiente |
| Coordinador + Técnico | HTTP menú y rutas sin duplicados; proceso completo pendiente |
| Puesto + Cajero | HTTP menú y rutas sin duplicados; proceso completo pendiente |
| Administrador + Técnico | HTTP menú y rutas sin duplicados; proceso completo pendiente |
| Empleado + Cliente | HTTP: administrador con espacio personal; otras combinaciones pendientes |
| Cliente + Distribuidor | HTTP: espacios personal y comercial; tareas completas pendientes |
| Cliente + Organizador | HTTP menú y rutas sin duplicados; proceso completo pendiente |
| Almacén + Técnico + Cajero | HTTP menú y rutas sin duplicados; proceso completo pendiente |

La prueba PanelNavigationTest recorre enlaces por rol, comprueba unicidad href, grupos no vacíos, aliases y denegaciones. La suite `MultiroleNavigationTest` adicional ejecuta las diez combinaciones solicitadas: 10 tests, 126 assertions; comprueba enlaces GET, unicidad de menú y denegación explícita users.view. Empleado se representa por technician para su contexto laboral. Esto no sustituye la prueba de transacciones de las diez combinaciones completas. Node cubre foco circular con summary de cambiar cuenta e indicador activo fuera del menú. Resultado agregado comunicado en registro general.
