# Imágenes de las tarjetas del POS

Cambio local del 21 de diciembre de 2026. La foto principal conserva su proporción y nitidez (`contain`); una copia decorativa, ampliada con `cover` y blur de 16 px, ocupa todo el ancho detrás de ella. El marco recorta el desenfoque y mantiene el tamaño definido por las preferencias del POS, incluida la vista de lista y la búsqueda con teclado. La capa decorativa está oculta a lectores de pantalla. Ambas capas reutilizan la misma URL; no se genera otra variante para el fondo. Los productos sin foto siguen sin reservar ese espacio, y los fallos mantienen «Reintentar foto».

Las imágenes privadas del catálogo del POS ahora se entregan como miniaturas WebP de hasta 640 × 480, calidad 76, sin ampliar originales pequeños. Se respeta la orientación EXIF de JPEG y la transparencia. El original permanece intacto, con sus descargas originales. Se usa GD ya disponible; no se instalaron dependencias. Las URL externas conservan su comportamiento: no se descargan ni transforman archivos remotos desde el servidor.

Las miniaturas se guardan en `admin-media/thumbnails/{media-id}/`, dentro del almacenamiento privado. La clave distingue el archivo de origen, su tamaño, modificación y versión de transformación. La escritura se publica mediante rename atómico para evitar servir archivos a medio escribir. La autorización del producto y la existencia del original se comprueban antes de servir cualquier derivado, incluso si existe en caché; la respuesta se marca explícitamente privada y no-store. La purga de medios sin referencias retira también sus miniaturas.

Una imagen ya pequeña, un resultado que no reduzca peso, una falta de GD/WebP, un error de conversión o una imagen que exceda el presupuesto de memoria conservan la entrega original. No se ejecutaron migraciones, conversiones masivas ni cambios en producción.

## Verificación

- 25 pruebas PHP / 251 aserciones aprobadas: incluye compresión real, caché, conservación del original, orientación EXIF vertical, acceso autenticado y archivo eliminado. [Salida](evidencia/phpunit.txt).
- 295 pruebas JavaScript aprobadas. [Salida](evidencia/javascript.txt).
- Chrome en 1366, 1024 y 390 px: capa blur/cover, foto contain, ancho completo, decorado accesible, ausencia de huecos y sin desbordamiento horizontal. Imágenes sintéticas, sin excepciones JavaScript. [Resultado](evidencia/fotos.json).
- Medición sintética: JPEG de 246,923 bytes → WebP de 59,214 bytes, reducción del 76 %, 640 × 320. Es una muestra; la reducción depende del original. [Medición](evidencia/compresion.json).
- Pint, build Vite y `git diff --check` aprobados. Permanece la advertencia existente del tamaño del bundle principal.

Capturas: [móvil](evidencia/390-fotos.png), [tablet](evidencia/1024-fotos.png), [escritorio](evidencia/1366-fotos.png).

Se aplicaron AGENTS.md, los estándares centrales de TejuinoLabs de Laravel para UI, pruebas y datos/seguridad, y la skill laravel-expert. Se reutilizaron AdminMediaService, el endpoint autenticado del POS y la infraestructura de pruebas existente.
