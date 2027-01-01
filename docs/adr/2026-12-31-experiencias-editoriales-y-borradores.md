# Experiencias editoriales sobre las fichas comerciales existentes

Estado: implementado en local. Fecha: 2026-12-31.

## Contexto

El proyecto ya separa la ficha comercial (`WebsiteCommercialProfile`), el paquete y sus versiones (`Package`/`PackageVersion`), las instantáneas de solicitudes/contratos y la preparación física. También dispone de tipos de evento, configuración pública y biblioteca privada de multimedia. Duplicar esas entidades introduciría referencias contradictorias y otro flujo de contratación.

La edición anterior sobrescribía directamente la ficha; un borrador comercial necesitaba conservar la publicación vigente. Los perfiles importados podían tener solo la portada gráfica del PDF, que no constituye una fotografía de la experiencia. La biblioteca admitía archivos de video, pero el detalle comercial no podía asociarlos como videos locales con publicación controlada.

## Decisión

1. Ampliar el perfil con `experience_details` para información comercial opcional y `experience_draft` para cambios privados. El borrador no sustituye los campos publicados hasta una acción autorizada de publicación. La misma revisión optimista protege ambos flujos.
2. Reutilizar `website_platform_settings.configuration.experiences` para el hero, el PDF y las propiedades editoriales de los tipos de evento. Las etiquetas públicas no renombran datos operativos históricos.
3. Asociar videos subidos mediante una FK UUID anulable de `website_commercial_media.media_asset_id` hacia la biblioteca existente. Los originales son inmutables; sustituir un recurso crea otra asociación. El acceso público requiere una ficha publicada y una asociación pública vigente.
4. Compartir componentes Blade para tarjeta y detalle entre sitio y vista previa privada. Mantener el organizador y las instantáneas existentes; no crear otro proceso de cotización.
5. Conservar la identidad del paquete cuando existe historial. Solo un borrador sin versiones, solicitudes ni contratos puede cambiar su vínculo, con permiso operativo independiente y bloqueo de filas en orden estable.
6. Reutilizar permisos de contenido, multimedia, precios, paquetes, configuración y publicación; verificar cambios también en la ruta heredada. No conceder permisos nuevos a usuarios existentes.

## Consecuencias

La migración es aditiva y no necesita backfill ni recaptura. El editor puede publicarse progresivamente con contenido existente; un respaldo neutro o ilustrativo evita inventar ejecuciones reales. Las modificaciones operativas no reescriben la ficha editorial y los contratos previos conservan sus condiciones.

La configuración editorial comparte número de revisión con el resto del sitio: una edición concurrente exige recargar. Los archivos sustituidos permanecen privados; la eliminación definitiva requiere un proceso futuro que evalúe las referencias históricas. El endpoint anterior de PDF generado se conserva por compatibilidad, separado de la nueva descarga editorial administrada.

El despliegue requiere migración y assets compilados antes de habilitar el editor. No se despliega a producción en esta entrega. Se aplican las reglas TejuinoLabs de arquitectura incremental, datos, seguridad, migraciones y pruebas aisladas.
