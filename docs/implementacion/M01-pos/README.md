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

## Distribución del catálogo — POS-23/24, ACC-07

Implementado en web y EN_VALIDACION: encabezado compacto; contexto de punto/tipo en una fila; temporada/responsable/abonos en Opciones; filtros a demanda; catálogo y carrito 70/30 en horizontal amplia y barra inferior en vertical; tarjetas sin áreas vacías de fotografía y cuatro densidades persistidas. El cálculo de columnas usa el ancho real y el tamaño de texto, sin alterar los servicios ni la venta.

- [Diseño, componentes, diagramas y aceptación](tareas/POS-23-distribucion-catalogo.md)
- [Mediciones y pruebas](../evidencia/M01-M04-distribucion-pos.json)
- [Comparativas antes/después](../evidencia/POS-distribucion/README.md)

Mantener las metas de espacio como objetivos de la vista normal; errores, controles obligatorios y texto accesible tienen prioridad. Pendiente validación humana y dispositivos físicos.
