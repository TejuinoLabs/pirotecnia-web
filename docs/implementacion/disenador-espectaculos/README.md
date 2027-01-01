# Diseñador de espectáculos

Implementación del editor artístico del panel, con Laravel 12, Alpine y Canvas 2D. Acceso: **Diseño artístico → Diseñador de espectáculos**, `/panel/show-designer`.

## Uso

1. Crear un diseño vacío, duplicar uno existente o elegir una plantilla.
2. Agregar efectos desde la biblioteca con clic o arrastrándolos al escenario o a una pista.
3. Seleccionar sus orígenes o bloques. Mayús agrega a la selección. Arrastrar mueve; el asa rosa gira. Propiedades permite introducir posición, anclaje, escala, rotación, opacidad, orden, inicio y duración.
4. Distribuir, centrar, espaciar, reflejar, agrupar o bloquear la selección. Los bloques coincidentes de una misma pista ocupan filas distintas.
5. Reproducir, pausar, detener, cambiar velocidad, activar bucle o desplazar el cabezal. El estado se guarda tras una pausa de edición; también existe guardado manual.
6. Abrir **Pantalla completa de edición** para trabajar con biblioteca, importación, propiedades y timeline en toda la pantalla. **Presentación** oculta las herramientas sobre el mismo editor y permite volver sin detener la reproducción. La URL independiente conserva autenticación y permisos; no crea un enlace público.

La escala y las coordenadas son exclusivamente gráficas. La representación es artística e ilustrativa. Relacionar un evento o paquete permite consultar sus productos; editar el diseño no asigna ni consume materiales.

Biblioteca, propiedades y línea de tiempo se pueden ocultar por separado. Sus preferencias, el zoom y la cuadrícula se conservan localmente por usuario y no generan revisiones. Véase el [refactor de pantalla completa](PANTALLA_COMPLETA.md).

## Biblioteca extensible

Los **16 archivos proporcionados** se incluyen en `resources/show-effects/`, con manifiesto `catalog.json`. Se conservan seis calibres de bomba, seis variantes `(1)`, un candil y tres cakes como recursos independientes. No se elimina una variante por coincidir su contenido con otro archivo. Cada recurso conserva dimensiones lógicas, fotogramas y duración propios; los recortes internos de PNG no cambian su tamaño ni anclaje.

**Agregar GIF** carga uno o varios archivos nuevos desde el panel. Cada recurso permite nombre, categoría, producto opcional, anclaje, escala inicial y activo/inactivo. Los iniciales son genéricos; la asociación con productos se decide explícitamente. No se inventan archivos para calibres o candiles que no se proporcionaron.

Los archivos originales son inmutables para preservar diseños históricos. Para otra animación se carga otro recurso. Desactivar uno evita nuevas instancias y conserva las existentes. **Preparar biblioteca inicial** procesa cada archivo por separado, muestra avance y permite retomar sin duplicar los iniciales ya reconocidos por nombre, categoría y contenido.

## Persistencia y recuperación

La migración `2027_01_25_000001_create_show_designer.php` agrega seis tablas: `product_visual_effects`, `show_designs`, `show_design_tracks`, `show_design_items`, `show_design_versions` y `show_design_templates`. No agrega columnas a ventas, eventos, productos ni existencias.

Pistas e instancias están normalizadas. Configuración visual, manifiestos de fotogramas, instantáneas de versiones y plantillas usan JSON. Cada guardado bloquea el diseño, compara `expected_revision` y registra una nueva revisión en la misma transacción. `request_id` permite recuperar la misma operación ante pérdida de respuesta. Una revisión obsoleta devuelve 409 y conserva el borrador del navegador; sobrescribir requiere una decisión explícita en el editor. Restaurar crea una revisión nueva en borrador; no elimina el historial.

El borrador local está separado por usuario y diseño. Contiene composición visual y la solicitud pendiente congelada; no guarda tokens ni datos de pago. Deshacer/rehacer conserva hasta 60 estados durante la sesión. Las plantillas y duplicados reciben identificadores nuevos y no heredan vínculos con eventos o paquetes.

## Permisos y operación

- `shows.view`: consultar diseños y recursos. El acceso a diseños vinculados también exige acceso al evento o paquete.
- `shows.manage`: crear y editar, además de `shows.view`.
- `shows.approve`: aprobar, además de los permisos de edición.
- `shows.effects.manage`: administrar recursos, además de `shows.view`. Asociar productos exige `products.view`.

La migración incorpora los permisos a administradores/root ya configurados siguiendo la convención existente. Otros roles se configuran desde autorización. Las rutas usan sesión web, CSRF y validación del servidor. Archivos y miniaturas quedan en almacenamiento privado, accesibles mediante controladores autorizados. No se agrega un contrato móvil.

Se necesita Imagick para **procesar nuevos GIF** y GD para miniaturas de composiciones. Ambos estaban disponibles en Herd durante la validación. No se agregaron dependencias Composer/npm. Si falta Imagick se informa la indisponibilidad, sin fingir que la carga concluyó.

Límites iniciales: GIF de 5 MiB, 1024 × 1024, 1200 fotogramas, 10 minutos visuales, 80 millones de píxeles lógicos acumulados y 40 millones de píxeles fuente. El procesamiento verifica tiempo entre fotogramas (18 s), usa límites de memoria/mapa/disco de ImageMagick y limita los atlas a 48 millones de píxeles. No es un timeout de aislamiento de proceso: un fotograma individual depende además de los límites de PHP/ImageMagick. Los diseños admiten 16 pistas, 240 instancias y una hora visual; la caché del reproductor limita la estimación de atlas decodificados a 192 MiB. Un exceso se informa para reducir recursos antes de reproducir.

## Entrega y recuperación operativa

La instalación realizada corresponde únicamente a Herd local. En otro entorno se debe respaldar, ensayar la migración sobre el motor objetivo y ejecutar únicamente la migración autorizada. Los GIF iniciales pueden prepararse desde la interfaz. No hay despliegue automático ni cambios de claves o credenciales.

La migración inversa elimina las seis tablas del diseñador y pierde sus diseños: requiere respaldo y autorización. Retiene los nombres de permisos siguiendo el patrón del proyecto. Para deshabilitar temporalmente el acceso se retiran los permisos del módulo; no es necesario eliminar sus datos.

La exportación MP4/WebM queda evaluada para una segunda etapa en el [ADR](../../adr/2026-12-31-disenador-espectaculos-fotogramas.md). Validación y límites de evidencia: [VALIDACION.md](VALIDACION.md).

## Constructor audiovisual

El [Constructor de efectos visuales y sonoros](../constructor-efectos/README.md) amplía la biblioteca con recursos procedurales, audio y composiciones versionadas, conservando los GIF existentes y el mismo motor del espectáculo.
