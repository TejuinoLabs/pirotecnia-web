# Fase 3. Portafolio audiovisual

**Eventos → Organizador comercial → Portafolio** permite crear, editar, previsualizar, publicar, ocultar y destacar publicaciones. Pueden existir sin evento operativo; su relación con `events` es opcional y requiere `events.view`. No se copian automáticamente nombres, teléfonos, direcciones, contratos ni información técnica del evento.

Cada publicación registra título, descripción, tipo, categoría, ubicación pública y fecha. Las fotografías se cargan mediante el servicio privado existente `AdminMediaService`. Se editan textos alternativos, descripciones, orden y portada. Los videos se agregan mediante URLs normalizadas; sus campos y orden se conservan al guardar. Hay límites de tamaño, dimensiones, tipos de archivo y cantidad. Los archivos nuevos de una transacción fallida se retiran para evitar huérfanos.

La consulta pública `/galeria` tiene paginación y filtros por tipo, categoría, año y destacado. El detalle ofrece fotografías ampliables, videos bajo demanda, fotografía alternativa, enlaces al proveedor y eventos relacionados. No existe reproducción automática ni solicitudes a proveedores de video antes de pulsar reproducir. Las fotografías usan carga diferida y derivados optimizados del servicio existente.

**Quiero un evento similar** abre el organizador con el identificador editorial publicado. Solo conserva esa referencia comercial. Una publicación oculta devuelve 404, incluso al intentar usarla como referencia o acceder directamente a sus medios.

Los medios publicados admiten caché de navegador durante 60 segundos; las vistas y medios de previsualización son privados y no indexables.
