# Importación del catálogo comercial PDF

2026-12-31. Solicitud: importar automáticamente el catálogo, resolver nombres repetidos como actualización o nuevo nombre, y decidir la publicación en landing **después** de importar.

## Revisión previa

- Laravel 12.53, PHP 8.5, Livewire 4.2, Vite 7, Tailwind 4. Se aplican AGENTS, estándares centrales y guías Laravel/PDF.
- Se reutilizan `PackageEditions`, configuración versionada, perfiles y multimedia existentes, auditoría y transacciones/idempotencia. No se agregan dependencias.
- `smalot/pdfparser` y Symfony Process ya están instalados. El archivo aportado tiene texto seleccionable; no requiere un servicio de IA ni OCR externo.
- La revisión visual de sus seis páginas identificó 14 servicios y dos servicios con cuatro modalidades de precio cada uno. Las imágenes son identidad de marca compartida; no fotografías particulares de cada servicio. Los videos son enlaces de Google Photos y Facebook.
- Los importes son precios comerciales. No representan costo de adquisición, existencias, impuestos registrados ni anticipos recibidos. Las condiciones del PDF se conservan como texto comercial.
- Los nombres deben compararse sin diferencias por acento, mayúsculas, espacios o prefijo «Paquete». También se comparan nombres comerciales públicos y borradores pendientes.
- El editor actual sincroniza la publicación comercial con la versión. Para cumplir la decisión posterior sin ocultar fichas ya públicas, se conserva temporalmente su proyección comercial vigente. Las estimaciones públicas también resuelven esa versión, no la nueva versión interna.

## Diseño elegido

1. Carga privada durable, lectura acotada en subproceso y extracción determinista. El texto del archivo se interpreta como datos.
2. Revisión automática con nombres nuevos preseleccionados y decisión explícita para duplicados. Actualizar crea una versión y conserva configuración interna y contratos; renombrar crea otro paquete.
3. Aplicación atómica del lote. No se sobrescriben borradores abiertos ni se reactivan paquetes archivados por accidente. Reintentar recupera el resultado del mismo recurso.
4. Pregunta posterior de landing: sí con facultades/derechos, o no conservando catálogo interno. La versión pública previa y sus medios continúan intactos hasta aceptar.
5. Medios importados privados inicialmente. Portada compartida extraída del PDF y enlaces externos, sin visitar proveedores ni intentar incrustar páginas que no ofrecen reproductor.
6. Pruebas aisladas de extracción, transacciones, permisos, historia, reintentos, publicación y recorrido visual con el documento real en una base temporal.

## Migración

Estructura aditiva: `package_catalog_imports` y `website_commercial_profiles.package_projection` nullable. Sin backfill, conversión de inventario o modificación masiva de datos existentes. No se despliega en producción. La importación real permanece como acción del usuario en la pantalla nueva.
