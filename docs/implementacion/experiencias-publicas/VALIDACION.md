# Validación y entrega local

Cierre: 1 de enero de 2027. Entorno verificado: PHP 8.5.10, Laravel 12.53, Livewire 4.2, Vite 7.3.8, SQLite desechable para HTTP/funcionalidad y MySQL de Herd exclusivamente local para la migración aditiva. No se desplegó a producción.

## Resultados ejecutados

| Verificación | Resultado |
| --- | --- |
| Experiencias, showcase, organizador comercial, flujo público y todo `tests/Feature/Packages`, incluyendo el PDF aportado | 89 pruebas / 807 aserciones correctas |
| Regresión afectada final: experiencias, showcase y contenido de productos | 38 pruebas / 425 aserciones correctas; incluye pruebas compartidas con el conjunto anterior |
| Pruebas JavaScript unitarias de contenido y analítica del organizador | 6 correctas |
| Recorrido `tests/Browser/experiences-e2e.mjs` | Correcto en Chrome real, sin excepciones JavaScript de consola |
| Laravel Pint sobre PHP modificado del módulo | Correcto |
| Sintaxis JavaScript y `git diff --check` | Correctos |
| Compilación Vite temporal y pública local | Correctas; aviso de tamaño del paquete JS principal existente |

Verificación final después de incorporar variantes de imagen y ampliación del respaldo: 20 pruebas / 210 aserciones correctas de experiencias y showcase. Estos casos se superponen con los conjuntos anteriores; los recuentos no deben sumarse como pruebas únicas.

Las pruebas verifican creación/edición, categorías múltiples, modalidades de precio, publicación sin foto propia, respaldo ilustrativo, privacidad de borradores, publicación explícita, revisiones obsoletas, permisos independientes y protección de la ruta heredada. Cubren PDF publicado/no publicado, sustitución sin borrar el archivo anterior, videos MP4 locales auténticos y reemplazo por enlace, archivo y bloqueo de cambios de vínculo cuando hay historial. Las regresiones existentes comprueban instantáneas de solicitudes, cotizaciones, contratos, versiones y preparación real.

## Auditoría visual e interacción

El recorrido real usa exclusivamente nombres, ofertas, gráficos y videos sintéticos. No descarga contenido de proveedores. Cubre:

- Catálogo, categorías activas, filtro por identificador público y comparación de dos experiencias.
- Detalle y ampliación de fotografías; navegación al organizador con el paquete ya seleccionado.
- Gestor administrativo y selector de la biblioteca existente.
- Carga real de MP4 por XHR, asociación de otro video existente, guardado de borrador, publicación explícita y lectura de metadatos del video servido localmente.
- Vista previa privada con los mismos componentes públicos y anchura de teléfono.
- Anchos de 320, 390, 430, 768, 1024 y 1440 px, sin desbordamiento horizontal del documento. Una, dos y tres columnas según espacio.
- Texto de los elementos principales duplicado realmente en tamaño, teclado Enter para categorías y Escape para cerrar la fotografía ampliada.
- Conservación de movimientos, asignaciones, saldos, surtidos y artículos físicos del fixture.

[Evidencia agregada](evidencia/resultado.json). Capturas: [escritorio](evidencia/escaparate-escritorio.png), [teléfono](evidencia/escaparate-390.png), [tableta](evidencia/escaparate-768.png), [detalle](evidencia/detalle-escritorio.png), [administración](evidencia/administracion-escritorio.png), [administración móvil](evidencia/administracion-390.png), [editor](evidencia/editor-escritorio.png), [configuración](evidencia/configuracion-escritorio.png), [vista previa privada](evidencia/vista-previa-privada-telefono.png) y [video subido](evidencia/video-subido.png).

Las fuentes y reproductores externos se bloquearon en el navegador de pruebas; los iconos tipográficos de la plantilla administrativa pueden aparecer como texto en las capturas. Las imágenes de celebración de las capturas son ilustraciones geométricas de QA, claramente rotuladas; no se insertaron en el catálogo real. El video es una pantalla de color sin audio, generado solo para probar el formato y el reproductor. No se agregó transcodificación de video; la reproducción de archivos de usuarios depende también de sus códecs y del navegador.

## Migración local y preservación

Antes de aplicar únicamente `2027_01_27_000001_add_experience_editorial_details.php` se verificó URL `.test`, MySQL por loopback y ausencia de URL remota de conexión. Se guardó un respaldo de esquema/datos en un directorio privado fuera del repositorio, con archivos de permisos restrictivos. Después se compararon todas las filas y columnas originales de 133 tablas operativas/comerciales: permanecieron iguales. No se publicaron ni se recapturaron experiencias reales.

La migración ya está aplicada en Herd y los assets públicos están compilados. Los datos sintéticos se limitaron a bases y almacenamiento temporales. No se regeneraron claves, no se ejecutaron workers ajenos, no se creó un servicio de producción. Los microcommits de la entrega se generan únicamente a solicitud expresa del usuario.

## Límites reales y comprobaciones pendientes

No se certificaron navegadores Safari/Firefox, lectores de pantalla ni dispositivos físicos iPad/Android. Se verificaron tamaños equivalentes en Chrome, teclado, foco y texto ampliado; esto no constituye una certificación WCAG completa ni una medición Lighthouse de campo.

Al intentar inicialmente ejecutar en conjunto los antiguos scripts de navegador con `node --test`, seis harnesses no pudieron iniciar Chrome o escuchar sus puertos por las restricciones del sandbox (`EPERM`). No se interpretaron esos fallos de infraestructura como verificaciones aprobadas. Se ejecutaron aparte las seis pruebas unitarias válidas y el recorrido nuevo completo con Chrome y servidor loopback autorizados; los harnesses históricos con fixtures propios no se certifican como ejecutados correctamente en esta entrega.

Para que el escaparate real muestre fotografías de celebraciones y un PDF descargable, un administrador debe seleccionar/cargar material autorizado y decidir su publicación. No se sustituyó contenido existente por imágenes o descripciones inventadas. Los vínculos operativos con historial conservan su identidad y no se pueden reasignar desde un cambio editorial ordinario. El PDF generado anterior se conserva como endpoint de compatibilidad, separado de la descarga editorial nueva.
