# Panel interno unificado

## Alcance aprobado

El usuario rechazó la separación por espacios técnicos y aprobó un panel interno con las funciones autorizadas de todos sus roles. Almacenes y sucursales se seleccionan dentro del módulo; los eventos se abren desde sus listas. Las experiencias de cliente y empresa aparecen únicamente cuando existe la relación correspondiente. Este ajuste posterior a fase 4 sustituye su presentación de espacios, conserva sus controles de autorización y no implementa fase 5.

## Definición y reutilización

- `NavigationContext.php` conserva la construcción de contextos autorizados y agrupa los módulos internos bajo la clave existente `global`, ahora denominada **Panel interno**. Los permisos por evento/almacén conservan sus ámbitos y límites; no se convierten en permisos globales.
- `AuthorizationService.php` añade `workspaces` al contrato: destinos internos, cliente y empresas propias activas. `contexts` y `spaces` continúan disponibles por compatibilidad. `contextual_permissions` contiene pistas de navegación de concesiones completas por evento/almacén; la API sigue autorizando cada recurso.
- La cuenta de cliente requiere registro público, vínculo de cliente o rol de cliente existente. Las cuentas comerciales requieren membresía y cuenta activas. Ser empleado no crea una cuenta de cliente.
- `PanelNavigation.php`, `config/panel-navigation.php` y las vistas `panel/authorization/workspace` / `templates/adminlte` definen menú, inicio, cambio de cuenta y filtro local web.
- Flutter reutiliza `AuthorizationData`, `AuthorizedNavigation`, `AppDataManager` y el router existentes. `workspace_screen.dart` muestra las funciones; `module_scope_selector.dart` concentra el filtro opcional.

## Filtros y continuidad

Preparación/operación ofrece filtro de almacén cuando hay varias opciones autorizadas. Los selectores nativos de inventario y POS continúan siendo la selección principal de ubicación. Los contextos heredados pueden retirarse desde el módulo, conservando la unión de funciones del panel. El destino de retorno web se valida como ruta interna antes de modificar la sesión.

Las claves de caché, borradores y outbox mantienen usuario, contexto y UUID originales. No se migran pendientes de un almacén a `global`. En Flutter se espera a que termine de desmontarse la ruta anterior antes de cambiar la partición; luego se revalida identidad, revisión y autorización antes de regresar. El POS bloquea ese cambio si hay una operación o carrito en curso. Los servidores anteriores sin `workspaces` conservan una derivación compatible de destinos reales.

## Verificación local de este ajuste

- Laravel: **300 pruebas, 3770 aserciones, cero fallos**, sobre autorización, administración, móvil, preparación/salidas/hoja técnica, comercial y clientes; SQLite en memoria, sesión/caché array y storage temporal.
- Flutter: **160 pruebas aprobadas** de autorización, menús, acceso a eventos, outbox, materiales, recibos, progreso y POS. Incluye tres pruebas nuevas de unión sin ampliar permisos, panel único y desmontaje previo al cambio de contexto con UUID preservado.
- Chrome con sesiones reales contra fixture SQLite aislado: dos roles en un panel, revocación con acceso directo denegado, filtro local, continuidad de clave pendiente y anchos 1440/768/390 sin desbordamiento horizontal.
- JavaScript: **10 pruebas aprobadas** de contexto, panel de autorización y formato de preparación.
- Pint: siete archivos aprobados. Analizador Flutter dirigido: sin incidencias. Vite y APK Android debug compilados. `git diff --check` aprobado en ambos repositorios.

Evidencia: [resumen verificable](evidencia/panel-interno-unificado-verificacion.json), [escritorio](evidencia/panel-unificado-escritorio.png), [tableta](evidencia/panel-unificado-ipad.png), [móvil](evidencia/panel-unificado-movil.png).

Se aplicaron los estándares TejuinoLabs de principios, flujo de trabajo, seguridad, Laravel UI/pruebas y datos/seguridad, Flutter UI/pruebas y datos/concurrencia; procedimientos `laravel-expert` y `flutter-expert`. Sin dependencias, migraciones nuevas, cambios en bases habituales, commits ni publicación. Los cambios locales anteriores se conservaron. No se ejecutó la totalidad de ambas suites ni se certificaron dispositivos físicos, iOS o accesibilidad integral; no se presentan fallos históricos de otras suites como resueltos. Vite conserva aviso por tamaño de bundles y Android avisos de herramientas existentes.
