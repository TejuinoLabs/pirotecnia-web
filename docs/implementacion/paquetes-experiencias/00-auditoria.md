# Auditoría de paquetes y experiencias

La ruta pública `/paquetes` utiliza `OrganizerController`, `CommercialContent` y las fichas `WebsiteCommercialProfile` asociadas a `Package`. La ficha comercial es opcional e independiente de nombre, precio y composición operativos. Solo el estado `published` se proyecta al público. Los medios son privados y sus rutas vuelven a comprobar publicación. Se conservan estas fronteras y los permisos `website.packages.manage` / `website.publish`.

Hallazgos confirmados en código antes del refactor:

- El filtro es un select con botón y recarga completa. El comparador muestra instrucciones incluso con cero resultados; no tiene barra ni eliminación individual.
- Las tarjetas no tienen una acción diferenciada para conocer el detalle y el precio siempre se presenta como «Desde», incluso sin modalidad configurada. El detalle no muestra categorías ni paquetes relacionados.
- El vacío anuncia que no existen paquetes publicados, trasladando al visitante un estado administrativo. No distingue ausencia global de ausencia por categoría.
- El menú superior reúne once enlaces en una sola jerarquía. Sus destinos existen y deben conservarse.
- Las imágenes se cargan con dimensiones y lazy loading; el servicio ya genera miniaturas privadas. Los videos se normalizan contra proveedores autorizados. Se reutilizan estas capacidades.
- La ficha admite nombre, resumen, descripción, características, medios, tipos de evento, precio, visibilidad, destacado y orden. Faltan modalidades de precio explícitas y condiciones por experiencia.
- El sitemap ya incluye únicamente fichas publicadas y el organizador ya admite `?package=<id operativo>`; se preserva ese identificador, distinto del id de ficha pública.

Se aplica el skill `laravel-ui-auditor` y los estándares TejuinoLabs de arquitectura Laravel, datos/seguridad, accesibilidad y refactorización incremental. El rediseño solicitado explícitamente amplía el alcance de mejoras mínimas del skill; se limita a paquetes, sus fichas comerciales y navegación compartida.

El adjunto contiene la especificación escrita; no incluye archivos de captura adicionales en su carpeta. Se utiliza la identidad existente y se generará evidencia antes/después con datos sintéticos aislados. No se agregará contenido ficticio a la base local operativa ni a producción.
