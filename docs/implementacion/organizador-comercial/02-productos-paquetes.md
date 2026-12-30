# Fase 2. Productos y paquetes comerciales

Las entidades maestras siguen siendo `Product` y `Package`. La extensión opcional `website_commercial_profiles` contiene nombre, resumen, descripción, características, categoría visual, precio en centavos, tipos recomendados, publicación y revisión. No modifica precios operativos, costos, presentaciones ni composición de paquetes.

Desde la edición existente de productos o paquetes se abre **Contenido comercial y multimedia**. También hay un listado de paquetes en **Eventos → Organizador comercial**. Los registros sin ficha conservan su funcionamiento anterior. Publicar exige nombre, resumen, fotografía autorizada, confirmación de derechos y permiso `website.publish`. Las revisiones detectan guardados obsoletos con HTTP 409.

Los detalles públicos son `/paquetes/{id}/{slug}` y `/catalogo/comercial/{id}/{slug}`. El producto necesita además la publicación vigente y habilitación del catálogo público existente. Despublicar cualquiera de esas autorizaciones impide consultar su detalle o medios directamente. El catálogo enlaza las fichas comerciales autorizadas sin alterar su carrito.

`VideoUrl` permite HTTPS de YouTube, Vimeo y archivos MP4/WebM de dominios administrativos autorizados. Normaliza enlaces y rechaza HTML, scripts, credenciales, puertos y dominios similares no autorizados. No descarga URLs en el servidor. Se puede previsualizar, reemplazar o vaciar el enlace.

Los importes visibles proceden exclusivamente de la ficha comercial y se ocultan cuando se selecciona precio sujeto a cotización. La proyección pública es explícita; no serializa los modelos operativos.
