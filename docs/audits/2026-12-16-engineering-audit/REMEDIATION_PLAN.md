# Plan de remediación

No se implementó ninguna corrección. Esfuerzos en jornadas aproximadas de ingeniería (rangos de planificación, no compromiso); confirmar con responsables de negocio, seguridad y móvil. Las fases son prioridades del plan, no equivalencias directas de severidad. Evitar un cambio masivo que mezcle formato, migraciones y reglas.

## P0 — Contención de seguridad y reglas importantes

| Hallazgos | Dependencias y archivos | Esfuerzo / riesgo | Beneficio y aceptación |
|---|---|---|---|
| EA-018 | WebsiteIdentityController, UserController, broker y tokens Passport. Acordar cierre de dispositivos. | 0.5–1 día; riesgo medio de compatibilidad UX. | Un reset revoca bearer/refresh previos; login nuevo funciona; prueba aislada nominal y fallo/rollback. |
| EA-003 | Whatsapp y CurlHelper; comprobar CA de integración. | 0.25–0.5 días; riesgo bajo. | Certificado inválido rechazado y entrega de integración con CA válida sin secretos en logs. |
| EA-001, EA-002 | Motor/configuración/editor de promociones; confirmar exclusiones y alcance de campañas históricas. | 1.5–3 días; riesgo medio/alto por beneficios existentes. | Solo artículos autorizados aportan subtotal/descuento; rechaza clasificación ausente/regulada/documental; editar no amplía scope. |

Pruebas de P0 antes de release: HTTP y servicios con datos sintéticos, tokens desechables, campañas y carritos A+B, canal POS/online y reglas de primera compra. No modificar datos de producción ni campañas masivamente como efecto de una migración de código sin plan autorizado.

## P1 — Integridad y fiabilidad de alto impacto

| Hallazgos | Dependencias / archivos | Esfuerzo / riesgo | Estrategia de pruebas y aceptación |
|---|---|---|---|
| EA-004 | SaleCorrectionService, SaleService::items y PromotionRedemptionService; después de P0 promociones. | 0.5–1 día; medio. | Varias revisiones conservan historia, pero proyección cuenta solo la vigente. Reconstrucción idempotente y conteo exacto. |
| EA-005 | EventDetailsData, entidad legacy, mapper, EventCollectionSummary y clientes móviles. | 1–3 días más coordinación; alto. | Centavos, snapshots, cantidades, negociación y cambio de catálogo; contrato versionado, sin ruptura silenciosa. |
| EA-006, EA-015 | ScannerCartEligibility, ProductIdentificationController, PublicCatalogService; decisión explícita de clasificación. | 1–2 días más revisión de datos; medio. | Visibilidad no reclasifica; identificación refleja revisión real. Inventario previo de datos afectados y rollback de proyección. |
| EA-007, EA-008 | SendReminder/transporte y rutas de login. | 1.5–3 días; medio. | Fallos remotos no se marcan enviados; reintentos controlados; 429 y recuperación de acceso sin bloquear usuarios legítimos. |
| EA-009 | publicOffers y política compartida tras P0. | 0.5–1 día; bajo/medio. | Retirar/reclasificar artículos retira ofertas sin beneficio obtenible. Publicidad POS se acuerda aparte. |
| EA-019 | ProductCsvService/Format; mantener contrato de vacío. | 0.5–1 día; bajo/medio. | Rechazo A→B→A sin writes, importación válida conserva receta y snapshots. |
| EA-011, EA-012 | EarningsService y conexión/worker de colas de prueba. | 1.5–3 días más medición; medio. | Totales equivalentes con filtros SQL y detalle paginado; prueba de dos workers sin reserva vencida prematura. |

No ejecutar reconstrucciones ni reparaciones reales desde tests. Para cambios monetarios y de clasificación, conservar evidencia previa y revisar con dueño funcional antes de cualquier corrección de datos. Las cifras por fila no se suman como presupuesto final sin analizar tareas compartidas.

## P2 — Calidad y mantenimiento

Hallazgos EA-010, EA-013, EA-014 y EA-016; nomenclatura N-01 a N-03. Dependencias: cerrar contratos de negocio y suite funcional, para no optimizar un comportamiento incorrecto. Archivos: agregador/mapper de eventos, EventService, PromotionAdminController y prueba de escáner.

Esfuerzo estimado: 2–4 jornadas; riesgo bajo/medio. Beneficio: agregación lineal, fallo inesperado observable, editor sin métricas innecesarias y fixtures consistentes. Aceptación: igualdad de cantidades/orden con duplicados, contrato correcto de ausencia/fallo, presupuesto de consultas por pantalla y fixture con transición real. Formatear solo el alcance modificado; no ocultar fallos reduciendo assertions.

## P3 — Mejoras opcionales y cierre de cobertura

EA-017 y observaciones de nomenclatura/claridad de frontera: 0.5–1 día para límite final de candidatos y medidas, más trabajo de documentación dependiente del alcance. N-04 no justifica por sí solo un rename de columna: inventariar consumidores y usar expand/contract únicamente si existe beneficio presente.

Cerrar archivos/secciones pendientes de FILE_INVENTORY, consulta autorizada de advisories, MySQL/MariaDB, colas, UI/Safari/lector de pantalla y contratos móviles. Esfuerzo por estimar después de discovery de esas superficies; no atribuir una cifra inventada a revisión completa de todo el ERP.

## Puerta de aceptación

Suite completa verde en entorno reproducible, Pint del alcance, sintaxis/build, pruebas de regresión nuevas para defectos corregidos, plan compatible de datos y mobile, verificación del motor SQL objetivo, y cierre explícito o aceptación por responsable de riesgos residuales. Registrar ADR solo si se adopta una decisión arquitectónica relevante. Esta auditoría no autoriza commits, push, despliegue o reparación de producción.
