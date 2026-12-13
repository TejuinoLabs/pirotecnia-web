# PDF de eventos para versiones móviles ya publicadas

La corrección inicial del 5 de diciembre de 2026 fue exclusivamente de backend. La ampliación del 13 de diciembre agrega el resumen de cobro al PDF y a las vistas Flutter de detalle; se describe al final.

## Causa y compatibilidad

La app existente consulta `/api/event/{id}`, lee `data.pdf_url` y abre esa dirección en el navegador externo. Los técnicos recibían la proyección sin `pdf_url`; para usuarios globales la dirección anterior requería Passport, pero el navegador externo no recibe las cabeceras del cliente móvil.

El backend conserva ese contrato y devuelve una URL utilizable como:

```text
/documentos/eventos/{token-cifrado}.pdf
```

`/api/event/{id}` publica `data.pdf_url` y `data.pdfUrl`. `/api/v2/event/{id}` conserva sus campos existentes y publica `pdfUrl` y `pdf_url`. El enlace permite visualizar el PDF y, agregando `?download=1`, solicitarlo como archivo adjunto. El visor del navegador también puede guardarlo mediante su función habitual.

La emisión del enlace requiere la consulta autenticada y autorizada del evento. Abrirlo desde el navegador no requiere sesión web ni reenviar el Bearer token. El contrato del cliente y su enlace público permanecen independientes.

## Permisos y documento

El token está cifrado y autenticado con Laravel Crypt; incluye propósito exclusivo, evento, usuario emisor y alcance máximo. No contiene identificadores visibles en la URL. En cada apertura se comprueba nuevamente que el usuario esté activo y que conserve permiso/asignación.

- Técnico asignado: PDF operativo con datos de instalación, materiales, cantidades, equipo e instrucciones. Incluye exclusivamente el resumen de cobro autorizado: precio total, anticipo y saldo por cobrar. Continúa sin mostrar domicilio del cliente, desglose de descuentos, costos ni sueldos.
- Usuario con `events.view`: conserva el PDF completo autorizado por las reglas anteriores.
- Un enlace operativo nunca adquiere los campos privados del documento completo si posteriormente se amplían los permisos de su emisor.
- Un enlace completo deja de funcionar si se retira el acceso global, aunque el usuario continúe asignado como técnico.
- Evento ajeno, asignación retirada, cuenta desactivada, token alterado o token de otro propósito: acceso rechazado.

Los archivos permanecen en almacenamiento privado. La caché operativa usa un archivo y una clave distintos de la caché financiera, por lo que un técnico no puede recibir accidentalmente el documento completo ya generado. Los datos visibles determinan la huella de invalidación. Las respuestas tienen `application/pdf`, nombre `evento.pdf`, `no-store`, `nosniff`, política sin referencia y exclusión de indexación.

El endpoint anterior `/api/events/{id}/pdf` conserva autenticación y sus restricciones. No se abren archivos públicos por ID para resolver la compatibilidad móvil.

## Archivos

- `app/Services/Events/MobileEventPdfLink.php`: emisión del enlace y comprobación vigente al abrirlo.
- `app/Services/Events/EventPdfDocument.php`: preparación y generación compartida del PDF, con proyección operativa cuando corresponde.
- `app/Services/Performance/EventPdfCache.php`: separación de archivos/claves por alcance, conservando compatibilidad con la caché anterior.
- `app/Http/Controllers/MobileEventPdfController.php`, `routes/web.php`: entrega al navegador y descarga opcional.
- Ambos controladores de detalle de eventos, legacy y v2: campos compatibles con los clientes publicados.
- `resources/views/whatsapp/event_details_pdf_view_api.blade.php`: conserva materiales e instrucciones y omite los bloques privados para técnicos.
- `tests/Feature/Events/MobileEventPdfTest.php`: pruebas de compatibilidad, descarga, permisos vigentes y aislamiento de caché.
- Pruebas de autorización y rendimiento existentes: actualizadas para exigir el enlace operativo seguro y conservar la reutilización de la caché.

