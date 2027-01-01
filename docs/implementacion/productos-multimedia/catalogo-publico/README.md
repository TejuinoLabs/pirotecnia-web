# Detalle y videos desde el catálogo de la landing

Implementado en local el 31 de diciembre de 2026, siguiendo los estándares Laravel y accesibilidad de TejuinoLabs y los skills de implementación y auditoría UI de Laravel.

## Uso

Desde **Catálogo**:

- **Ver producto**, el nombre o la fotografía abren la ficha publicada, con galería, descripción, características y videos.
- **Ver video** abre el primer video general público sobre el catálogo. El visitante conserva el carrito y los filtros.
- La ficha incluye **Ver demostración**, que lleva directamente a sus videos.
- Se puede cerrar el reproductor con el botón o Escape. Se detiene el contenido al cerrarlo y se devuelve el foco al enlace de origen.

Para ofrecer un video, en el panel debe estar agregado al producto principal, con derechos confirmados y permitido para uso público. La ficha comercial debe estar publicada y el producto autorizado en el catálogo. Los videos específicos de una presentación se consultan desde esa presentación en la ficha; no sustituyen automáticamente la demostración general de la tarjeta.

## Implementación

- `PublicCatalogService`: añade `public_video` opcional y compacto a las tarjetas, obteniendo los videos en una consulta por página. Reutiliza `VideoUrl` y descarta proveedores inválidos. No entrega galerías completas, archivos privados ni referencias internas.
- `public-site/catalog.blade.php`: accesos de fotografía, nombre, detalle y video con etiquetas accesibles. Sin JavaScript, el enlace de video lleva a la sección correspondiente de la ficha.
- `product-content-viewer.js`: visor reutilizable para catálogo, ficha y consulta administrativa. Se enlaza nuevamente después de filtros/paginación AJAX y evita listeners duplicados. No inserta HTML del usuario ni carga iframes antes de abrirlos.
- `components/product-media-dialog.blade.php`: reproductor compartido, cierre, título y enlace al proveedor si el video está restringido.
- `public-site/products/show.blade.php` y `product-content.css`: navegación de regreso, encabezado, acceso a demostración y tarjetas con la identidad visual existente.

No requiere nuevas migraciones ni cambia precios, ventas, reglas del carrito o existencias. El nuevo campo de la respuesta del catálogo es aditivo.

## Verificación

- `ProductContentTest`: **18 pruebas y 216 aserciones correctas**. Incluye dos casos nuevos de tarjetas públicas, privacidad, retirada, proveedores revocados y videos exclusivos de presentación.
- Regresión de catálogo público, catálogo de solicitudes y acceso de clientes: **83 pruebas y 1102 aserciones correctas**. Se excluyó únicamente el caso preexistente `PublicCatalogRequestTest::test_publication_is_required_and_regulated_products_are_information_only`, identificado antes de esta implementación.
- `public-cart-store.test.mjs`: **12 pruebas correctas**.
- `public-product-video-e2e.mjs`: Laravel real con SQLite sintético y Chrome; apertura, cierre con Escape, foco, retirada del iframe, carrito conservado, video después de filtros AJAX y tres anchos sin desbordamiento. No cambia ventas, solicitudes ni saldos operativos.
- Vite, Pint y `git diff --check`: correctos.

Evidencias: [catálogo móvil](catalogo-movil.png), [catálogo iPad](catalogo-ipad.png), [catálogo escritorio](catalogo-escritorio.png), [detalle móvil](detalle-movil.png), [detalle iPad](detalle-ipad.png), [detalle escritorio](detalle-escritorio.png) y [resultado automatizado](resultado.json).

Las fotografías de la prueba son sintéticas. La prueba bloquea el contenido audiovisual externo: comprueba la URL, el montaje y cierre del reproductor, pero no certifica la disponibilidad ni las restricciones actuales de YouTube o Vimeo. No hay reproducción automática. El enlace del proveedor permanece disponible para sus restricciones de inserción. No se desplegó a producción.
