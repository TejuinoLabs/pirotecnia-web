# Rediseño de la administración de promociones

Implementado el 15 de diciembre de 2026. Alcance: presentación, navegación y formularios existentes. No se modificaron controladores, servicios, modelos, migraciones, permisos, validaciones del servidor ni elegibilidad.

## Problema y resultado

La vista anterior mostraba resultados, listado, editor, segmentos, grupos, simulador y auditoría al mismo tiempo. La creación compartía una única sección con todos los parámetros; las acciones y campos carecían de jerarquía.

La ruta existente `/panel/promociones` ahora muestra una sola tarea según `view`: `resumen`, `promociones`, `segmentos`, `grupos`, `simulador`, `resultados` o `auditoria`. `view=nueva` abre el asistente y `edit=ID` abre la edición. Estos parámetros solo seleccionan la presentación; no modifican autorización ni operaciones.

- Resumen con cuatro indicadores existentes, promociones recientes y últimos usos.
- Listado con búsqueda y estado sobre la página cargada, vigencia en hora de México, canales y acciones contextuales. Las estadísticas de usos permanecen en Resultados, con los datos existentes.
- Creación en cinco pasos: información, participantes, beneficio, vigencia/publicación y revisión con vista previa.
- Edición con acceso directo a secciones y guardado visible, sin exigir recorrer el asistente.
- Navegación inferior persistente, recuperación de campos rechazados por el servidor y advertencia del navegador al abandonar una edición con cambios.
- Segmentos y grupos en vistas independientes; constructor existente con resumen en lenguaje natural, controles por tipo y grupos Todas/Cualquiera.
- Búsqueda de artículos sobre el GET existente, sin recargar el formulario: conserva selecciones, cancela peticiones anteriores y descarta respuestas obsoletas.
- Selectores de clientes/artículos con filtro sobre las opciones autorizadas ya cargadas. El formulario de búsqueda de clientes conserva el contexto de grupos.
- Simulador separado, resumen del cliente seleccionado, carga y errores existentes, resultado y condiciones diferenciados con texto y color.
- Colores del panel, foco visible, controles de 44 px y modo de baja visión con 52 px. Navegación compacta en móvil, texto ampliado y desplazamiento contenido en tablas.

Los nombres de campos y endpoints POST se conservan. Los artículos usan `configuration[product_ids][]`, ya soportado y validado por el backend. No se generan identificadores ni se cambian clasificaciones. La previsualización es una representación visual de los datos capturados, no una nueva evaluación comercial.

## Archivos

| Archivo | Cambio |
| --- | --- |
| `resources/views/panel/promotions/index.blade.php` | Selección de vista, navegación, indicadores y actividad |
| `resources/views/panel/promotions/partials/list.blade.php` | Listado y acciones |
| `resources/views/panel/promotions/partials/editor.blade.php` | Cinco secciones, campos originales, revisión y pie de acciones |
| `resources/views/panel/promotions/partials/segments.blade.php` | Segmentos guardados y formulario existente |
| `resources/views/panel/promotions/partials/groups.blade.php` | Búsqueda y membresía manual existentes |
| `resources/views/panel/promotions/partials/simulator.blade.php` | Simulación independiente |
| `resources/views/panel/promotions/partials/results.blade.php` | Evaluaciones y usos existentes |
| `resources/views/panel/promotions/partials/audit.blade.php` | Selector de promoción y versiones |
| `resources/css/promotions.css` | Estilos limitados al módulo, diseño adaptable y accesibilidad |
| `resources/js/promotion-workspace.js` | Navegación, revisión, búsqueda y conservación de valores |
| `resources/js/promotion-builder.js` | Estilo semántico del resultado, asociación de errores e integración visual |
| `tests/Browser/promotion-workspace-ui.test.mjs` | Regresión del nuevo flujo y capturas |
| `tests/Browser/promotion-builder-ui.test.mjs` | Adaptación a segmentos/grupos separados |
| `tests/Browser/dynamic-promotions.test.mjs` | Adaptación a editor y simulador separados |
| `tests/Feature/DynamicPromotionsTest.php` | Aislamiento de vistas y captura de validación por formulario |

## Verificación

Entorno con SQLite temporal y datos sintéticos, servidor de pruebas en loopback y perfil aislado de Chrome. No se usaron ni modificaron datos operativos.

- `npm run build`: correcto.
- `php85 artisan view:cache`: correcto.
- `php85 vendor/bin/pint --test tests/Feature/DynamicPromotionsTest.php`: correcto.
- `node --check` en ambos módulos JavaScript y `git diff --check`: correctos.
- `promotion-workspace-ui.test.mjs`: siete vistas, cinco pasos, edición directa, valores entre pasos, requeridos, búsqueda del listado, resumen, simulador, guardado por el endpoint existente y baja visión. Cuatro tamaños: 1440×1000, 1180×820, 768×1024 y 390×844. Ventas, solicitudes e inventario permanecen idénticos antes y después.
- `promotion-builder-ui.test.mjs`: reglas anidadas, tipos de valor, grupos, eliminación, segmento obligatorio, texto al 150%, baja visión, ausencia de superposiciones y desbordamientos en tres tamaños.
- `dynamic-promotions.test.mjs`: edición, constructor, simulación, página pública y landing en tres tamaños.
- PHPUnit: `DynamicPromotionsTest`, `PublicCatalogRequestTest`, `PanelNavigationTest`, `PosDraftTest`, `PosMixedCheckoutTest` y `PosTypePricesTest`: **96 pruebas, 1278 aserciones, 95 correctas y un fallo previo**.

