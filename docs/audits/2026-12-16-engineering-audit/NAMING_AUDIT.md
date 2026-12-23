# Nomenclatura

Criterio: intención y contexto (CORE-CODE-001), sin condenar palabras como data, result, item o handle por sí solas. Su uso local, en frameworks o en callbacks puede ser claro. La revisión manual es una muestra trazable, no un dictamen de todos los identificadores del proyecto.

| ID / evidencia | Actual → propuesta | Ubicación y contexto | Justificación / impacto | Compatibilidad y esfuerzo estimado |
|---|---|---|---|---|
| N-01 · LOW / SUBJECTIVE | `validateProducts` → `aggregateProductQuantities` | `app/Core/UseCases/Events/AssignProductsToEvent.php:30-38` | No valida reglas; agrega duplicados y muta objetos. Hace visible el efecto. Asociado a EA-010, no hallazgo adicional de correctitud. | Privado, bajo riesgo; 0.25 día con prueba de duplicados. |
| N-02 · LOW / SUBJECTIVE | `permit` → `authorizePriceMatrixAccess` | `app/Services/Products/PresentationPriceMatrix.php:17-20` | Autoriza dos permisos, no emite un permiso documental; evita ambigüedad con autorizaciones de negocio. | Privado; cambio localizado, 0.1 día. |
| N-03 · LOW / SUBJECTIVE | `$f`, `$q` → `$filters`, `$priceMatrixQuery` | mismo archivo:26-33 | En un flujo de cruces de precios y filtros, nombres de rol facilitan distinguir validación de consulta. No renombrar aliases SQL sin motivo. | Local; bajo riesgo, 0.25 día, formato y tests existentes. |
| N-04 · INFO / CONFIRMED (ortografía), SUBJECTIVE (remedio) | `product_presentetion_id` → alias nuevo `product_presentation_id` | mismo archivo:27,159; columna legacy persistida | Error ortográfico real. Mejorar vocabulario en fronteras nuevas; no provoca por sí solo un error de negocio. | No rename directo. Requiere inventario de API/app/DB, expand/contract si se decide migrar; costo y riesgo altos respecto al beneficio. |
| N-05 · INFO / SUBJECTIVE | `Core/Data/Entities/Event` → declarar explícitamente DTO de evento o extraer mapper al tocar esa frontera | `app/Core/Data/Entities/Event.php:102-109` | La clase importa Eloquent y carga relaciones. Llamarla entidad no la vuelve un dominio independiente. Evita expectativas equivocadas de arquitectura. | No cambiar namespace público por estilo; documentar primero. Impacto localizado, ejecución solo con necesidad presente. |

`eligibleProducts()` y `ScannerCartEligibility::allows()` tienen nombres razonables para la política prometida: **renombrarlos no corrige EA-001/EA-006**. Se debe restaurar o acordar su contrato. `setPublicationState` oculta un cambio de clasificación (EA-015): conservar intención editorial y separar revisión explícita es más seguro que ampliar el nombre y legitimar el efecto.

Los booleanos modernos `is_sellable`, `tracks_inventory`, `requires_document_review`, `margin_known` expresan condiciones útiles. `requires_review=false` fijo en la identificación no es un problema cosmético: consultar EA-006. `channels`, `placements`, `sale_revision` y `edit_revision` describen conceptos distintos y no deben unificarse sin analizar su dominio.

Customer/client/identity no se consideran sinónimos automáticamente: cliente comercial, cuenta autenticada e identidad promocional son entidades relacionadas con permisos distintos, según la documentación de promociones. Employee/technician representan asignación y función operativa; no se propone fusionarlos. `Infraestructure` tiene ortografía histórica, pero un rename masivo de namespaces no tiene beneficio demostrado para esta auditoría.

Cobertura pendiente: todos los endpoints, tablas/columnas, estados, eventos y componentes fuera de los archivos revisados; no se recomienda una sustitución global de nombres ni cambios de contratos móviles sin transición.
