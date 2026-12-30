# Fase 5. Solicitudes y cotizaciones

La bandeja administrativa pagina y filtra por folio/contacto, estado, tipo, municipio, responsable y orden. La búsqueda de contactos utiliza prefijos HMAC, sin duplicarlos en texto claro. `website:organizer-index` permite incorporar solicitudes anteriores. Los registros que no pueden descifrarse se conservan y muestran un aviso; el comando informa su cantidad y termina con error para que no se interprete como una indexación completa. Deben recuperarse las claves históricas por el procedimiento existente, sin cambiar la clave actual ni sobrescribir registros.

Permisos independientes:

| Permiso | Alcance |
| --- | --- |
| `website.requests.view` | Consultar bandeja y contacto |
| `website.requests.manage` | Seguimiento y notas internas |
| `website.requests.assign` | Cambiar responsable autorizado |
| `website.quotes.manage` | Crear/consultar versiones de cotización, junto con consulta de solicitudes |
| `website.discounts.authorize` | Aplicar descuentos comerciales |
| `website.requests.convert` | Conversión, junto con consulta de solicitudes y creación de eventos |
| `website.products.manage`, `website.packages.manage`, `website.portfolio.manage` | Contenido comercial correspondiente |
| `website.publish` | Publicar o modificar contenido ya publicado |
| `website.organizer.configure` | Configuración y servicios comerciales |

Las transiciones de seguimiento están definidas en `CommercialRequests::TRANSITIONS`. Aceptada y convertida solo se alcanzan mediante sus servicios. Los cambios usan revisión optimista, bloqueo transaccional e historial; las notas internas se cifran.

Las cotizaciones reutilizan `website_quotation_publications` y agregan `website_quotation_versions`. Cada versión conserva una instantánea cifrada, folio, conceptos, descuento, traslado, total, términos y vigencia. Los importes se calculan con `Commercial\Fixed`, en centavos. El UUID de publicación evita versiones duplicadas por reintentos. Las publicaciones históricas anteriores mantienen su flujo.

Desde la solicitud se puede consultar, descargar PDF o abrir WhatsApp con el teléfono del contacto y un enlace firmado. El usuario confirma el envío en WhatsApp; el sistema no manda mensajes automáticamente. El cliente puede aceptar o rechazar la versión vigente por ese enlace o continuar por el portal ya verificado. El PDF usa DomPDF existente, con PHP y recursos remotos desactivados.

Los enlaces compartidos duran 30 días; la vigencia comercial se verifica separadamente. No pueden aceptarse versiones vencidas, sustituidas o respondidas. La respuesta es idempotente y no registra dinero ni confirma eventos. Estas páginas llevan `noindex`, `no-store` y política de referencia privada.
