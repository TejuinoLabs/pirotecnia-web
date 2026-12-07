# Compras y recepciones · evidencia 2026-12-07

Implementado y EN_VALIDACION. M03 permanece PARCIAL. [Documento funcional/técnico, auditoría, diagramas y criterios](../../M03-inventario/tareas/INV-12-compras-recepciones.md). [Resultados estructurados](resultados.json).

493 pruebas PHP / 5,106 aserciones aprobadas, con SQLite aislado y límite de memoria de 512 MB para la suite completa (el límite CLI de 128 MB resulta insuficiente para pruebas PDF). 58 pruebas Node aprobadas. Pint y build aprobados; Vite mantiene la advertencia de tamaño de chunk ya existente.

## Comparación de escritorio

Capturas completas de página con viewport **1280×800**, zoom 100%, misma estructura ficticia de 24 documentos y origen histórico/operativo. La versión anterior calculaba indicadores sobre la base SQLite vacía mientras obtenía las filas de la API simulada; esa divergencia queda visible en la captura previa. La versión nueva obtiene filas y métricas de la misma consulta, probado también por HTTP contra SQLite real de pruebas.

| Antes | Después |
| --- | --- |
| ![Interfaz previa](antes-1280x800.png) | ![Listado compacto](despues-1280x800.png) |

La nueva tabla empieza a **224.30 px**, dentro del primer 35% (280 px) del viewport completo; por tanto también cumple respecto al área útil bajo el encabezado global. Se ven más de seis filas completas, con acciones horizontales y sin desbordamiento horizontal innecesario. Las capturas completas no cambian la altura del viewport usado para la comprobación.

## Pantallas y validación

- [Tablet vertical 768×1024](tablet-768x1024.png), [tablet horizontal 1024×768](tablet-1024x768.png) y [teléfono 390×844](telefono-390x844.png): consulta, filtros y paginación; sin desbordamiento de página ni pérdida de estado al rotar.
- [Modo accesible y texto al 200%](accesible-texto-200.png): filas adaptadas, controles disponibles, encabezado sin desbordamiento. El menú global usa su modo accesible existente; no se certifica aquí toda la accesibilidad del encabezado global.
- [Revisión documental PDF](pdf-revision.png): paso de inconsistencias del asistente, impuesto no desglosado y aceptación explícita. Captura generada recorriendo el servicio simulado de previsualización con un archivo ficticio, sin recepción.
- [Ficha en teléfono](ficha-telefono.png): resultado de guardar un documento con costo/impuesto cero; conceptos, subtotal, impuestos y total diferenciados. La prueba también verifica captura vacía, cambios pendientes y recuperación de respuesta perdida con la misma clave.
- [Consulta con acción de recepción](consulta-recepcion.png): teclado nativo abre el diálogo físico, conserva cantidades al cambiar orientación y Escape devuelve el foco al botón. La captura muestra la consulta después de cerrar el diálogo; no representa mercancía recibida.
- [Regresión de Inventario](regresion-inventario.png): 29 aserciones visuales/funcionales y teclado/rotación aprobados.
- [Regresión de Catálogo](regresion-catalogo.png): tabla compacta y navegación nativa Tab/Enter/Escape aprobadas.

Los textos de proveedores y productos son ficticios. No se ejecutaron migraciones ni recepciones contra la base local de negocio. Las capturas y Chrome emulado no sustituyen validación con lector de pantalla, Safari/iPad físicos ni revisión operativa del usuario.
