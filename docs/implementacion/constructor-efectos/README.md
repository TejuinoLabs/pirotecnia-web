# Constructor de efectos visuales y sonoros

Acceso: **Diseño artístico → Constructor de efectos** (`/panel/show-designer/builder`). También se abre desde la barra del diseñador normal o en pantalla completa, sin abandonar el espectáculo.

## Crear y reutilizar

- **Visuales** ofrece 16 presets editables: peonía, crisantemo, palmera, sauce, anillo, doble anillo, cometa, destellos, cracker, estroboscópico, lluvia luminosa, cascada, fuente, chispero, abanico y múltiples estallidos.
- **Sonidos** ofrece ocho puntos de partida digitales con osciladores, ruido con semilla, envolvente, filtro, barrido de frecuencia y pulsos. No se usan grabaciones externas ni servicios de IA.
- **Composiciones** combina hasta 12 capas visuales/sonoras, con inicio, duración, repetición, nivel y transformaciones. Se calcula la duración a partir del final de las capas. Una capa desactivada conserva su lugar temporal para no desplazar las demás.
- **Biblioteca** permite buscar, filtrar por tipo/categoría, marcar favoritos, abrir, duplicar y archivar versiones. Los favoritos identifican una versión concreta. El filtro de favoritos puede recuperar versiones anteriores aunque exista una más reciente.

Los recursos son GIF, visual procedural, imagen estática, audio importado, audio sintetizado o composición audiovisual. Los GIF existentes mantienen identificadores y archivos: no necesitan importarse otra vez.

La previsualización tiene reproducción, pausa, reinicio, navegación temporal, zoom, transparencia y volumen general. La semilla fija permite reconstruir las partículas y el ruido en cualquier instante. Las propiedades son exclusivamente gráficas y digitales; no describen instalación, cargas ni disparo de productos.

## Importación y audio

Se admiten GIF de hasta 5 MiB con los límites anteriores del diseñador; imágenes PNG/JPEG/WebP estáticas de hasta 1024 × 1024 y 5 MiB; audio MP3/WAV/OGG de hasta 20 MiB y 60 segundos, uno o dos canales y hasta 96 kHz de origen.

El servidor comprueba la cabecera y analiza el audio con ffprobe, forzando el formato esperado y restringiendo los protocolos. FFmpeg produce una copia PCM16 mono de 22050 Hz para la reproducción. El archivo original se conserva intacto en almacenamiento privado, junto con metadatos y forma de onda. No se aceptan enlaces externos de audio.

Recorte, volumen, normalización de pico, fades, tono, velocidad, repetición y silencio se guardan como configuración no destructiva. El DSP del navegador aplica los mismos ajustes a la previsualización y a la exportación WAV. El cambio independiente de tono/tiempo usa ventanas superpuestas; está orientado a efectos cortos y puede producir textura granular. No se presenta como un editor de masterización musical.

El contexto de audio audible se crea/reanuda al pulsar reproducción. Cambiar el cabezal, pausar, reiniciar o variar velocidad detiene las fuentes anteriores y reconstruye los desplazamientos necesarios. La mezcla tiene volumen general inicial de 25 %, compensación por superposición y compresor digital; no modifica el volumen del sistema ni representa niveles acústicos calibrados.

## Versiones e integración

**Guardar nueva versión** crea otro identificador y conserva los archivos y configuraciones anteriores. Los espectáculos y las capas apuntan al identificador exacto de la versión utilizada. Los cambios de un recurso no actualizan escenas existentes automáticamente. Las ediciones simultáneas verifican `base_version`; un conflicto conserva la captura y solicita abrir la versión reciente.

Duplicar crea una familia independiente. Archivar impide nuevas selecciones normales sin borrar referencias históricas. Los archivos compartidos por versiones son inmutables; no hay una operación de borrado físico en esta entrega.

Desde el diseñador se agregan todos los tipos al escenario o timeline. Las animaciones procedurales se renderizan directamente, sin convertirlas a GIF. Cada instancia conserva posición, rotación, escala, anclaje, opacidad y tiempos; las sonoras/combinadas agregan volumen y silencio propios. **Reemplazar selección** conserva las propiedades de escena y exige compatibilidad entre el grupo visual y el grupo exclusivamente sonoro.

El constructor integrado vive dentro del contenedor fullscreen. Pausa el espectáculo en su instante actual mientras se edita el recurso y retoma la reproducción si estaba activa al cerrar. Guardar un recurso no lo inserta automáticamente: queda seleccionado en la biblioteca para agregarlo al cabezal. El modo presentación del espectáculo sigue separado y reproduce la misma composición audiovisual.

## Exportación

Guardar la configuración editable es independiente de exportar archivos. Para exportar se usa una versión guardada:

- **GIF**: imagen animada; paleta y transparencia limitadas por el formato GIF.
- **Secuencia PNG**: ZIP con fotogramas PNG y transparencia completa.
- **WAV**: mezcla sonora PCM16 mono.

GIF no contiene audio. Resoluciones iniciales: 128, 256 o 512 px; 1–30 FPS, hasta 240 fotogramas y 16 millones de píxeles acumulados por exportación visual. El navegador prepara los fotogramas con el motor común y los entrega en un ZIP; el servidor valida cada imagen, elimina metadatos al reescribirla y procesa el archivo final en cola. Los fotogramas no se guardan en la base de datos. El estado distingue en cola, procesando, lista y fallo, con descarga privada.

Se permite un máximo de tres exportaciones pendientes por usuario. Un trabajo tiene un intento, timeout de 60 segundos y presupuesto interno de procesamiento; un fallo se muestra y conserva la configuración original para solicitar otra exportación con ajustes menores.

### Worker necesario

La cola es `show-effects`, sobre la conexión de cola `database`, y debe utilizar la misma conexión de datos que el diseñador para confirmar registro y encolado atómicamente. Ejecutar en el entorno autorizado:

```bash
php artisan queue:work database --queue=show-effects --sleep=1 --tries=1 --timeout=60
```

El worker se administra como los demás procesos de Laravel. En producción requiere la autorización y el procedimiento de despliegue del proyecto; no se despliega ni instala un servicio de producción como parte de esta entrega. No ejecutar workers de otras colas para procesar estos archivos. Los binarios pueden indicarse mediante `SHOW_EFFECTS_FFMPEG` y `SHOW_EFFECTS_FFPROBE`; se detectan también ubicaciones locales habituales. Se necesita ZIP/GD para PNG/WAV e Imagick para GIF.

El soporte de exportación WebP animado se evalúa en el [ADR](../../adr/2026-12-31-biblioteca-audiovisual-versionada.md); no se anuncia un exportador WebP terminado.

## Permisos y migración

Se reutilizan `shows.view`, `shows.manage` y `shows.effects.manage`. Consultar recursos requiere vista; crear, editar versiones, importar, archivar y exportar requiere administración de efectos. Asociar un producto exige `products.view`. Los eventos, almacén, ventas y preparación no reciben escrituras del constructor.

La migración aditiva `2027_01_26_000001_extend_show_effects_multimedia.php` amplía el recurso existente, añade volumen/silencio opcionales a las instancias y crea tablas de archivos, componentes, exportaciones y favoritos. No modifica precios, existencias ni contratos móviles. Debe ejecutarse antes de habilitar los tipos nuevos. El rollback elimina las nuevas configuraciones y relaciones: requiere respaldo y autorización, no es una forma de desactivar el módulo.

[Arquitectura y contrato interno](ARQUITECTURA.md) · [Validación](VALIDACION.md).
