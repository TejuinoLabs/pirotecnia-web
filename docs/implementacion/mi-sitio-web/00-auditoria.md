# Auditoría y alcance de Mi sitio web

El CMS utiliza Laravel 12.53/PHP 8.5, Blade, Livewire 4.2, Alpine 3.15, Tailwind 4 y Vite 7. Se conserva el stack y la identidad existentes.

## Hallazgos comprobados

- `/settings/website` abre por defecto Información general. Un menú plano incluye 18 secciones y el formulario genérico aparece junto a las colecciones, incluso vacías.
- `WebsiteContentService` conserva borrador y publicación por separado mediante `WebsiteRevision`, huellas de aprobación, auditoría, control de revisión y programación. Aprobar no publica. El permiso efectivo del CMS actual es `settings.manage`; no se inventará una separación visual de permisos que el servidor no aplique.
- `WebsiteContentRequest` y el servicio permiten borradores incompletos y validan los requisitos al aprobar/publicar. Las fuentes/derechos y la confirmación por revisión deben permanecer.
- `PublicWebsiteService` construye una proyección explícita; las imágenes se almacenan privadas, optimizadas a WebP y con variantes. La vista previa actual reutiliza la landing real, pero exige guardar y navegar fuera del editor.
- `website-editor.js` protege cambios pendientes, aunque calcula una barra inferior fija y obliga a manejar demasiadas acciones equivalentes. El guardado convencional pierde contexto ante errores de red.
- Los productos, paquetes, portafolio audiovisual y solicitudes ya tienen editores propios en el Organizador comercial. Se integrarán mediante rutas existentes y selección de medios, sin crear maestros paralelos.
- La información corporativa verificada está disponible en `CorporateWebsiteSeed`; se mostrará como origen de sugerencias, sin sobrescribir ni publicar automáticamente.

## Implementación incremental

1. Resumen real, navegación agrupada, breadcrumbs y colecciones sin formularios vacíos.
2. Editores especializados y vista previa responsive sobre la landing existente.
3. Biblioteca editorial privada con reutilización de archivos, metadatos, derechos y usos; ninguna eliminación física de archivos referenciados.
4. Información empresarial y editor semanal compatible con horarios anteriores.
5. Acciones contextuales, opciones avanzadas, historial secundario y guardado recuperable con clave de envío.
6. Accesos e integración con los módulos comerciales, configuración, SEO y documentos existentes.
7. Pruebas de contratos/publicación/privacidad y auditoría visual con contenido de prueba en base aislada y entorno local autorizado.

Los cambios previos del POS y Organizador permanecen en el árbol de trabajo. No se harán commits, cambios de infraestructura ni despliegues de producción.
