# Verificación

## Automatización ejecutada

- **151 pruebas PHP, 1732 aserciones**, correctas: `DynamicPromotionsTest`, `PublicCatalogRequestTest`, `PosDraftTest`, `PosMixedCheckoutTest`, `PosTypePricesTest`, `CashierResolutionTest`, `WebsiteCustomerPlatformTest`, `PublicRequestCollaborationTest`, `CustomerRequestDraftTest`, `PanelNavigationTest`.
- **49 pruebas JavaScript**, correctas: borradores/descuentos POS, carrito público, colaboración, revisión de carrito y espacio de solicitudes.
- Chrome real con una SQLite recién creada: **tres tamaños** (1440×1000, 768×1024, 390×844), constructor visual, simulación privada, publicación pública y modo de baja visión. **21 capturas**; sin desbordamiento horizontal. Se comprobó que no cambiaron ventas, solicitudes, movimientos, asignaciones ni balances al visitar/simular.
- Vite y Blade compilan; Pint y `git diff --check` correctos. Vite conserva la advertencia preexistente del chunk principal de más de 500 kB.

Casos cubiertos: primera compra, primer canal en línea frente a compra presencial anterior, retornos, períodos, invitado verificado, cuenta posterior con la misma identidad, contactos duplicados, propósito/expiración/unicidad de códigos, condiciones anidadas Y/O, exclusión regulada/desconocida/documental, horarios/fechas, vencimiento sobre caché, acumulación, código inválido, margen, límites, reintentos, dos estimaciones elegibles con reevaluación excluyente, cancelación, privacidad, autorización, versión obsoleta y consistencia solicitud/POS/canje.

El caso de integración comprueba $20.00 de base → $2.00 de beneficio → $18.00 a pagar, el mismo resultado en catálogo, solicitud y borrador POS, y un solo canje después de repetir la confirmación. Se comprueba que una cancelación conserva el uso y retira la compra de los umbrales.

## Rendimiento

Fixture sintético SQLite. Motor aislado: treinta evaluaciones por escenario. Búsqueda HTTP: cuarenta solicitudes por escenario, con recolección de ciclos antes de cada muestra. Se compara la aplicación sin campañas con veinte campañas activas; no es una comparación contra otro checkout de Git ni una medición de producción.

| Superficie | Escenario | Muestras | p50 (ms) | p95 (ms) | Máximo de consultas |
|---|---|---:|---:|---:|---:|
| Motor de elegibilidad | Sin campañas | 30 | 0.008 | 0.014 | 2 |
| Motor de elegibilidad | Con 20 campañas | 30 | 0.286 | 0.337 | 3 |
| Búsqueda HTTP del POS | Sin campañas | 40 | 13.934 | 15.869 | 105 |
| Búsqueda HTTP del POS | Con 20 campañas | 40 | 14.057 | 16.573 | 105 |

La búsqueda mantiene **105 consultas** en ambos escenarios y no ejecuta reglas de promociones. La diferencia observada de tiempos incluye variación del proceso de pruebas; el costo y número de consultas heredados de la búsqueda siguen siendo una oportunidad independiente de optimización. El motor agrupa la carga de segmentos y límites; el número de consultas no crece por campaña en este escenario. Los períodos y hechos personales adicionales sí pueden requerir consultas indexadas por condición distinta.

Resultados originales: [motor](evidencia/motor-benchmark.json), [búsqueda POS](evidencia/busqueda-pos-benchmark.json), [verificación de interfaz e invariantes](evidencia/resultados.json).

## Capturas revisables

- [Configuración administrativa](evidencia/escritorio-configuracion.png).
- [Constructor de reglas en iPad](evidencia/ipad-reglas.png).
- [Modo de baja visión](evidencia/ipad-accesibilidad.png).
- [Simulador](evidencia/escritorio-simulador.png).
- [Página pública móvil](evidencia/movil-publico.png).
- [Publicación en landing](evidencia/escritorio-landing.png).

## Límites de la evidencia

Las transacciones y reevaluaciones se probaron con SQLite; los bloqueos `FOR UPDATE` se usan en MySQL, pero falta una prueba de carga concurrente en esa infraestructura. El fixture usa el control transaccional de inventario existente para adquirir el bloqueo de escritura de SQLite. No se afirma haber validado Safari ni un iPad/iPhone físico. El correo real y el worker deben comprobarse al desplegar. No se acreditan con esta entrega descuentos en crédito/consignación, atribución contable de reembolsos parciales ni un conteo poblacional de todos los segmentos; están descritos en las limitaciones de la implementación.

La comprobación de navegación se ajustó para reconocer que «Mis ganancias» y el trabajo asignado comparten la ruta web `/workspace`. La aserción anterior fallaba también sin el enlace nuevo de promociones; no se cambió ese flujo ni sus permisos. Los seis casos de navegación pasan, incluido abrir todos los destinos administrativos autorizados.
