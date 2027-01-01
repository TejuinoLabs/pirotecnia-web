# ADR: recursos audiovisuales versionados sobre el diseñador existente

Fecha: 2026-12-31. Estado: implementado para GIF, estático, procedural, audio y composición.

## Decisión

Ampliar `product_visual_effects` con tipos y versiones, conservando las filas y archivos GIF existentes. Cada versión tiene identidad propia. Las capas y escenas apuntan a versiones; editar el recurso no altera espectáculos anteriores. Reutilizar el reloj, estado, Canvas, políticas y pantalla completa. Introducir servicios concretos para definición, archivos y exportaciones, sin repositorios ni otra aplicación gráfica.

Un archivo importado permanece inmutable y privado. Las ediciones de audio son parámetros de DSP determinista y generan buffers de reproducción/exportación sin sobrescribir el original. FFmpeg/ffprobe ya estaban instalados; no se agregaron paquetes Composer/npm. Su disponibilidad se comprueba con errores explícitos. Los sonidos iniciales son osciladores/ruido artificial con semilla, sin muestras externas ni proveedores de IA.

La configuración es la fuente editable. Los GIF/PNG/WAV exportados son derivados independientes; no se exige convertir un procedural en GIF para usarlo en el escenario. El navegador genera fotogramas o PCM con el motor común. Un job acotado valida y ensambla los archivos finales. Registro y encolado usan la misma conexión database/ transacción, con UUID de operación; el worker usa exclusivamente `show-effects`.

La mezcla en tiempo real se reconstruye desde un solo reloj. No hay un elemento HTML de audio autónomo por GIF ni relojes de reproducción independientes por instancia.

## Alternativas descartadas

- Reimportar todos los GIF: cambia identificadores y puede romper escenas.
- Editar un recurso en su fila original: altera referencias históricas.
- Convertir cada procedural automáticamente en GIF: aumenta almacenamiento y pierde configuración editable.
- Nuevo framework gráfico o servicio de generación: no hace falta para partículas Canvas y efectos digitales de este alcance.
- Ejecutar el ensamblado pesado en cada solicitud HTTP: deja al usuario sin progreso y aumenta riesgo de timeout.

## Consecuencias

Se necesitan respaldo de tablas y archivos, migración aditiva antes de habilitar tipos nuevos, binarios de audio y un worker con timeout menor al `retry_after` de la cola. La identidad por versión aumenta filas/archivos; no se agrega borrado físico que pueda romper referencias. Hay presupuestos de memoria, partículas, voces y exportación; no se declara rendimiento universal ni reproducción acústica calibrada.

## Evaluación de WebP animado

Imagick del entorno local anuncia soporte WebP. La ruta técnica sería reutilizar los fotogramas PNG validados y el job, cambiando el contenedor y verificando bucle, retardos y canal alfa. La presencia del codec no demuestra por sí sola que todas las combinaciones de navegador, visor y encoder mantengan animación/transparencia.

La entrega implementa los formatos obligatorios GIF y secuencia PNG, además de WAV. WebP animado queda como extensión posterior sujeta a pruebas de escritura/lectura multiframe y compatibilidad de los clientes objetivo. No se muestra un botón WebP incompleto ni se cambia la importación estática WebP a una supuesta animación.

## Normas

TejuinoLabs core, workflow de nueva funcionalidad, `LAR-DB-001`, `LAR-SEC-001`, `LAR-MIG-001`, `LAR-QUEUE-001` y `LAR-TEST-001`. La cola y la migración se prueban en bases aisladas; no se despliega a producción.
