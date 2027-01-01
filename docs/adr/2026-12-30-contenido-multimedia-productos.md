# Contenido comercial y multimedia de productos

Fecha: 2026-12-30. Estado: implementado en local; sin despliegue a producción.

## Contexto y decisión

El catálogo operativo ya distingue un producto principal, referencias físicas mediante `catalog_parent_id` y `ProductPresentation.inventory_product_id`. El editor guarda secciones con versión e idempotencia. El organizador dispone de `WebsiteCommercialProfile`, `WebsiteCommercialMedia`, `WebsiteMediaLibrary` y validación de enlaces `VideoUrl`; los archivos privados residen en `admin_media`.

Se amplían estas estructuras. No se crea otro catálogo ni se cambia la identidad de productos, SKU, precios, existencias o ventas. `ProductContentService` coordina las extensiones opcionales desde las pestañas del editor existente. Colores, familias, alias y palabras clave conservan sus editores actuales.

```mermaid
flowchart LR
    P[Producto principal] --> C[Perfil comercial opcional]
    P --> R[Presentaciones existentes]
    C --> M[Asociaciones multimedia ordenadas]
    R -. Contenido específico opcional .-> M
    M --> A[admin_media: archivo privado]
    L[Biblioteca existente] --> A
    Q[Paquete: perfil independiente] --> A
    C --> G[Autorización del catálogo + publicación + visibilidad]
    G --> W[Ficha pública y referencias visuales]
```

## Persistencia

La migración `2027_01_21_000001_extend_product_commercial_media.php` añade:

- `website_commercial_profiles.visual_features` nullable.
- `product_presentations.commercial_content` JSON nullable, limitado por el servicio a resumen y descripción.
- `website_commercial_media.presentation_id`, `title`, `is_public`, `rights_confirmed_at` y `rights_confirmed_by`.
- Claves foráneas restrictivas a presentación y usuario; índice compuesto por perfil, presentación y orden.

No se ejecuta una reclasificación ni un backfill operativo. `is_public=true` conserva la semántica del contenido previamente revisado en los formularios existentes. El nuevo editor siempre envía `is_public=false` y derechos sin confirmar al agregar recursos. Publicar una ficha desde el nuevo editor requiere confirmar derechos de sus recursos públicos.

La herencia funciona por tipo de contenido: fotos propias reemplazan solamente fotos generales; videos propios reemplazan solamente videos generales. Un resumen o descripción en blanco hereda el texto general. Una presentación inactiva no participa en la ficha pública ni permite servir sus fotos públicamente.

## Autorización e integridad

- Consulta privada: `products.view`, `products.manage` o `inventory.view`, además del middleware de cada endpoint.
- Edición: `products.manage`. Biblioteca: permiso existente `website.media.manage` o `settings.manage`.
- Publicación y edición de una ficha ya publicada: `website.publish` independiente.
- Acceso público: catálogo habilitado, producto autorizado y activo, ficha publicada y recurso visible. Añadir contenido no concede autorización al catálogo.
- Las fotos principales del catálogo conservan también su revisión existente: cambiar la principal requiere volver a revisar esa fotografía para las tarjetas públicas.
- Guardados bloquean producto y perfil; conservan hash de sección, revisión compartida e idempotencia. Un guardado obsoleto se rechaza y no sobrescribe otra sesión.
- Quitar una asociación no elimina el archivo. La limpieza de archivos temporales protege las referencias comerciales y las de biblioteca.
- Los formularios antiguos conservan sus videos generales heredados sin borrar los videos independientes del editor nuevo ni las principales específicas de presentación.
- La revisión documental continúa requiriendo `inventory.capture.regulated`; el permiso del editor de productos no la sustituye.

## Rendimiento y seguridad multimedia

Se reutilizan miniaturas WebP y límites de formato, peso y dimensiones de `AdminMediaService`. La biblioteca pagina 24 elementos. El editor admite hasta 60 recursos y 100 textos de presentación por operación. El POS y los listados operativos no reciben galerías ni reproductores. La disponibilidad del esquema se comprueba una vez por instancia de servicio con alcance de solicitud.

Los proveedores de video se normalizan mediante `VideoUrl`; no se hacen solicitudes de servidor a enlaces pegados. Solo se genera el reproductor al solicitar reproducción, sin autoplay. YouTube dispone de miniatura estática del proveedor; Vimeo y archivos autorizados usan tarjeta identificable, sin consultar servicios externos de metadatos. Un enlace revocado no produce un iframe inseguro ni bloquea la ficha. Los textos se escapan en Blade y se usan nodos de texto en JavaScript.

Los endpoints privados de imágenes usan `private, no-store` y `nosniff`. La ficha pública y sus opciones no se cachean; las imágenes públicas revalidan autorización en cada solicitud. La API conserva campos anteriores y añade contenido solamente al detalle; sus nuevas URLs privadas usan autenticación API, y las del panel usan sesión web.

## Alternativas y consecuencias

Se descartó crear tablas `ProductMedia`/`MediaAsset` adicionales porque duplicarían servicios y archivos existentes. Los paquetes mantienen su editor y perfil propios y pueden seleccionar los mismos archivos desde la biblioteca, sin exponer su composición. La selección de productos en el organizador guarda preferencias visuales, sin cantidades, reservas, preparación ni movimientos.

La reversión del esquema elimina estos metadatos nuevos, por lo que debe respaldarse el contenido comercial antes de revertir una instalación que ya lo utilice. No se ejecutó rollback en una base de negocio. Los archivos originales permanecen privados y compartidos.
