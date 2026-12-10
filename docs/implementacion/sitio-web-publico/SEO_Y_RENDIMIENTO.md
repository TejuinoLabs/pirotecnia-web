# SEO técnico, rendimiento y privacidad

> Actualización del administrador, 2026-12-08: [CMS, segunda iteración](CMS_ITERACION_2.md). El sitio ahora lee una revisión publicada independiente del borrador; aprobación y publicación son acciones distintas. Los resultados fechados el 2026-12-07 corresponden a la primera iteración.

Fecha: 2026-12-07. Estado: EN_VALIDACION; SEO integrado y comprobaciones automatizadas locales aprobadas; aceptación/despliegue pendientes. No se afirman métricas de campo ni cambios en indexación real.

## SEO por superficie

| Superficie | Criterio |
| --- | --- |
| Inicio | Título/descripción institucionales, canonical del dominio configurado, `lang=es-MX`, un h1 y jerarquía coherente. |
| Documento legal aprobado | Título/descripción y canonical propio; texto editorial publicado. |
| Documento legal pendiente | Sin texto de plantilla ni datos no verificados; noindex, respuesta temporal explicativa y fuera del sitemap. |
| Sitemap XML | Solo URLs institucionales canónicas y documentos aprobados; no usuarios, IDs de eventos, contratos con token, medios privados ni rutas operativas. |
| Robots | No facilitar rastreo de administración/API/documentos de cliente; declarar sitemap. Robots no es mecanismo de autorización. |
| Compartir | Open Graph/Twitter con título, descripción e imagen de identidad; no portafolio de terceros ni afirmación ficticia. |
| Datos estructurados | Identidad institucional y contacto confirmado. Omitir dirección, horarios, rating, certificaciones, años, coordenadas, alcance, precios o disponibilidad no verificados. |
| Compatibilidad | `/catalogo` redirige a sección institucional; rutas legales se conservan; documentos por token mantienen sus reglas independientes. |

La URL canónica se deriva de configuración confiable, no de un Host enviado arbitrariamente por el visitante. El editor de SEO no debe permitir insertar JSON-LD/HTML/JavaScript libre. Las cadenas se escapan/serializan con las herramientas Laravel. Los datos internos de auditoría/evidencia de autorización no forman parte de metadatos públicos.

## Imágenes y videos

Se admiten medios previamente revisados. Las imágenes requieren texto alternativo descriptivo, categoría/contexto y dimensiones/proporción previsibles. Carga diferida fuera del primer viewport; el medio principal no se retrasa de forma que el titular dependa de él. La arquitectura contempla JPEG/PNG/WebP/AVIF y MP4/WebM según validación real de MIME; no implica conversión automática a todos los formatos.

No se añaden dependencias de conversión de video ni procesadores remotos. `WebsiteContentService::storeMedia` redecodifica imágenes válidas de hasta 24 megapíxeles y las guarda como WebP a calidad 82, con lado máximo de 2400 px, eliminando metadatos del original al generar un nuevo recurso. Admite entradas JPEG/PNG/WebP/AVIF según soporte de GD; exige procesamiento WebP habilitado. El límite de subida es 20 MiB. Se generan variantes WebP de 640 y 1280 px cuando el original optimizado es mayor; `PublicWebsiteService::mediaSrcset` proyecta las variantes existentes y Blade utiliza srcset/sizes y dimensiones guardadas. La ruta pública admite exclusivamente `?w=640` o `?w=1280` para esas variantes; los tamaños arbitrarios se rechazan. Se corrige la orientación EXIF de entradas JPEG y no se genera AVIF de salida. Videos MP4/WebM se guardan sin transcodificar, hasta 20 MiB; conviene preparar tamaño/compresión apropiados antes de subirlos. El navegador no debe descargar videos automáticamente solo para cargar la página.

Los medios editoriales están en disco privado `website-media/` y se entregan a través de una ruta que comprueba publicación. No se reutilizan las URLs firmadas de archivos operativos para galería. La descarga exige estado publicado, confirmación/evidencia, ruta UUID del directorio editorial y archivo existente; las respuestas llevan MIME real, nosniff y Cache-Control público max-age=0 must-revalidate. Las pruebas deben comprobar que archivar impide nuevas descargas; las copias ya obtenidas por terceros no pueden revocarse de sus dispositivos.

## Assets y fuentes

Entradas Vite independientes para CSS/JS del sitio, sin cargar todos los módulos administrativos, Bootstrap CDN ni Material Symbols/Google Fonts para poder mostrar la navegación. Se reutiliza el pipeline instalado sin actualizar versiones por el rediseño. Se prioriza la pila de fuentes del sistema y estilos de alcance público. Evitar dependencias remotas innecesarias reduce transferencias, fallos de terceros y filtración de solicitudes.

`WebsitePageController` genera index/legales/sitemap/robots; el parcial Blade `public-site.partials.seo` representa los metadatos. Dominio canónico confirmado en `config/public-website.php`: `https://pirotecniasanrafael.com`. El JSON-LD utiliza Organization y datos confirmados, sin ratings, coordenadas o dirección inferida.

## Validación y límites

Verificar build, respuestas HTTP, estructura de sitemap/robots/metadatos, imágenes rotas, consola, desbordamientos, foco y movimiento reducido. Las capturas antes/después comparan dimensiones equivalentes y distinguen producción remota de implementación local.

Core Web Vitals requiere medición apropiada de carga/interacción/estabilidad; no se reportarán LCP, INP, CLS ni un puntaje Lighthouse inventado. Una reducción de JS o una captura sin overflow no constituye por sí sola una medición de campo. La respuesta desde internet, CDN, caché, imágenes finales del propietario y dispositivos reales quedan sujetos al despliegue y medición posteriores.

Pendientes de revisión de contenido: documentos legales, imagen de compartir institucional si se cambia la imagen original, metadatos específicos y textos de medios. No se envía sitemap a proveedores ni se configura Search Console en este encargo.


La imagen Open Graph predeterminada es un gráfico institucional original de 1200×630. Si se publica una imagen SEO propia desde el CMS, el metadato utiliza sus dimensiones reales y su descripción aprobada; no anuncia dimensiones fijas que no correspondan al recurso.


## Versionado editorial (2026-12-08)

La proyección pública carga las revisiones publicadas con eager loading. No consulta borradores ni serializa aprobadores, evidencia o historial. Los medios públicos llevan `v` de la revisión publicada (incluidos Open Graph y srcset); los IDs de revisiones anteriores se rechazan al cambiar la publicación. La ruta compatible sin `v` sirve únicamente el medio vigente. La vista previa y medios históricos exigen `settings.manage`, `noindex` y `private, no-store`. Un guardado del borrador no retira ni reemplaza el recurso público. No se agregan paquetes frontend ni se carga la entrada administrativa en el sitio institucional.
