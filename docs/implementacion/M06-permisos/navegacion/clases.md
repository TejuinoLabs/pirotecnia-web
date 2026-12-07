# Clases y componentes reales

```mermaid
classDiagram
  class AuthorizationService {
    effective(User) array
    modules(User, permissions) array
    authorize(User, permission)
  }
  class PanelNavigation {
    build(User, Request) array
  }
  class SettingsController {
    indexSettings(Request)
  }
  class PanelNavigationConfig {
    groups
    settings
  }
  class AdminlteBlade {
    sidebar
    header
    main
  }
  class NavigationDirectoryBlade {
    groups
  }
  class PanelNavigationAlpine {
    mode
    groups
    accessible
    mobile
    toggleGroup(id)
    toggleMenu()
    syncActive()
    keyboard(event)
    close()
  }
  class LocalStorage {
    perUserPreferences
  }
  PanelNavigation --> AuthorizationService : reutiliza facultades
  PanelNavigation --> PanelNavigationConfig : proyecta presentación
  SettingsController --> PanelNavigation
  AdminlteBlade --> PanelNavigation
  AdminlteBlade --> PanelNavigationAlpine
  NavigationDirectoryBlade --> PanelNavigation : recibe grupos
  PanelNavigationAlpine --> LocalStorage : preferencias sin permisos
```

`PanelNavigationConfig`, `AdminlteBlade`, `NavigationDirectoryBlade` y `PanelNavigationAlpine` nombran artefactos declarativos/Blade/JavaScript; no son modelos Eloquent ni tablas nuevas. La frontera de autorización y los servicios de cada módulo permanecen intactos.
