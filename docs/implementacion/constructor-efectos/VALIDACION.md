# Validación del constructor

Fecha: 31 de diciembre de 2026. Entorno: PHP 8.5.10, Laravel 12.53, Chrome headless local, FFmpeg/ffprobe 9.0.2, GD e Imagick. No se desplegó a producción.

## Comprobaciones ejecutadas

| Comprobación | Resultado |
| --- | --- |
| `php artisan test tests/Feature/Shows` | 16 pruebas, 269 aserciones correctas |
| `node --test tests/Browser/effect-engine.test.mjs tests/Browser/show-designer.test.mjs tests/Browser/show-workspace.test.mjs` | 30 pruebas correctas |
| `tests/Integration/EffectBuilderMysqlTest.php` en MySQL desechable | 1 prueba, 14 aserciones correctas; dos escritores concurrentes producen una versión nueva y un conflicto |
| `effect-builder-e2e.mjs` | Recorrido real completo en Chrome, sin excepciones de consola |
| `show-designer-e2e.mjs` | Regresión del diseñador y GIF, guardado, recarga y presentación correcta |
| `show-workspace-e2e.mjs` | Regresión de fullscreen nativo y alternativo, importación, atajos, propiedades, preferencias y presentación correcta |
| Laravel Pint sobre los archivos PHP del módulo | Correcto después de formatear el auxiliar del worker de pruebas |
| `npx vite build` | Compilación correcta; Vite avisa del tamaño del paquete JS principal |

Las pruebas PHP cubren autorización, límites, configuración numérica canónica, originales de audio privados, importación WAV/MP3/OGG, versiones inmutables, reintentos idempotentes, conflictos, referencias históricas, favoritos individuales y procesamiento real de exportaciones. Verifican transparencia PNG/GIF y rechazo de fotogramas inválidos; una exportación fallida no se ofrece como descarga terminada. El presupuesto gráfico se verifica por superposición temporal, permitiendo escenas pesadas consecutivas que respetan el límite.

Las pruebas JavaScript verifican los 16 presets visuales y ocho sonoros, determinismo por semilla e instante, edición sonora sin alterar el original, conversión PCM/WAV, limpieza de fuentes al pausar/desplazar/cambiar velocidad, límites de mezcla, ZIP y caché de dependencias/memoria.

## Recorrido en navegador

Se crearon recursos procedurales con versiones, sonido sintetizado editado y una composición con capas desfasadas. Se reprodujo audio mediante Web Audio, se importaron WAV e imagen PNG, y se guardó la imagen durante la previsualización para comprobar la vida útil del bitmap. Se exportaron y descargaron archivos GIF, ZIP de PNG y WAV mediante trabajos reales en una cola SQLite desechable.

Se agregaron seis tipos de recursos al diseñador, se persistieron ganancia y silencio por instancia y se abrió el constructor dentro del fullscreen nativo. Al volver se conservaron el reloj y el documento del espectáculo. También se comprobaron favoritos, formas de onda, texto al 200 % y anchos de 1600, 820 y 390 px sin desbordamiento horizontal. Las pruebas bloquearon fuentes/redes externas y silenciaron únicamente el proceso de Chrome de pruebas; no modificaron el volumen del sistema.

La evidencia está en [evidencia/resultado.json](evidencia/resultado.json), con capturas y archivos multimedia generados exclusivamente con datos sintéticos. Los recorridos comprobaron que los indicadores y saldos de inventario permanecieran iguales.

## Habilitación local y preservación

Antes de ejecutar únicamente la migración aditiva del constructor en Herd se verificaron URL `.test`, conexión MySQL por loopback y ausencia de URL remota de conexión. Se respaldaron datos originales en archivos privados con permisos restrictivos fuera del repositorio. Después se compararon todas las columnas y filas originales de 133 tablas operativas y del diseñador: permanecieron iguales. Los 18 GIF locales existentes continuaron disponibles; las seis variantes con sufijo `(1)` conservan sus identidades independientes.

Se compiló el paquete público local. Se inició un worker temporal, limitado a una hora y exclusivamente a `show-effects`, después de validar nuevamente la conexión local, las tablas y el tiempo de visibilidad de la cola. Para sesiones posteriores se usa el comando documentado en el README. No se instaló un servicio del sistema ni un proceso de producción.

## Alcance de la evidencia

No se certificaron Safari, Firefox, lectores de pantalla ni un rendimiento constante en todos los dispositivos. Los límites de partículas, dependencias, memoria y exportación contienen el trabajo; no constituyen una garantía de FPS. La transformación independiente de tono y tiempo puede generar textura granular. La exportación WebP animada permanece evaluada y pendiente, sin ofrecerse como función terminada.

Se aplicaron las normas centrales de TejuinoLabs, el flujo de nueva funcionalidad y las reglas Laravel de arquitectura, seguridad, datos, migraciones, colas y pruebas. No se añadieron dependencias, no se modificaron contratos móviles ni se generaron commits de esta entrega.