## Validación y despliegue

Validación inicial del 5 de diciembre: suite completa aprobada con 394 pruebas y 3911 aserciones; ocho pruebas nuevas de compatibilidad PDF. Se prueban peticiones HTTP sin cabeceras de autenticación desde el navegador, representación completa/operativa, contrato JSON legacy/v2, descarga, revocación y cambios de rol. Una prueba genera un PDF real, extrae su texto y comprueba tanto el material operativo como la ausencia de valores privados. No se probó una instalación física ni se desplegó producción.

La corrección inicial no requirió migraciones ni compilación Flutter. El nuevo resumen de cobro tampoco requiere migraciones o paquetes nuevos; la vista de detalle sí requiere publicar la versión Flutter actualizada. Desplegar el código PHP, las rutas y la vista Blade; limpiar rutas y vistas compiladas según el procedimiento existente:

```sh
php artisan route:clear
php artisan view:clear
php artisan view:cache
```

Conservar `APP_KEY`. Reiniciar los procesos persistentes de PHP si el despliegue lo requiere. Tras desplegar, volver a abrir el detalle del evento en la app con conexión: la respuesta actualizada reemplaza el enlace anterior. Los enlaces guardados en una captura offline antigua se renovarán cuando la app vuelva a consultar correctamente el servidor.


## Resumen de cobro — 13 de diciembre de 2026

La respuesta de detalle legacy y v2 incorpora `collection_summary` con tres cadenas decimales: `total`, `advance` y `balance`. Se agrega después de filtrar la proyección operativa; no se retira el filtro general ni se conceden permisos financieros globales. El personal debe seguir asignado al evento y activo. El documento privado verifica nuevamente la asignación y el estado del emisor al abrirse.

`EventCollectionSummary` calcula los tres importes en centavos, usando el precio acordado del evento o los precios de paquetes registrados con su cantidad, el descuento existente y los viáticos. Precio total es el importe final antes del anticipo. Saldo por cobrar es el total menos el anticipo, con mínimo cero cuando el evento está pagado o tiene un anticipo superior al total. No se registran cobros ni se altera el anticipo. El mismo resumen alimenta API y PDF; cambiar el anticipo invalida el PDF por su huella de contenido.

Las dos plantillas de hoja del encargado comparten `whatsapp/partials/event_collection_summary.blade.php`. Presentan **Precio total**, **Anticipo** y **Saldo por cobrar** con dos decimales, separadores de miles y moneda MXN. Se generó un PDF operativo real, se extrajo el texto y se inspeccionó su representación para comprobar contenido y distribución.

Flutter usa `EventCollectionSummaryCard` en el detalle del empleado y del administrador. La tarjeta aparece directamente en la vista, conserva centavos y muestra `No disponible` si una respuesta o caché anterior no contiene el resumen. No calcula ni inventa importes en el cliente. Las pruebas incluyen texto al 200 %, saldo cero, decimales legacy y el detalle administrativo con respuesta HTTP simulada. Se mantiene la comprobación de caché offline por cuenta y su descarte ante un 403.

Desplegar backend y plantilla para que los enlaces existentes presenten el PDF nuevo. Para ver los tres conceptos en el detalle, distribuir también la compilación Flutter actualizada y volver a consultar el evento con conexión. La verificación local no incluye instalación física en iPhone/iPad ni despliegue a producción.

Verificación de esta ampliación: 48 pruebas específicas PHP (365 aserciones) y 17 pruebas Flutter aprobadas. La suite PHP completa ejecutó 711 pruebas y terminó con dos fallas en las reglas de publicación del catálogo público (`PublicCatalogRequestTest` y `ProductAdminCatalogTest`), ajenas a los archivos de este cambio; las otras 709 pruebas pasaron. El análisis Flutter de los seis archivos implicados informa dos avisos previos: nombre legacy `EventDetailsResponse.dart` y método `_buildPrimaryActionSection` sin referencias. No se cambió ese flujo de seguimiento para corregirlos.
