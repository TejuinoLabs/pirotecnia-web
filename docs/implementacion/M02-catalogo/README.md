# Catálogo y matriz de precios

Estado: **PARCIAL**, 2026-12-06. Matriz administrativa web/Flutter implementada en validación: tipo/presentación reales, edición individual y por lote, precios faltantes, altas rápidas e importación CSV de precios con previsualización, UUID y protección de cambios concurrentes. Conserva identidades e instantáneas históricas.

- [CAT-02/07: contrato, diagramas, pruebas y pendientes](tareas-CAT-02-matriz.md)
- [Precios del POS](../M01-pos/tareas/POS-05-precios-por-tipo.md)
- [Evidencia actual](../evidencia/M01-M02-validacion.json)

El resto del catálogo, remediación ambigua y equivalencias abiertas conserva los pendientes del plan. Sin despliegue ni corrección de datos productivos.

## Autoría de productos

Implementado en web: **Nuevo artículo** abre el wizard; **Editar** abre la página de ocho secciones. Ambos comparten componentes, catálogos y servicios. Se conservan borradores incompletos, cambios por sección y protección ante conflictos, además de fotografías e historial. El POS mantiene su alta compacta separada.

- [CAT-09–15: documentación funcional/técnica, auditoría y diagramas](tareas/CAT-09-autoria-productos.md)
- [Evidencia de autoría](../evidencia/M02-autoria-productos.json)

El módulo global continúa PARCIAL por equivalencias, remediaciones ambiguas y validaciones operativas pendientes. La migración local de autoría es aditiva y conserva los productos existentes; no se ha desplegado a producción.

## Tabla administrativa

Implementada la tabla compacta con identidad unificada, selección inicial, columnas configurables, tres densidades, filtros/orden/paginación en servidor y accesos a la ficha. Los lotes autorizados conservan auditoría y controles de dominio; las salidas de selección no crean referencias ni modifican el catálogo importado.

- [CAT-16–21: documentación funcional/técnica, auditoría, diagramas y aceptación](tareas/CAT-16-tabla-administrativa.md)
- [Evidencia de tabla administrativa](../evidencia/M02-tabla-administrativa.json)

Estado EN_VALIDACION; sin migraciones ni despliegue a producción. Preferencias por usuario en el mismo navegador y etiquetas Code 39 sujetas a códigos compatibles y verificación física.

## Matriz editable compartida (CAT-22–25)

La sección de precios y la matriz general presentan tipos reales por filas y presentaciones por columnas; en teléfono comparten la captura mediante selector de presentación. [Interacción, auditoría, arquitectura, diagramas, aceptación y pruebas](tareas/CAT-22-matriz-editable.md). Estado EN_VALIDACION, sin migraciones ni cambios de tipos o importes históricos.

## Familias, términos y transferencias

El catálogo separa Productos, Familias, Términos de búsqueda e Importar y exportar. Conserva el estado de Productos y sustituye el modal general por tablas paginadas y un formulario bajo demanda. Los términos revisados/descartados se conservan con auditoría; escribir en buscadores ya no genera fragmentos automáticamente. [CAT-26–31: funcionalidad, auditoría, contratos, diagramas y aceptación](tareas/CAT-26-administracion-catalogo.md). Estado EN_VALIDACION; migración aditiva local respaldada, sin despliegue.

## Segunda iteración: espacio útil para Productos

Encabezado compacto y alta primaria, indicadores canónicos, barra de herramientas unificada con paneles/chips y un pie de resultados. Se preservan las cuatro secciones y el estado del listado. [CAT-32–37: funcionalidad, arquitectura, diagramas, medidas y aceptación](tareas/CAT-32-espacio-tabla.md). Estado EN_VALIDACION; sin migraciones ni escrituras de negocio.

## Grupo de venta masivo y clasificación vigente

Desde 2026-12-07, la clasificación del catálogo usa Familias. Categoría deja de aparecer en tabla, filtros, lotes y ficha, conservando sus datos legados. La selección permite **Asignar grupo de venta** con los valores existentes, sin cambiar familias ni importes. [CAT-38: flujo, arquitectura y pruebas](tareas/CAT-38-grupo-venta-masivo.md).
