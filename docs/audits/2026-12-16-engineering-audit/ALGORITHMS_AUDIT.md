# Algoritmos y estructuras de datos

Los costos siguientes describen código inspeccionado. No se dispone de distribución de volumen real, EXPLAIN ni percentiles de producción; no se afirman mejoras operativas no medidas.

| Operación / evidencia | Entradas y costo actual | Alternativa y costo propuesto | Supuestos y verificación |
|---|---|---|---|
| Agregar cantidades legacy, EA-010 | n partidas; map realiza n búsquedas where+sum sobre n elementos: O(n²) tiempo. Map/unique requiere salida O(n) y colecciones temporales. | Un acumulador por ID: O(n) esperado y O(u) memoria para u IDs distintos. | Preservar orden/cantidades, decidir mutación y probar vacíos/duplicados. Medir implementación nueva; no se escribió. |
| Historial promocional, EA-004 | r revisiones y l partidas por revisión: procesa O(r·l) en lugar de solo l de la revisión actual; también cambia semántica. | Filtrar sale_revision actual: procesa l filas; plan SQL depende de índices. | Integridad primero; comprobar latest revision y query plan MySQL. |
| Remuneraciones, EA-011 | N pares empleado/evento accesibles materializados y proyectados; memoria O(N), trabajo al menos O(N), subconsultas/ordenación dependen del motor. | Filtrar antes y paginar detalle; hidratación O(K) para salida K, mantener agregados necesarios. | Conservar resumen global, fechas de evento/pago e históricos; no prometer O(K) para todo el SQL sin EXPLAIN. |
| Captura IA, EA-017 | ProductSearch construye documentos del scope; el query final hidrata m matches y mapea todos antes de take(5). | Limitar la segunda hidratación a cinco tras ordenar. | No reduce por sí solo el escaneo original; comparar ranking y empates antes/después. |
| Validación CSV, EA-019 | DFS con estados visitados y límite de profundidad; costo de recorrido O(V+E), más armado del grafo/búsquedas. | Mantener DFS; construir el grafo final con exactamente la semántica persistida. | Un algoritmo correcto sobre datos equivocados no protege la invariante. Probar ciclos existentes/nuevos/vacíos. |
| Segmentos promocionales | Árbol de condiciones recorrido completo; O(v) nodos para evaluar y explicar; profundidad validada hasta 12. | No se propone short circuit si se requiere explicar cada condición. | El tamaño global del payload y volumen de campañas requieren prueba de carga; no se declara DoS sin reproducción. |
| Rebuild promocional | Procesa clientes/ventas en chunks de 250, pero hace consultas por venta. | Medir antes de precargar por lote; filtrar revisión actual primero. | La memoria de lectura está acotada por lote; N+1 de mantenimiento no equivale automáticamente a cuello HTTP crítico. |

## Microbenchmark ejecutado

Se invocó por reflexión únicamente el agregador privado de AssignProductsToEvent, con autoload y colecciones sintéticas sin arrancar Laravel, tocar BD ni red. IDs únicos y cantidad=1; una muestra por tamaño, PHP 8.5.10, equipo local.

| n | Tiempo observado | Tamaño salida |
|---:|---:|---:|
| 100 | 7.731 ms | 100 |
| 500 | 192.438 ms | 500 |
| 1,000 | 763.597 ms | 1,000 |

Estos resultados apoyan la lectura O(n²); no son un benchmark comparativo de una corrección, ni p95 ni una predicción de latencia real. Falta medir tamaños habituales, duplicados y memoria. El mapper de equipos contiene el mismo patrón, pero no se midió por separado.

No se recomienda reemplazar arrays por árboles, añadir caché o índices sin medir consultas concretas. RequestMetrics mantiene solo cinco consultas lentas: ordenar ese conjunto acotado no merece una optimización especulativa. Los mapas por ID, conteos agregados y memoización por campo/período en promociones son elecciones razonables en las secciones revisadas.
