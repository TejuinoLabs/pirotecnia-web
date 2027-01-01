# ADR: reproducción artística con fotogramas y reloj único

Fecha: 2026-12-31. Estado: implementado para edición y presentación; exportación de video aplazada.

## Contexto

Los GIF suministrados deben admitir efectos simultáneos, pausa, navegación temporal y repetición reproducible. Una etiqueta `img` animada por instancia no ofrece control suficiente del fotograma para esas operaciones. El panel existente usa Laravel, Alpine y Vite; las operaciones artísticas deben permanecer separadas de inventario, preparación, ventas y contratos.

## Decisión

Procesar cada GIF una vez en el servidor con Imagick ya instalado. Validar primero su estructura y presupuestos; componer incrementalmente los fotogramas respetando transparencia y disposición. Empaquetar recortes alfa en atlas PNG privados y conservar dimensiones lógicas y offsets. La miniatura usa un fotograma con área visible amplia. Mantener también el archivo original.

```mermaid
flowchart LR
    GIF[GIF proporcionado] --> V[Validación y límites]
    V --> D[Composición incremental Imagick]
    D --> A[PNG privados y manifiesto temporal]
    A --> C[Caché compartida por recurso]
    R[Reloj único requestAnimationFrame] --> F[Búsqueda del fotograma por tiempo]
    C --> F
    F --> L[Canvas: posición, origen, giro y escala]
    E[Estado local y selección] --> L
    E --> P[Guardado por revisión e historial]
    P --> DB[(Tablas exclusivas del diseñador)]
```

El reproductor aplica el mismo instante central a todas las instancias. La búsqueda binaria selecciona el fotograma según sus tiempos reales. Las instancias pueden repetir el ciclo del recurso durante su duración visual. Pausar mantiene el instante; detener vuelve a cero. El lienzo usa nearest-neighbor y posiciones normalizadas, sin metros, cargas ni parámetros de disparo.

La biblioteca puede mostrar el GIF original al pasar el cursor; esa vista rápida no participa en la simulación. Repetir el mismo recurso en una composición reutiliza sus atlas en memoria. Cambiar de composición descarta recursos no necesarios. Los presupuestos limitan el uso de memoria estimado; no garantizan igual rendimiento en todo dispositivo. No se declara un benchmark de 240 efectos simultáneos.

La administración sigue Blade/Alpine. Estado, reloj, renderizado, biblioteca, validación y persistencia son módulos separados. Las interacciones continuas no generan peticiones por fotograma. Solo guardados y operaciones explícitas llegan a Laravel. Se conservan los 16 recursos como entradas independientes, incluidas las variantes `(1)`.

## Consecuencias

- Requiere Imagick para nuevas cargas, sin instalar un decodificador JavaScript adicional.
- Atlas privados adicionales ocupan disco; se necesita incluir ese directorio en respaldos junto con las tablas.
- Los límites rechazan GIF que requieran procesamiento excesivo y muestran un error recuperable.
- Validación, policies, claves foráneas, transacciones, revisiones y UUID idempotentes protegen las composiciones.
- Las relaciones opcionales con eventos y paquetes son de consulta. Ningún servicio del diseñador registra movimientos de almacén ni cambia preparación física.
- El modo presentación continúa autorizado. Un enlace de cliente externo requeriría un contrato de publicación separado.

## Segunda etapa: MP4/WebM

Se consideran dos opciones, pendientes de prototipo y medición: captura del Canvas y codificación en el navegador, o renderizado y codificación en un proceso de servidor. La primera exigiría verificar capacidades y contenedores en los navegadores objetivo, duración, pérdida de fotogramas y memoria. La segunda agregaría una dependencia de codificación, trabajos aislados, límites de CPU/disco, colas y gestión de archivos temporales.

La decisión de formato y motor queda pendiente de esos ensayos. La entrega actual no presenta un botón de exportación sin implementación. No incluye audio, control de dispositivos ni ejecución física de espectáculos.

## Estándares aplicados

TejuinoLabs core (principios, seguridad, concurrencia, errores y pruebas), workflow de nueva funcionalidad y normas Laravel: `LAR-DB-001`, `LAR-SEC-001`, `LAR-MIG-001`. Se mantuvo la arquitectura existente y se ensayó el esquema con MySQL InnoDB además de SQLite.
