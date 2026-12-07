# Navegación general implementada

```mermaid
flowchart LR
  Panel --> POS[Punto de venta autorizado]
  Panel --> General
  General --> Resumen[Resumen general]
  General --> Modulos[Mis módulos]
  Panel --> Comercial
  Comercial --> Ventas
  Comercial --> Cuentas[Distribuidores y puestos: cuentas, consignaciones y abonos]
  Panel --> Eventos
  Eventos --> Listado[Listado de eventos]
  Eventos --> Paquetes
  Eventos --> Entregas[Entregas y recepciones]
  Panel --> Inventario
  Inventario --> Stock[Existencias y Movimientos]
  Inventario --> Compras
  Inventario --> Necesidades[Necesidades y Traslados]
  Inventario --> Ajustes[Solicitudes de ajuste]
  Inventario --> Captura[Inventario inteligente: activos físicos]
  Inventario --> Equipo[Equipos de catálogo]
  Panel --> Catalogo[Catálogo]
  Catalogo --> Productos[Productos: etiquetas en selección masiva]
  Catalogo --> Precios[Presentaciones y precios]
  Catalogo --> Familias
  Catalogo --> Terminos[Términos de búsqueda]
  Catalogo --> CSV[Importar y exportar]
  Panel --> Personal
  Personal --> Empleados
  Panel --> Administracion[Administración]
  Administracion --> Usuarios[Usuarios y permisos]
  Administracion --> Auditoria[Auditoría]
  Administracion --> Configuracion[Configuración]
  Configuracion --> Apoyo[General · Comercial · Catálogo · Inventario · Eventos · Personal]
```

Cada hoja depende de permisos efectivos; los grupos sin hojas se ocultan. Los nodos de funciones integradas representan una única pantalla existente. No representan módulos nuevos.