### Fallo previo conservado

`test_products_unknown_regulated_or_requiring_documents_are_excluded`, línea 105, espera descuento cero para clasificación desconocida/regulada y recibe 100 centavos. Se reprodujo ejecutando la prueba original extraída de `HEAD` en un archivo temporal, con el mismo resultado. `PromotionEligibilityService::eligibleProducts()` ya no contiene el filtro esperado por esa prueba. El servicio y el controlador son idénticos a `HEAD`; no se cambiaron dentro de este trabajo de UI.

## Capturas reales

Las imágenes contienen exclusivamente datos sintéticos. Se revisaron capturas de escritorio, iPad y móvil y se corrigieron desbordamientos con texto ampliado, navegación móvil y posición de encabezados bajo la barra fija.

| Comparación | Antes | Después |
| --- | --- | --- |
| Escritorio | [Pantalla monolítica](redesign-evidencia/escritorio-antes.png) | [Resumen](redesign-evidencia/escritorio-resumen.png) |
| iPad vertical | [Antes](redesign-evidencia/ipad-antes.png) | [Resumen](redesign-evidencia/ipad-resumen.png) |
| Móvil | [Antes](redesign-evidencia/movil-antes.png) | [Asistente](redesign-evidencia/movil-paso-1.png) |

| Vista | Escritorio | iPad vertical | Móvil |
| --- | --- | --- | --- |
| Listado | [Ver](redesign-evidencia/escritorio-promociones.png) | [Ver](redesign-evidencia/ipad-promociones.png) | [Ver](redesign-evidencia/movil-promociones.png) |
| Información | [Ver](redesign-evidencia/escritorio-paso-1.png) | [Ver](redesign-evidencia/ipad-paso-1.png) | [Ver](redesign-evidencia/movil-paso-1.png) |
| Participantes | [Ver](redesign-evidencia/escritorio-paso-2.png) | [Ver](redesign-evidencia/ipad-paso-2.png) | [Ver](redesign-evidencia/movil-paso-2.png) |
| Beneficio | [Ver](redesign-evidencia/escritorio-paso-3.png) | [Ver](redesign-evidencia/ipad-paso-3.png) | [Ver](redesign-evidencia/movil-paso-3.png) |
| Vigencia | [Ver](redesign-evidencia/escritorio-paso-4.png) | [Ver](redesign-evidencia/ipad-paso-4.png) | [Ver](redesign-evidencia/movil-paso-4.png) |
| Revisión | [Ver](redesign-evidencia/escritorio-paso-5.png) | [Ver](redesign-evidencia/ipad-paso-5.png) | [Ver](redesign-evidencia/movil-paso-5.png) |
| Edición | [Ver](redesign-evidencia/escritorio-edicion.png) | [Ver](redesign-evidencia/ipad-edicion.png) | [Ver](redesign-evidencia/movil-edicion.png) |
| Segmentos y constructor | [Ver](redesign-evidencia/escritorio-segmentos.png) | [Ver](redesign-evidencia/ipad-segmentos.png) | [Ver](redesign-evidencia/movil-segmentos.png) |
| Grupos | [Ver](redesign-evidencia/escritorio-grupos.png) | [Ver](redesign-evidencia/ipad-grupos.png) | [Ver](redesign-evidencia/movil-grupos.png) |
| Simulador | [Ver](redesign-evidencia/escritorio-simulador.png) | [Ver](redesign-evidencia/ipad-simulador.png) | [Ver](redesign-evidencia/movil-simulador.png) |
| Resultados | [Ver](redesign-evidencia/escritorio-resultados.png) | [Ver](redesign-evidencia/ipad-resultados.png) | [Ver](redesign-evidencia/movil-resultados.png) |
| Auditoría | [Ver](redesign-evidencia/escritorio-auditoria.png) | [Ver](redesign-evidencia/ipad-auditoria.png) | [Ver](redesign-evidencia/movil-auditoria.png) |

También hay capturas de iPad horizontal y baja visión en la misma carpeta. [Resultados automatizados y comprobación de integridad](redesign-evidencia/redesign-resultados.json).

## Límites conservados

- La lista filtra la página cargada; se identifica así en pantalla. Las opciones del simulador y de auditoría proceden de la paginación existente.
- El backend actual no entrega el listado de grupos con sus miembros, ni estadísticas globales por promoción al listado. Se conservan las operaciones manuales y los resultados disponibles; no se inventan datos ni se agregan consultas de negocio.
- No existe un selector reutilizable de biblioteca de medios en este módulo. Se conserva la ruta de una imagen publicada, con acceso al gestor del sitio; no se añade una carga de archivos ni autorización nueva.
- La emulación adaptable se verificó en Chrome. Queda validar interacción táctil, selectores nativos y teclado con iPad/Safari físico y VoiceOver.
- Sin despliegue ni commits automáticos en esta tarea.
