# Arquitectura y contrato interno

## Auditoría y decisiones

Se reutilizaron `ShowClock`, `ShowState`, `ShowRenderer`, `EffectCache`, `DraftSession`, `WorkspaceFullscreen`, la biblioteca GIF y sus policies/rutas de sesión web. El decodificador GIF conserva validación estructural, composición incremental, transparencia, atlas PNG privados y límites de procesamiento. No se reconstruyó el editor de espectáculos.

El documento recibido termina en «Cada recurso» al comenzar su apartado 15. Para completar el requisito expresado de versionado se aplicó identidad inmutable por versión y referencias explícitas. No se asumieron otros apartados no recibidos.

```mermaid
flowchart LR
  B[Constructor Alpine: presets y parámetros] --> R[Recurso con versión inmutable]
  U[GIF / imagen / audio proporcionado] --> V[Validación y procesamiento acotado]
  V --> R
  R --> F[(Archivos privados y metadatos)]
  R --> L[(Capas referencian versiones)]
  R --> C[Caché común de recursos]
  C --> P[Canvas: GIF / estático / partículas / composición]
  C --> A[DSP y buffers de audio compartidos]
  K[ShowClock: instante central] --> P
  K --> A
  S[Estado único del espectáculo] --> P
  S --> A
  B --> X[Fotogramas o PCM preparados en navegador]
  X --> Q[(Registro y job en misma transacción)]
  Q --> W[Worker show-effects: validación y exportación]
  W --> D[Descarga privada con progreso]
```

## Datos

`product_visual_effects` conserva todos los campos GIF originales y suma tipo, descripción, configuración, versión, familia, versión anterior y sucesora. Cada edición crea una fila; solo el puntero a sucesora y la activación de una versión son mutables. `family_uuid` es nullable para GIF anteriores; su UUID original identifica la familia al crear la primera actualización. No hay una reimportación o migración masiva de fotogramas.

`effect_media_files` registra función del archivo, ruta privada, MIME, tamaño, SHA-256 y metadatos de audio. Varias versiones pueden referenciar los mismos archivos inmutables. `effect_components` normaliza referencias a versiones, tiempos, ganancia, silencio y activación; el JSON de transformación solo contiene propiedades gráficas. `effect_exports` registra intención, actor, opciones, estado/progreso y archivo de salida. `effect_favorites` pertenece al usuario y a una versión concreta.

Las instancias de `show_design_items` agregan `gain` y `muted` con valores predeterminados 1 y falso. Son opcionales en solicitudes anteriores y no afectan los contratos móviles existentes.

## Servicios y renderizado

- `EffectDefinition`: esquema permitido, normalización de números/booleanos, duración, presupuestos y validación de dependencias.
- `EffectMedia`: validación de archivos, FFmpeg/ffprobe con argumentos separados y protocolos restringidos, PCM/miniaturas privadas.
- `EffectBuilder`: permisos, idempotencia, transacción de versiones y componentes, conflicto entre editores y conservación de originales.
- `EffectExports` / `RenderEffectExport`: intención durable junto con el encolado, validación del archivo recibido, progreso, descarga y errores explícitos.
- `particles.js`: geometría decorativa evaluada por semilla, índice y tiempo. No integra trayectorias físicas ni mantiene un estado aleatorio entre fotogramas.
- `audio-dsp.js`: síntesis determinista, recorte, ventanas de cambio de tono/tiempo, normalización de pico, fades, repetición y WAV.
- `resource-renderer.js`: interfaz de dibujo común para los cuatro tipos visuales. Constructor y exportador usan lectura frecuente de Canvas para evitar cambios de redondeo de alfa al alternar backend GPU/CPU durante capturas.
- `show-audio.js`: expansión de voces por tiempos de capas, programación desde el reloj central, limpieza, mezcla y ganancia general.

La instancia temporal de previsualización del constructor no es una copia del espectáculo. Usa las mismas clases y renderizadores; el espectáculo conserva su estado y reloj, pausado mientras su diálogo está abierto. El constructor se destruye o suspende con limpieza de fuentes, contexto, observadores y cachés.

## Audio y sincronización

Los buffers se preparan una vez por recurso y se comparten por instancias. El contexto audible se inicia con interacción explícita. Las fuentes `AudioBufferSourceNode` son de un solo uso: pausa/seek/stop/cambio de velocidad detienen las anteriores y crean otras con el offset correcto. Los manejadores `onended` verifican identidad antes de retirar una fuente para no borrar una nueva que reutilice la misma clave temporal.

