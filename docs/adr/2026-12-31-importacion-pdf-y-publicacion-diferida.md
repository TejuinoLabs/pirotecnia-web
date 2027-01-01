# Importación PDF y publicación comercial diferida

Fecha: 2026-12-31. Estado: implementado en local.

## Contexto

El usuario requiere que importar agregue o actualice paquetes automáticamente, resuelva nombres repetidos y pregunte por la landing al terminar. La publicación inmediata del paquete existente podía modificar una ficha ya pública antes de esa decisión.

## Decisión

Reutilizar el versionado y perfiles existentes. Registrar cada carga como recurso privado durable con extracción, revisión, huella de decisiones y resultado. Aplicar el lote dentro de la transacción compartida; exigir decisión explícita por coincidencia y conservar borradores abiertos e historia contractual.

La importación publica la nueva versión **interna** sin sincronizar todavía la ficha pública. Un campo nullable `package_projection` conserva la proyección comercial anterior cuando existe, mientras sus textos y precios permanecen en el perfil. El estimador resuelve esa versión pública conservada. Aceptar publicación adopta la nueva presentación y promueve los medios importados; rechazar conserva la anterior.

Leer el PDF con las dependencias ya instaladas, en un subproceso PHP CLI con memoria/tiempo acotados. No ejecutar contenido PDF, instrucciones documentales ni OCR/proveedores externos. Conservar enlaces de páginas no embebibles como enlaces externos y usar el arte del documento como portada compartida, sin inventar fotos de servicios o SKU.

## Consecuencias

Una estructura aditiva de importaciones y un campo JSON nullable, sin backfill. El estado es recuperable ante recargas y respuestas perdidas. Se conserva el comportamiento de publicación normal del editor y sus permisos; el modo interno es una llamada de servicio, no un parámetro autorizado a clientes HTTP.

Los borradores pendientes y paquetes archivados requieren resolución explícita o nombre nuevo. Las páginas escaneadas requieren OCR previo. Los límites de lectura y el PHP CLI del servidor forman parte de los requisitos operativos. No se generan inventario, reservas, equivalencias técnicas, impuestos contables ni anticipos al importar condiciones comerciales.

## Verificación

Pruebas HTTP, extracción real, rollback de lote/archivos, propiedad del recurso, versiones, publicación separada, conservación de estimaciones públicas y concurrencia MySQL desechable. Recorrido Chrome con el PDF aportado y tres tamaños. Detalle en `docs/implementacion/importacion-catalogo-paquetes/README.md`.
