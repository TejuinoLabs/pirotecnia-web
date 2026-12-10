# Contenido público y publicación

> Actualización del administrador, 2026-12-08: [CMS, segunda iteración](CMS_ITERACION_2.md). El sitio ahora lee una revisión publicada independiente del borrador; aprobación y publicación son acciones distintas. Los resultados fechados el 2026-12-07 corresponden a la primera iteración.

Fecha: 2026-12-07. Estado: EN_VALIDACION; interfaz y persistencia implementadas, sin publicación en producción.

## Información confirmada

| Dato | Fuente | Tratamiento |
| --- | --- | --- |
| Nombre Pirotecnia San Rafael | Encargo e identidad existente | Identidad institucional. |
| Contacto 3121034666 | Confirmación del propietario para este sitio | Contacto institucional; el número 3121769109 se autorizó para la presentación del software y no se sustituye automáticamente por él. |
| Fotografías/videos cargables desde panel | Respuesta del propietario | Publicación explícita con revisión de derechos, no importación de archivos operativos. |
| Dirección, correo, horarios y redes | No confirmados en este encargo | Ocultos en sitio; pendientes de configuración/verificación en panel. |
| Años, certificaciones, colaboradores, testimonios actuales | Sin respaldo aportado | No se publican de forma predeterminada. |

## Criterio editorial

Español natural de México, con una voz cálida y sobria. La portada habla del momento de la celebración; la información técnica administrativa se queda en el panel. Los textos predeterminados no afirman años de experiencia, volumen de eventos, testimonios, certificaciones, cobertura geográfica ni seguridad absoluta.

Los mensajes de responsabilidad deben indicar revisión del lugar, condiciones y autorizaciones antes de acordar un servicio; no son instrucciones de uso o manipulación. Evitar “100% seguro”, “sin riesgo”, “permisos incluidos” o disponibilidad garantizada. No usar “ruta comercial”, “enfoque operativo”, “listo para vender”, “apartado de inventario” ni terminología interna frente al visitante.

## Secciones

| Sección | Contenido permitido | Ausencia de configuración |
| --- | --- | --- |
| Inicio | Titular/subtítulo y medio de portada aprobado | Composición abstracta de identidad; no fotografía sintética atribuida a la empresa. |
| Nosotros | Descripción institucional y relato comprobable | Descripción breve sin antigüedad o historia inventada. |
| Eventos | Piezas editoriales autorizadas con descripción pública | Orientación institucional, no precios/fechas/clientes operativos. |
| Galería | Imágenes/videos aprobados, categoría y texto alternativo | Estado vacío sin fotos ajenas ni trabajos de demostración. |
| Seguridad y responsabilidad | Contexto de revisión profesional/autorizaciones | Texto general sin garantía absoluta ni certificación. |
| Preguntas frecuentes | Preguntas/respuestas revisadas | Solo contenido editorial permitido; no política comercial inventada. |
| Contacto | Canales confirmados, horarios y domicilio cuando se validen | No mostrar valores ficticios. |
| Testimonios | Texto, atribución pública y consentimiento verificable | Sección omitida si no hay registros publicados. |
| Legales | Documentos revisados y aprobados | Página de estado pendiente, no copia de términos de plantilla. |

## Administración

La gestión editorial no modifica el ERP. Un registro público se captura de forma independiente, incluso cuando relata un evento realizado: no basta conocer el ID del evento para publicar nombres de clientes, ubicación, fecha, personal, importes, fotos o contratos. El administrador prepara una descripción apta para el público y acredita autorización/derechos.

El borrador no sustituye la revisión pública anterior. El sitio, sitemap y descargas leen exclusivamente `published_version_id`. Aprobar exige los campos aplicables, revisión editorial y, para medios/eventos/testimonios/legales, evidencia y confirmación de derechos para esa revisión. La identidad y fechas se registran en el servidor; no se solicitan como evidencia manual en cambios rutinarios. Publicar exige aprobación vigente y es una acción distinta. Despublicar retira también el acceso al medio vigente; guardar un borrador no lo retira. Historial y recuperación no activan aprobaciones anteriores. No pegar HTML/script arbitrario como contenido editorial. Las URL solo se utilizan después de su validación; `javascript:`, archivos privados y rutas de contratos no son recursos de galería.

## Material previo

No se migran automáticamente las fotos externas `aida-public`, los tres testimonios estáticos, las tarjetas duplicadas de paquetes, iconos de colaboradores, dirección CDMX, correo genérico, horarios, estacionamiento, semáforo ni PDF 2025. Mantenerlos en el historial Git no equivale a seguir publicándolos.

## Pendientes de aprobación

Dirección oficial, correo institucional, horario, redes, historia documentada, fotografías/videos con consentimiento y derechos, textos legales y metadatos particulares. La existencia de campos de configuración no acredita la veracidad de lo capturado ni reemplaza revisión humana. Ver [Pendientes](PENDIENTES.md).
