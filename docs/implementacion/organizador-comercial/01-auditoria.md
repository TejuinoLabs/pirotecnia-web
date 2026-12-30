# Fase 1. Auditoría del organizador comercial

## Base comprobada

PHP ^8.5, Laravel ^12.53, Livewire ^4.2, Alpine 3.15, Tailwind 4 y Vite 7. Se conserva la organización actual por servicios, controllers y Blade, las cantidades monetarias de `Commercial\Fixed`, la autorización de `AuthorizationService` y la identidad visual de `public-site.css`.

- `Product`, `Package`, `Clients`, `EventType` y `Event` ya son las entidades maestras. Los paquetes contienen datos operativos que no deben formar parte del catálogo público.
- `ProductAuthoringService` tiene secciones, versiones y borradores; `PackageController` administra paquetes existentes. Ninguno ofrece actualmente toda la ficha comercial solicitada.
- `WebsiteContentService` y `PublicWebsiteService` proporcionan CMS, aprobaciones, instantáneas, publicación, imágenes optimizadas y una galería de medios individuales.
- `WebsitePlatformService` recibe solicitudes cifradas, usa UUID y hash para reintentos, genera seguimiento privado y notifica mediante `WebsiteNotifications`. El formulario actual es de una página y exige correo; no tiene estimador comercial ni preferencias estructuradas.
- `website_quotation_publications` es la publicación de cotización existente. Su vínculo obligatorio con un evento impide preparar la propuesta antes de convertirla. Se reutiliza esa cabecera y se añaden versiones inmutables; se conservan las publicaciones históricas.
- `WebsiteEventApproval` reutiliza el formulario operativo y exige un evento confirmado. La conversión comercial nueva debe crear un evento pendiente de revisión sin ejecutar esa aprobación, reservas ni planificación.
- La navegación pública y el SEO son compartidos por componentes. Existen permisos, throttling, CSRF, PDFs con DomPDF, notificaciones internas y enlaces cifrados que deben reutilizarse.

## Decisiones por fase

2. Fichas comerciales opcionales vinculadas por FK a productos o paquetes existentes; publicación separada del uso interno. URLs de video normalizadas por proveedores permitidos, sin HTML ni consultas remotas del servidor.
3. Portafolio como entidad editorial independiente, con referencia opcional a `events`, medios ordenables y publicación explícita. No se proyectan relaciones operativas ni datos del cliente.
4. Organizador de siete pasos sobre el endpoint de solicitudes existente; correo opcional y preferencias comerciales cifradas. Estimador único de backend; importes históricos guardados y componentes desconocidos sujetos a revisión.
5. Bandeja paginada con búsqueda protegida, permisos independientes, transiciones e historial; versiones de la cotización sobre la publicación existente, PDF, enlace autorizado y aceptación/rechazo con control de versión.
6. Conversión transaccional e idempotente a `Event` pendiente, asociando cliente existente sin conceder acceso a contratos ni portal. El esquema actual exige paquete: si la solicitud no lo tiene, el personal deberá elegir uno existente al convertir.
7. Pruebas de privacidad, permisos, publicación, dinero exacto, reintento, multimedia, UI móvil, SEO y ausencia de reservas/planificación durante la conversión.

## Riesgos y compatibilidad

Los borradores y registros internos anteriores no se publicarán automáticamente. Una ficha o un medio no revisado no puede aparecer por enlaces directos. Las cotizaciones no son documentos indexables. Una cotización vencida o sustituida no admite aceptación. La estimación no revela precios ocultos ni garantiza disponibilidad. El contacto permanece cifrado y la búsqueda usa huellas para no duplicarlo en claro.

No se cambian los ajustes de precio del POS pendientes en el árbol de trabajo. No se crean catálogos paralelos de productos, paquetes, clientes o eventos; no se añaden dependencias. No se publicarán imágenes, videos ni afirmaciones institucionales inventadas. Las configuraciones iniciales quedan editables y el contenido comercial requiere revisión explícita.
