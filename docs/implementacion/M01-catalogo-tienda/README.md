# Catálogo público con experiencia de tienda

La política vigente de guardado explícito y el enlace de seguimiento están en [Pedidos, venta y seguimiento](../M01-pedidos-venta-seguimiento/README.md). Las evidencias originales de diseño se complementan con esa iteración.

2026-12-10 · Estado: EN_VALIDACION, pendiente de aceptación humana y dispositivos físicos.

`/catalogo` presenta productos, un carrito independiente y la captura de contacto/dirección para enviar una solicitud revisada. **No utiliza pasos numerados, barra de progreso ni apariencia de wizard.** El carrito del encabezado es un icono con contador y etiqueta accesible, sin contorno ni fondo de botón. El acceso persistente al carrito también es un enlace; la acción para continuar con los datos conserva su jerarquía de acción principal.

## Política provisional de publicación (2026-12-10)

Por instrucción del propietario, los productos principales activos y vendibles del POS aparecen automáticamente en el catálogo público, sin aprobación individual. Las variantes se presentan dentro del producto principal, siguiendo la agrupación del POS. El interruptor general del catálogo se conserva. No se crean ni actualizan registros para publicar todos los productos y no se modifican precios, existencias o datos históricos.

El único precio publicado y registrado al recibir solicitudes es el del tipo público identificado por `PosPriceService::defaultClientTypeId` desde los tipos existentes. No se acepta otro tipo enviado por el visitante. Sin combinación pública o sin tipo público inequívoco, el precio queda pendiente; cero configurado se muestra como `0.00`. No se heredan precios de mayorista ni precios base.

`public_catalog_entries` conserva las autorizaciones de fotografías y su historial. Sus indicadores de publicación ya no restringen la aparición del producto; los controles del POS se rotulan como autorización o retiro de fotografía. Solo se sirve una imagen aprobada, vigente y coincidente con el recurso autorizado. La recepción revalida producto principal, referencia física y presentación activa antes de guardar la solicitud.

Verificación de esta política: **20 pruebas PHP / 221 aserciones aprobadas**, Pint y `git diff --check`. Base local comprobada mediante lectura: **219 productos principales visibles**, tipo público existente ID 4 y 26 presentaciones en la primera página. Las 323 referencias físicas activas incluyen variantes, por lo que no corresponden a 323 tarjetas. No se repitieron capturas: esta iteración cambia elegibilidad/precios y el texto del control de fotografía, conservando el diseño de tienda documentado abajo.

```mermaid
flowchart LR
    POS[Productos del POS] --> Elegibles[Principales activos y vendibles sin activos individuales]
    Elegibles --> Catalogo[Catálogo público]
    Tipo[Tipo público existente] --> Precio[Precio de presentación o pendiente]
    Precio --> Catalogo
    Catalogo --> Solicitud[Solicitud con revalidación en servidor]
    Fotos[Fotografías aprobadas] --> Catalogo
```

## Navegación y filtros

- Productos con fotografía autorizada o ausencia de imagen identificada honestamente, presentación, precio y acceso para agregar al carrito.
- Buscador por nombre y nombres conocidos, más filtros visibles **Tipo de producto** y **Nombre popular**. Se derivan de familias activas, alias de producto activos y nombres alternativos de familias ya registrados; no se crea otra clasificación ni se cambian nombres históricos.
- Opciones limitadas a los productos activos y vendibles del POS y sus presentaciones activas. Se excluyen artículos inactivos, no vendibles y activos individuales. Cuando no hay datos, el selector explica que no hay tipos o nombres adicionales configurados.
- Los parámetros GET `tipo`, `nombre` y `q` se combinan en el servidor antes de paginar. Se conserva la consulta al paginar, y al cambiar filtros se inicia la primera página. Los filtros activos se pueden quitar individualmente o limpiar todos. El carrito se conserva en memoria al buscar, filtrar y paginar sin recarga. Restaurarlo después de recargar requiere que un administrador marque Guardar este carrito, apagado por defecto.
- Carrito con cantidades editables, eliminación, resumen, importe conocido y precios pendientes diferenciados. Se puede seguir consultando productos o completar datos, sin navegación secuencial obligatoria.
- Formulario de contacto y dirección separado del catálogo. Volver al carrito conserva los datos capturados en memoria. La dirección es obligatoria en el servidor cuando se solicita envío; disponibilidad, cobertura y autorización del transporte mantienen las reglas existentes.
- Confirmación con referencia, sin pantalla de pago ni confirmación automática de venta o entrega. Un fallo de conexión conserva selección, datos y UUID para reintentar sin duplicar la solicitud.

