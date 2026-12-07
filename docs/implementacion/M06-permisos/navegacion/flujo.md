# Flujo de navegación

```mermaid
flowchart TD
  Inicio[Solicitud autenticada] --> Vigencia[Autorización existente verifica cuenta]
  Vigencia --> Permisos[Resolver permisos efectivos y módulos con membresías]
  Permisos --> Proyeccion[Filtrar definiciones y rutas existentes]
  Proyeccion --> Grupos[Omitir grupos vacíos]
  Grupos --> Activo[Elegir ruta o consulta más específica]
  Activo --> Render[Renderizar una lista accesible]
  Render --> Preferencias[Leer preferencias del usuario y abrir grupo actual]
  Preferencias --> Ancho{Ancho de pantalla}
  Ancho -->|Escritorio| Modo[Expandido, compacto u oculto]
  Ancho -->|Móvil| Drawer[Panel cerrado; abrir con foco y fondo inerte]
  Modo --> Accion{Acción}
  Drawer --> Accion
  Accion -->|Cambiar grupo o tamaño| Persistir[Guardar preferencia local]
  Persistir --> Accion
  Accion -->|Navegar| Servidor[Middleware, ámbito y servicio autorizan la operación]
  Servidor -->|Permitido| Inicio
  Servidor -->|Denegado| Error[403; visibilidad no sustituye autorización]
  Accion -->|Escape, cerrar u overlay móvil| Cerrar[Cerrar panel y devolver foco]
```
