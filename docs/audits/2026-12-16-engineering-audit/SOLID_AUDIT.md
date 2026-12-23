# SOLID

| Principio | Dictamen de la muestra | Evidencia / consecuencia | Alternativa proporcional y costo/beneficio |
|---|---|---|---|
| SRP | Incumplimiento localizado confirmado | EA-014: editor, métricas e historial se consultan en la misma preparación de respuesta; cambios de analítica afectan el editor. | Resolver pantalla y construir solo sus datos; 0.5–1.5 días estimados, menor costo que crear repositorios/capas por cada pestaña. |
| OCP | Sin hallazgo confirmado; evaluación parcial | No se demostró variación recurrente que justifique una jerarquía de estrategias nueva. Switches/arrays de estados no prueban un defecto por sí solos. | Mantener esquema cerrado de segmentos y estados; abstraer solo ante una segunda variación real con pruebas. |
| LSP | Sin hallazgo confirmado en jerarquías revisadas; no certificación global | Las implementaciones/interfaces legacy no tienen pruebas de contrato completas inspeccionadas. Stubs no alcanzados no prueban un fallo de una ruta activa. | Añadir pruebas de sustitución cuando se sustituya un adaptador; no inventar violaciones por el solo uso de herencia Laravel. |
| ISP | Sin hallazgo suficiente para exigir cambio | EventRepositoryInterface agrupa lectura/escritura/asignación; consumidores estrechos existen, pero no se probó costo que obligue a fraccionarlo ahora. | Separar lectura/escritura solo al tocar una frontera que lo necesite; no crear interfaces para todas las clases. |
| DIP | Riesgo de claridad de frontera, no infracción automática por facades | `Core/Data/Entities/Event.php:102-109` carga Eloquent y referencia EventService::RELATIONS, mientras EventService lo convierte. Es una proyección acoplada al ORM. | Tratarla explícitamente como DTO o mover mapeo al adaptador cuando sea necesario probar la política sin ORM. Costo bajo/medio; conservar namespaces/contratos. |

La dependencia concreta a DB/Cache en servicios de un monolito Laravel no demuestra por sí sola falta de DIP. Los bindings de `CaptureInterpreter`, `CaptureTranscriber` y `CommercialInterpreter` en AppServiceProvider representan fronteras de I/O sustituibles útiles. `InventoryTransaction` concentra una invariante transaccional real; no es una abstracción especulativa.

No hay hallazgos de SOLID independientes duplicados en el scoring: la consecuencia funcional de cada problema está en FINDINGS. Los comentarios de DIP/ISP son recomendaciones dependientes del contexto (SUBJECTIVE), sin prioridad de reparación funcional ni mandato de migración.
