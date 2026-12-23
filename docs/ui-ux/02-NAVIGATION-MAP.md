# Mapa de navegación web

Inventario estático: `config/panel-navigation.php`, `config/authorization.php`, `PanelNavigation` y `NavigationContext`. Proyección por permisos efectivos; el middleware conserva la autorización. No se deducen permisos del nombre del rol.

| Grupo | Destinos configurados (filtrados por usuario) |
|---|---|
| General | Resumen, Inicio |
| Directo | Punto de venta |
| Comercial | Promociones, Clientes, Ventas, Distribuidores y puestos |
| Eventos | Listado, Solicitudes del sitio, Paquetes, Salidas y mi equipo, Preparación |
| Inventario | Existencias, Kardex, Compras, Necesidades, Transferencias, Ajustes, Captura, Kits, Equipos |
| Catálogo | Productos, Presentaciones y precios, Familias, Términos, Etiquetas, Importar/exportar |
| Personal | Pagos a técnicos, Empleados |
| Administración | Usuarios y accesos, Auditoría, Configuración |

Configuración ofrece seis grupos auxiliares; las categorías heredadas están bajo divulgación progresiva. Las rutas antiguas de catálogo se reconocen como aliases. Familias, términos y transferencias comparten ruta con query específica.

```mermaid
flowchart LR
  Login[Acceso] --> Workspace[Inicio /workspace]
  Workspace --> POS[Punto de venta /cashier]
  Workspace --> Events[Eventos /panel/events]
  Events --> Preparation[Preparación]
  Workspace --> Inventory[Inventario]
  Workspace --> Accounts[Distribuidores y puestos /commercial]
  Workspace --> Personal[Mi cuenta de cliente]
  Workspace --> Settings[Configuración]
  Settings --> Catalog[Opciones de catálogo]
```

Las flechas representan entradas configuradas, no una ejecución completa del proceso. El menú común permite cambiar de módulo; al abrir el menú móvil el contenido queda inert y Escape/cerrar devuelven foco al activador.

Hallazgos corregidos: WEB-NAV-01 indicador activo obsoleto tras URL ajena al menú; WEB-NAV-02 disclosure Cambiar cuenta excluido de navegación de teclado; WEB-NAV-03 páginas sin título de documento ni salto al contenido; WEB-NAV-04 buscador móvil sin nombre accesible. Fuente: `resources/js/panel-navigation.js` y `templates/adminlte.blade.php`.

La prueba HTTP recorre los destinos de menú para cada rol predeterminado. No demuestra que todo formulario interno tenga salida, preserve borrador o conserve filtros. Ese barrido por subpantalla permanece pendiente y no debe marcarse completado.

## Evidencia en ejecución

Chrome headless local, fixture sintética `seed-website-platform.php`: seis destinos `/workspace`, `/settings`, `/panel/events`, `/inventory` (redirige a `/panel/inventories`), `/cashier`, `/commercial`, a 390, 820 y 1440px. 18 renderizados: título contextual, main, una selección de módulo y cero overflow horizontal. Cero excepciones Runtime. Capturas seleccionadas y reporte en `evidence/after/shell/`. Se enfocó el enlace de salto y su activación DOM trasladó foco a main-content. Enter físico/lector de pantalla queda pendiente: la simulación CDP Enter no activó el enlace.

WEB-NAV-05: revisión visual 390px confirmó buscador comprimido y botón submit 32px. Se eliminó lupa redundante, se ocultó avatar decorativo móvil, se acortó placeholder manteniendo aria-label específico y submit creció a 44px. Comparación en `evidence/before/shell/390-settings-header.png` y `evidence/after/shell/390-settings.png`. La captura antes corresponde al encabezado previo a este ajuste, después de los otros cambios del shell.

La primera ejecución final completó las 18 comprobaciones y la activación DOM; el proceso terminó con ENOTEMPTY al limpiar perfil temporal Chrome. Script permanente incorpora reintentos de limpieza; no se contabiliza ese error de infraestructura como fallo de interfaz.

Reejecución final del script permanente: exit0, 18 renderizados y activación DOM correctos, errors: []. La limpieza con reintentos concluyó correctamente.