Los datos personales no se guardan en almacenamiento del navegador. El carrito contiene únicamente referencias e información pública. La recepción, cifrado, idempotencia, permisos y revisión usan el servicio existente. No hay migraciones ni dependencias nuevas en esta iteración.

```mermaid
flowchart LR
    Catalogo[Catálogo con búsqueda y filtros] --> Carrito[Carrito editable]
    Carrito --> Catalogo
    Carrito --> Datos[Contacto y dirección]
    Datos --> Carrito
    Datos --> Enviar[Enviar solicitud sin pago]
    Enviar --> Referencia[Confirmación y referencia]
    Referencia --> Revision[Revisión por personal autorizado]
```

## Arquitectura

- `resources/views/public-site/catalog.blade.php`: superficies de tienda, filtros, icono de carrito y formulario.
- `resources/js/public-catalog.js`: navegación por hash, selección persistente, cantidades, resumen, conservación de captura, bloqueo de doble envío y estados de error/confirmación. Se usa DOM seguro, sin insertar texto del catálogo como HTML.
- `resources/css/public-site.css`: estilos delimitados al catálogo, reutilizando colores institucionales; diseño adaptable, modo oscuro, foco visible y controles táctiles.
- `PublicCatalogService::catalog`: proyección pública y opciones reales, con consultas por lotes y filtros aplicados antes de paginar. `receive` conserva el contrato y exige dirección para envío.
- `PublicCatalogRequestTest`: pruebas de filtro por familia, alias, alias de familia, combinaciones, búsqueda, exclusión de opciones privadas y dirección requerida.
- `public-catalog-shop.test.mjs`: navegador real contra Laravel, sesiones y CSRF en SQLite aislado. El fixture usa usuarios y productos sintéticos exclusivamente para pruebas, sin consultar la base operativa.

## Verificación ejecutada

**Verificación previa del diseño:** 16 pruebas PHP /184 aserciones aprobadas. La política provisional posterior amplía esta misma selección a 20/221:

```sh
php85 -d memory_limit=512M vendor/bin/phpunit tests/Feature/Authorization/PublicCatalogRequestTest.php tests/Feature/Website/PublicWebsitePageTest.php
```

[Salida PHP](evidencia/phpunit.txt). Build y Pint aprobados; comprobación de sintaxis JavaScript y `git diff --check` sin errores. [Build](evidencia/build.txt).

Chrome aprobó el recorrido con cuatro tamaños emulados:1280×800,768×1024,1024×768 y390×844. Se verifican las tres vistas comerciales, ausencia de wizard, carrito como icono, filtros de servidor sin perder selección, cantidades, importes nulos, datos conservados al volver, envío de solicitud y recuperación tras error real de red sin movimientos/ventas adicionales. Se generaron **15 capturas**, incluida selección filtrada, confirmación y modo oscuro. [Resultados medidos](evidencia/resultados.json).

| Vista | Escritorio | Teléfono |
| --- | --- | --- |
| Productos | [Captura](evidencia/escritorio-productos.png) | [Captura](evidencia/telefono-productos.png) |
| Carrito | [Captura](evidencia/escritorio-carrito.png) | [Captura](evidencia/telefono-carrito.png) |
| Datos | [Captura](evidencia/escritorio-datos.png) | [Captura](evidencia/telefono-datos.png) |

También: [filtro aplicado](evidencia/escritorio-filtrado.png), [confirmación](evidencia/telefono-confirmacion.png), [modo oscuro](evidencia/escritorio-oscuro.png), [iPad vertical](evidencia/ipad-vertical-productos.png), [iPad horizontal](evidencia/ipad-horizontal-productos.png).

Las capturas usan recursos de prueba, no trabajos o clientes reales. Se revisaron visualmente las vistas principales. La emulación Chrome no certifica Safari, dispositivos físicos ni lector de pantalla. Los avisos periódicos, la autorización administrativa del catálogo/envío y los demás límites de [la implementación POS](../M01-mejoras-pos-2026-12/IMPLEMENTACION.md) permanecen vigentes.
