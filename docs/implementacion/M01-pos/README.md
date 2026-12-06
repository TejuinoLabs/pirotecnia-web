# Punto de venta

Estado: **PARCIAL**, 2026-12-06; núcleo implementado en web/Flutter y en validación. Sin despliegue a producción.

Implementados carrito recuperable, tipos/precios reales, alta rápida, confirmación física, cliente opcional y maestro, corrección de contacto de venta confirmada y reimpresión PDF. Modalidad y descuentos generales, reparto por importes, efectivo/transferencia, cuenta anual del responsable, abonos recuperables y cierre autorizado.

- [Cierre general, reglas actuales, diagramas y límites](tareas/POS-08-cierre-general.md)
- [Carrito persistente](tareas/POS-03-carrito-persistente.md)
- [Precios por tipo](tareas/POS-05-precios-por-tipo.md)
- [Confirmación física](tareas/POS-06-confirmacion-fisica.md)
- [Alta rápida](tareas/POS-04-alta-rapida.md)
- [Matriz administrativa M02](../M02-catalogo/tareas-CAT-02-matriz.md)
- [Evidencia actual](../evidencia/M01-M02-validacion.json)

430 pruebas Laravel, 219 Flutter y 25 Node aprobadas; Chrome móvil simulado POS 146 aserciones y matriz 6. Análisis Flutter del alcance sin incidencias; global con 34 avisos previos. Migraciones locales con respaldos verificados, sin nuevas operaciones de negocio. Pendientes: hardware/canales físicos, empaques abiertos y procedimientos especiales de mercancía regulada. Los diagramas consolidados anteriores representan el incremento de contado; el documento de cierre general contiene el flujo vigente.

Actualización: temporada actual automática, sin selector en POS. Se elige responsable únicamente si hay varias cuentas. La columna faltante de precios ya está presente y el controlador carga los cinco tipos reales en MySQL local. Ver [evidencia de automatización](../evidencia/M01-temporada-automatica.json).