Las capas de una composición aplican desplazamiento y repetición propios. El tiempo de cada recurso sigue su ciclo; extender una instancia en el diseñador repite ese ciclo, como ocurría con GIF. Visibilidad es gráfica; silencio es independiente y controla el audio. Los controles generales de reproducción no crean revisiones artísticas.

Se compensan niveles por voces superpuestas y se utiliza un compresor en tiempo real. La mezcla WAV offline aplica compensación por superposición y limitación suave. No se promete igualdad binaria entre la dinámica del compresor del navegador y la mezcla WAV; sí se comparten recursos, edición y tiempos. Referencias: [inicio con offset y duración](https://developer.mozilla.org/en-US/docs/Web/API/AudioBufferSourceNode/start), [reanudar AudioContext](https://developer.mozilla.org/en-US/docs/Web/API/AudioContext/resume), [ffprobe](https://ffmpeg.org/ffprobe.html).

## Límites

Se conservan los límites GIF del diseñador. Se añaden: 600 partículas por preset, hasta ocho repeticiones y 60 segundos efectivos; síntesis base hasta 15 segundos; resultados sonoros editados de 20 ms a 60 segundos; composiciones de 12 capas, tres niveles de dependencias, 48 dependencias resueltas y 6000 partículas acumuladas. La caché común admite hasta 96 identificadores resueltos y 192 MiB estimados de atlas/buffers, además de memoria temporal acotada para preparar cada recurso.

La complejidad gráfica considera partículas multiplicadas por muestras de estela. Se rechazan espectáculos que superen 80000 operaciones gráficas estimadas coincidentes. El cálculo del servidor usa intervalos: los efectos separados temporalmente no consumen el presupuesto simultáneamente. La vista pausa y avisa si una edición local excede ese presupuesto; no permite pasar a presentación con una vista recortada. Este presupuesto no garantiza una tasa fija de FPS en todos los equipos.

El audio programa hasta 64 fuentes; alcanzar el límite se comunica. La exportación visual acepta hasta 240 PNG, 16 millones de píxeles y 32 MiB de entrada expandida. No extrae rutas de ZIP: solo lee los nombres de fotogramas esperados y limita cada flujo, formato y dimensiones. Las imágenes se reescriben antes de ensamblarlas. El procesamiento tiene límites de tiempo y recursos de ImageMagick; falla explícitamente si no termina.

## API web

Todas las rutas siguientes requieren sesión autenticada y policies. No son un nuevo contrato público móvil.

| Operación | Ruta relativa a `/panel/show-designer/api` |
|---|---|
| Catálogo de presets | `GET /effect-presets` |
| Crear recurso | `POST /effect-builder` |
| Obtener configuración/archivos autorizados | `GET /effects/{id}` |
| Crear versión | `POST /effects/{id}/versions` |
| Historial | `GET /effects/{id}/versions` |
| Duplicar | `POST /effects/{id}/duplicate` |
| Activar/archivar | `PUT /effects/{id}/active` |
| Favorito personal | `PUT /effects/{id}/favorite` |
| Exportar / consultar propias | `POST` / `GET /effects/{id}/exports` |
| Estado propio | `GET /exports/{uuid}` |

Crear/editar requiere UUID `request_id`; las versiones exigen `base_version`. El mismo UUID con el mismo contenido devuelve el resultado anterior; otro contenido devuelve 409. La compatibilidad de las lecturas GIF se conserva. El `PUT` anterior de metadatos ahora recibe UUID/versión y devuelve el identificador nuevo; la biblioteca se actualizó para consumirlo. No se aplica silenciosamente ese cambio a un endpoint de ventas o catálogo público.

JSON usa `config`, `edits` y `layers`; multipart admite esos campos codificados como JSON más `media`. Solo se aceptan campos gráficos/sonoros permitidos. Los archivos no se identifican por extensiones proporcionadas para ejecutar comandos: se usan cabeceras y rutas privadas generadas por el servidor.

Los exports pertenecen a su creador. La URL de descarga comprueba estado listo y autorización; un estado en cola nunca se presenta como terminado. Las respuestas y logs no contienen claves ni el contenido de los archivos.
