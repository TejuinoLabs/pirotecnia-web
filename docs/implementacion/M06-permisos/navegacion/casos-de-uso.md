# Casos de uso

```mermaid
flowchart LR
  Usuario[Usuario autenticado] --> Abrir([Acceder a un módulo autorizado])
  Usuario --> POS([Abrir POS con acceso prioritario])
  Usuario --> Grupos([Abrir o cerrar grupos])
  Usuario --> Modo([Cambiar modo y tamaño de controles])
  Usuario --> Teclado([Navegar con teclado y consultar tooltip])
  Movil[Usuario en móvil] --> Panel([Abrir y cerrar panel; recuperar foco])
  Administrador[Usuario con settings.manage] --> Config([Consultar parámetros por responsabilidad])
  Miembro[Miembro comercial activo] --> Cuenta([Acceder a Comercial con ámbito existente])
  Abrir --> Autorizar([Verificar permisos en servidor])
  POS --> Autorizar
  Config --> Autorizar
  Cuenta --> Autorizar
  Modo --> Persistir([Conservar preferencias del usuario])
  Grupos --> Persistir
```

Los actores describen capacidades; no asignan roles nuevos. Consultas directas continúan pasando por la autorización del servidor aunque no haya un enlace visible.
